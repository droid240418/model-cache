<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Integration;

use Exception;
use HyperfTest\ModelCache\Support\Fixture;
use HyperfTest\ModelCache\Support\TestEntity;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Handler\RedisStringHandler;
use Hyperf\ModelCache\Handler\SnapshotRedisHandler;
use Hyperf\ModelCache\Invalidation\RedisTableCacheInvalidator;
use Hyperf\ModelCache\Manager;
use PDOException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\SimpleCache\InvalidArgumentException as CacheInvalidArgumentException;
use RedisClusterException;
use Throwable;

/**
 * 在隔离服务上验证完整主键快照的生命周期与授权边界。
 * @prompt 同时检查数据库查询次数和返回属性，保持事务内可见性。
 */
final class RuntimeTest extends TestCase
{
    /**
     * 建立本例使用的隔离测试环境。
     * @return void
     * @throws ContainerExceptionInterface 初始化测试监听器失败
     * @throws NotFoundExceptionInterface 测试容器缺少监听器
     * @throws PDOException 重建对照数据失败
     * @throws RedisClusterException 清理缓存时客户端命令失败
     * @prompt 同一测试进程可能复用容器和模型静态状态，单独运行及整套运行都应得到相同结果。
     */
    protected function setUp(): void
    {
        // 用例依赖可写入的真实数据库与缓存，普通单测环境不初始化这些服务。
        if (getenv('MODEL_CACHE_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set MODEL_CACHE_INTEGRATION=1 with isolated services.');
        }
        Fixture::container();
        $pdo = Fixture::pdo();
        $pdo->exec('DELETE FROM mc_entities');
        $pdo->exec("INSERT INTO mc_entities(id,name,amount,secret,payload) VALUES(1,'one',1,'hidden',NULL),(2,'two',2,'secret',X'00FF01')");
        $this->clearTableCache();
        Fixture::$selects = 0;
    }
    /**
     * 清理隔离表对应的缓存以排除上一用例的影响。
     * @return int 实际删除的物理键数量，包括负缓存
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 用小批量扫描覆盖多次迭代；目标仅限 mc_integration 前缀下的实体表。
     */
    private function clearTableCache(): int
    {
        // 使用小扫描批次，让清理覆盖多轮游标和最终空批次。
        return (new RedisTableCacheInvalidator(2))->invalidate(['version' => 1, 'tables' => [[
            'pool' => 'default', 'template' => '{mc:%s:m:%s}:%s:%s', 'prefix' => 'mc_integration', 'table' => 'mc_entities', 'primary_key' => 'id',
        ]]], ['default' => Fixture::redis()], true);
    }
    /**
     * 验证请求副本相互独立且不可见列、空值和二进制无损往返。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 修改第一次读取的模型后再读取同一主键，核对不可见列、二进制与 null 仍来自原始行。
     */
    public function testContextSnapshotIsolatedAndInvisibleNullableBinaryFieldsRoundTrip(): void
    {
        RequestScope::run(function (): void {
            $one = TestEntity::findFromCache(1);
            $one->name = 'unsaved';
            $two = TestEntity::findFromCache(1);
            self::assertNotSame($one, $two);
            self::assertSame('one', $two->name);
            self::assertSame('hidden', $two->secret);
            self::assertNull($two->payload);
            self::assertSame(1, Fixture::$selects);
        });
        RequestScope::run(function (): void {
            // 复读原始值，确认调用方修改没有污染请求快照。
            self::assertSame('one', TestEntity::findFromCache(1)->name);
            self::assertSame(1, Fixture::$selects); // Redis across requests.
            // 按字节核对零字节与非法 UTF-8 序列。
            self::assertSame("\x00\xff\x01", TestEntity::findFromCache(2)->payload);
        });
        // 普通星号投影作为对照，证明不可见列需显式加载。
        self::assertArrayNotHasKey('secret', TestEntity::query()->find(1)->getAttributes());
    }
    /**
     * 验证单条与批量复用快照及缺失标记。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 混合存在与缺失 ID，切换单条和批量入口后不应为相同缺失行再次查询。
     */
    public function testBatchAndSingleShareSnapshotsAndMissingIds(): void
    {
        RequestScope::run(function (): void {
            TestEntity::findFromCache(1);
            $models = TestEntity::findManyFromCache([2, 1, 404, 2]);
            // 将主键统一成整数再核对顺序，排除驱动返回类型差异。
            self::assertSame([2, 1], array_map('intval', $models->pluck('id')->all()));
            // 单条读取应能复用批量查询确认的缺行。
            self::assertNull(TestEntity::findFromCache(404));
            // 批量取得的实体也应直接供单条读取。
            self::assertSame('two', TestEntity::findFromCache(2)->name);
            self::assertSame(2, Fixture::$selects);
        });
        RequestScope::run(function (): void {
            // 再次查缺行，核对负缓存与实体命中共享同一请求状态。
            self::assertNull(TestEntity::findFromCache(404));
        });
        self::assertSame(2, Fixture::$selects);
    }
    /**
     * 验证保存、删除与批量写入清理两层主键缓存。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 单模型事件与批量构造器走不同失效路径，都要验证请求副本和共享键。
     */
    public function testSavedDeletedAndBatchWritesInvalidateBothLayers(): void
    {
        RequestScope::run(function (): void {
            $model = TestEntity::findFromCache(1);
            $model->name = 'saved';
            $model->save();
            // 模型保存后不能复用旧名称。
            self::assertSame('saved', TestEntity::findFromCache(1)->name);
            // 走增强批量更新路径，限定受影响的主键。
            TestEntity::query(true)->where('id', 1)->update(['name' => 'batch']);
            // 批量写入应同时撤销请求与共享副本。
            self::assertSame('batch', TestEntity::findFromCache(1)->name);
            // 从缓存水合的对象也必须触发增量失效。
            TestEntity::findFromCache(1)->increment('amount', 3);
            // 再次读库确认增量已经计入，排除旧快照。
            self::assertSame(4, (int) TestEntity::findFromCache(1)->amount);
            // 使用默认步长覆盖扣减路径。
            TestEntity::findFromCache(1)->decrement('amount');
            // 扣减后不得沿用递增时的数值。
            self::assertSame(3, (int) TestEntity::findFromCache(1)->amount);
            // 通过增强构造器删除已预热的记录。
            TestEntity::query(true)->where('id', 1)->delete();
            // 已删除记录必须表现为缺行。
            self::assertNull(TestEntity::findFromCache(1));
        });
    }
    /**
     * 验证事务内绕过缓存且结束后重新读取。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws Exception 测试数据库无法切换事务状态
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 事务内要看到自己的写入，结束后分别按回滚和提交的最终数据重新读取。
     */
    public function testTransactionBypassesCacheRollbackAndCommitRefreshState(): void
    {
        RequestScope::run(function (): void {
            // 为回滚路径预热事务外的可见值。
            self::assertSame('one', TestEntity::findFromCache(1)->name);
            // 使用模型实际连接管理保存点及提交事件。
            $connection = (new TestEntity())->getConnection();
            $connection->beginTransaction();
            // 在事务内制造尚未对外可见的批量修改。
            TestEntity::query(true)->where('id', 1)->update(['name' => 'uncommitted']);
            // 事务读取必须绕过预热副本以观察自身写入。
            self::assertSame('uncommitted', TestEntity::findFromCache(1)->name);
            $connection->rollBack();
            // 回滚后不得泄漏事务中的临时值。
            self::assertSame('one', TestEntity::findFromCache(1)->name);
            $connection->beginTransaction();
            // 外层写入作为保存点回滚后的期望值。
            TestEntity::query(true)->where('id', 1)->update(['name' => 'outer']);
            $connection->beginTransaction();
            // 内层覆盖同一主键，检验局部回滚的边界。
            TestEntity::query(true)->where('id', 1)->update(['name' => 'inner']);
            $connection->rollBack();
            // 撤销内层修改后仍应看见外层写入。
            self::assertSame('outer', TestEntity::findFromCache(1)->name);
            $connection->commit();
            // 最外层提交后缓存读取也应反映已提交值。
            self::assertSame('outer', TestEntity::findFromCache(1)->name);
        });
    }
    /**
     * 验证事务内没有读取时也撤销事务前副本。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 保留事务期间零读取的场景，防止失效依赖事务内的读取副作用。
     */
    public function testTransactionWithoutReadStillInvalidatesPreTransactionSnapshot(): void
    {
        RequestScope::run(function (): void {
            TestEntity::findFromCache(1);
            // 确保提交事件与批量写使用同一条连接。
            $connection = (new TestEntity())->getConnection();
            // 事务中只写不读，验证失效登记不依赖读取动作。
            $connection->transaction(static fn () => TestEntity::query(true)->where('id', 1)->update(['name' => 'committed']));
            // 提交后首次读取不能复用事务开始前的记录。
            self::assertSame('committed', TestEntity::findFromCache(1)->name);
        });
    }
    /**
     * 验证两种刷新入口都绕过旧副本。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 绕过 ORM 改动数据库再刷新，区分原地更新和返回新对象两种契约。
     */
    public function testRefreshAndFreshBypassOldSnapshots(): void
    {
        RequestScope::run(function (): void {
            $entity = TestEntity::findFromCache(1);
            // 通过独立连接绕过模型事件，使原副本保持过时。
            Fixture::pdo()->exec("UPDATE mc_entities SET name='external' WHERE id=1");
            // 原对象重新加载必须绕过旧值。
            self::assertSame('external', $entity->refresh()->name);
            // 原地刷新后其他读者也应看到外部更新。
            self::assertSame('external', TestEntity::findFromCache(1)->name);
            // 再次绕过失效监听器，单独验证新实例读取。
            Fixture::pdo()->exec("UPDATE mc_entities SET name='fresh' WHERE id=1");
            // 新实例应取数据库当前值。
            self::assertSame('fresh', $entity->fresh()->name);
            // 后续缓存访问不能因原对象仍存在而返回旧值。
            self::assertSame('fresh', TestEntity::findFromCache(1)->name);
        });
    }
    /**
     * 验证仅请求层和无请求范围时均无跨请求泄漏。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 未建立范围时不能自动创建进程级副本；对照显式范围内的查询次数。
     */
    public function testContextOnlyAndNoRequestScopeDoNotLeak(): void
    {
        Fixture::container(['redis' => ['enabled' => false]]);
        RequestScope::run(function (): void {
            TestEntity::findFromCache(1);
            TestEntity::findFromCache(1);
            self::assertSame(1, Fixture::$selects);
        });
        TestEntity::findFromCache(1);
        TestEntity::findFromCache(1);
        self::assertSame(3, Fixture::$selects);
        // 在单独范围内预热，检查结束后是否跨请求泄漏。
        RequestScope::run(static fn () => TestEntity::findFromCache(1));
        self::assertSame(4, Fixture::$selects);
    }
    /**
     * 验证仅 Redis 与两层关闭时的读取路径。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 关闭请求层后用连续读取的 SQL 次数区分 Redis 命中与两层都关闭。
     */
    public function testRedisOnlyAndBothDisabled(): void
    {
        Fixture::container(['context' => ['enabled' => false]]);
        TestEntity::findFromCache(1);
        TestEntity::findFromCache(1);
        self::assertSame(1, Fixture::$selects);
        Fixture::container(['context' => ['enabled' => false], 'redis' => ['enabled' => false]]);
        TestEntity::findFromCache(1);
        TestEntity::findFromCache(1);
        self::assertSame(2, Fixture::$selects);
    }
    /**
     * 验证并发读取同一主键只执行一次查询。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 用实际 SQL 事件计数证明在途合并；仅比较并发返回值无法发现重复查询。
     */
    public function testParallelReadsActuallyIssueOnlyOneDatabaseQuery(): void
    {
        Fixture::container(['redis' => ['enabled' => false]]);
        RequestScope::run(function (): void {
            $tasks = [];
            for ($i = 0; $i < 6; ++$i) {
                // 让并发任务竞争同一主键，便于核对实际回源次数。
                $tasks[] = RequestScope::spawn(static fn () => TestEntity::findFromCache(1));
            }
            foreach ($tasks as $task) {
                // 逐个等待并检查结果，避免仅首个任务成功。
                self::assertSame('one', $task->await()->name);
            }
        });
        self::assertSame(1, Fixture::$selects);
    }
    /**
     * 验证字符串处理器跨请求复用完整属性。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 跨越请求边界再读相同主键，排除请求副本掩盖字符串解码问题的可能。
     */
    public function testStringHandlerRoundTripsAndUsesRedisAcrossScopes(): void
    {
        Fixture::container([], RedisStringHandler::class);
        // 首个请求经字符串处理器写入二进制样本。
        RequestScope::run(static fn () => TestEntity::findFromCache(2));
        RequestScope::run(function (): void {
            // 跨请求解包不能改变任何字节。
            self::assertSame("\x00\xff\x01", TestEntity::findFromCache(2)->payload);
            self::assertSame(1, Fixture::$selects);
        });
    }
    /**
     * 验证未入选的模型不会将负缓存水合成实体。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 未加入增强名单也能选择快照处理器，检查缺失标记不会成为空属性模型。
     */
    public function testUnmanagedModelsUsingSnapshotHandlerDoNotHydrateNegativeMarkers(): void
    {
        Fixture::container(['models' => []]);
        // 未托管模型首次缺行必须返回空值。
        self::assertNull(TestEntity::findFromCache(999));
        // 再次命中内部占位也不能水合出伪模型。
        self::assertNull(TestEntity::findFromCache(999));
        // 批量入口应从集合中排除缺行标记。
        self::assertCount(0, TestEntity::findManyFromCache([999]));
    }
    /**
     * 验证完整 Hash 替换消除旧列并保持空值和寿命。
     * @return void
     * @throws NotFoundExceptionInterface 测试容器缺少快照处理器依赖
     * @throws ContainerExceptionInterface 构造快照处理器失败
     * @prompt 第二次写入省略一个旧字段，核对 Hash 中没有残留且显式 null 与期限仍保留。
     */
    public function testHashReplacementRemovesOldFieldsAndPreservesNullAndTtl(): void
    {
        $container = ApplicationContext::getContainer();
        self::assertInstanceOf(\Hyperf\Di\Container::class, $container);
        // 显式选择快照处理器与默认池，便于直接检查 Hash 字段。
        $handler = $container->make(SnapshotRedisHandler::class, ['config' => new \Hyperf\ModelCache\Config(['pool' => 'default'], 'default')]);
        $key = 'mc_integration:handler:snapshot';
        $handler->set($key, ['id' => 1, 'removed' => 'x'], 20);
        $handler->set($key, ['id' => 1, 'nullable' => null, 'bytes' => "\0\xff"], 15);
        // 替换后逐项核对空值和二进制类型。
        self::assertSame(['id' => 1, 'nullable' => null, 'bytes' => "\0\xff"], $handler->get($key));
        // 直接查物理字段，排除读取时隐藏旧列的假象。
        self::assertFalse(Fixture::redis()->hExists($key, 'removed'));
        // 原子替换完成后仍须具有有效期限。
        self::assertGreaterThan(0, Fixture::redis()->ttl($key));
        // 清理手工构造的键，避免干扰后续表扫描。
        Fixture::redis()->del($key);
    }
    /**
     * 验证按表清理覆盖缺失标记并保留其他项目。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 同一实例准备其他项目前缀作为对照，清理须覆盖目标表的正常键与负缓存。
     */
    public function testTableCleanupIncludesNegativeCacheAndPreservesOtherProjects(): void
    {
        TestEntity::findFromCache(1);
        TestEntity::findFromCache(9999);
        $redis = Fixture::redis();
        $redis->set('{mc:other_project:m:mc_entities}:id:1', 'keep');
        // 实体和负缓存都应计入删除总数。
        self::assertSame(2, $this->clearTableCache());
        // 相同表名的其他项目键必须保留。
        self::assertSame('keep', $redis->get('{mc:other_project:m:mc_entities}:id:1'));
        // 清理应可安全重复执行。
        self::assertSame(0, $this->clearTableCache());
        $redis->del('{mc:other_project:m:mc_entities}:id:1');
    }
    /**
     * 验证无效清单在首次删除之前被拒绝。
     * @return void
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 将不安全目标放在有效目标之后，确保扫描前已完成整份清单校验。
     */
    public function testTableCleanupRejectsUnsafeManifestBeforeDeletingAnything(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        // 故意在固定模板中插入通配符，要求预检在删除前拒绝。
        (new RedisTableCacheInvalidator())->invalidate(['version' => 1, 'tables' => [['pool' => 'default', 'template' => '*%s%s%s%s', 'prefix' => 'mc_integration', 'table' => 'mc_entities', 'primary_key' => 'id']]], ['default' => Fixture::redis()], true);
    }
    /**
     * 验证完整行缓存拒绝用默认值补齐列。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 完整行缺列意味着回源或格式错误，补入表默认值会掩盖不完整快照。
     */
    public function testCompleteCacheRejectsDefaultValueSynthesis(): void
    {
        $this->expectException(\LogicException::class);
        $container = Fixture::container();
        // 主动启用默认列合成，验证完整快照会拒绝不兼容配置。
        $container->get(ConfigInterface::class)->set('databases.default.cache.use_default_value', true);
        TestEntity::findFromCache(1);
    }
    /**
     * 验证全局作用域无法复用未过滤的共享行。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 预置未过滤的共享行，再通过受限模型读取，验证租户条件不会因命中而丢失。
     */
    public function testGlobalScopeNeverReceivesUnfilteredSharedRedisRow(): void
    {
        Fixture::container(['models' => [TestEntity::class, \HyperfTest\ModelCache\Support\TenantEntity::class]]);
        TestEntity::findFromCache(2); // Full Owner row in the shared table cache.
        RequestScope::run(function (): void {
            // 全局过滤不可见的行不能从未分区的共享层泄漏。
            self::assertNull(\HyperfTest\ModelCache\Support\TenantEntity::findFromCache(2));
            // 合法可见行仍应通过受限查询读到。
            self::assertSame('one', \HyperfTest\ModelCache\Support\TenantEntity::findFromCache(1)->name);
        });
    }
    /**
     * 验证不同租户隔离请求副本并绕过无范围共享键。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 同一个主键在两个租户下可见性不同，切换租户时不能复用无范围实体。
     */
    public function testExplicitTenantScopeSeparatesRequestEntriesAndBypassesUnscopedRedis(): void
    {
        Fixture::container(['models' => [\HyperfTest\ModelCache\Support\TenantEntity::class], 'scope_provider' => \HyperfTest\ModelCache\Support\TenantScopeProvider::class]);
        RequestScope::run(function (): void {
            \Hyperf\Context\Context::set('mc_test_tenant', 1);
            // 预热首个租户可见的主键。
            self::assertSame('one', \HyperfTest\ModelCache\Support\TenantEntity::findFromCache(1)->name);
            \Hyperf\Context\Context::set('mc_test_tenant', 2);
            // 切换租户后同一主键不得沿用旧租户副本。
            self::assertNull(\HyperfTest\ModelCache\Support\TenantEntity::findFromCache(1));
            \Hyperf\Context\Context::set('mc_test_tenant', 1);
            // 恢复原租户后仍可访问其独立条目。
            self::assertSame('one', \HyperfTest\ModelCache\Support\TenantEntity::findFromCache(1)->name);
            self::assertSame(2, Fixture::$selects);
        });
        \Hyperf\Context\Context::destroy('mc_test_tenant');
    }
}
