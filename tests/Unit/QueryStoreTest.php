<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Unit;

use Exception;
use HyperfTest\ModelCache\Support\MemoryQueryStore;
use HyperfTest\ModelCache\Support\TestEntity;
use Hyperf\Config\Config;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Database\ConnectionResolver;
use Hyperf\Database\ConnectionResolverInterface;
use Hyperf\Database\Events\StatementPrepared;
use Hyperf\Database\Exception\QueryException;
use Hyperf\Database\Model\Builder as ModelBuilder;
use Hyperf\Database\Model\Collection as ModelCollection;
use Hyperf\Database\Model\Events\Retrieved;
use Hyperf\Database\Model\ModelNotFoundException;
use Hyperf\Database\MySqlConnection;
use Hyperf\Database\Query\Builder as QueryBuilder;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSource;
use Hyperf\Engine\Channel;
use Hyperf\Event\EventDispatcher;
use Hyperf\Event\ListenerProvider;
use Hyperf\ModelCache\Cacheable;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Exception\QueryCacheConfigurationException;
use Hyperf\ModelCache\Exception\QueryCacheException;
use Hyperf\ModelCache\Exception\QueryCacheInvalidArgumentException;
use Hyperf\ModelCache\Exception\QueryCacheKeyConflictException;
use Hyperf\ModelCache\Exception\QueryCacheSerializationException;
use Hyperf\ModelCache\Exception\QueryCacheStorageException;
use Hyperf\ModelCache\Listener\QueryCacheBootListener;
use Hyperf\ModelCache\Query\QueryCacheBuilder;
use Hyperf\ModelCache\Query\QueryCacheManager;
use Hyperf\ModelCache\Query\QuerySnapshot;
use Hyperf\ModelCache\Query\Store\Psr16QueryCacheStore;
use Hyperf\ModelCache\Query\Store\PublishResult;
use Hyperf\Paginator\ConfigProvider;
use JsonException;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\SimpleCache\CacheInterface;
use Throwable;

/**
 * 模拟在标准构造器实例上安装删除策略的应用基类。
 * @prompt 类型相同不代表实例可替换，必须检查目标行仍存在。
 */
class ProtectedDeleteModel extends \Hyperf\DbConnection\Model\Model
{
    protected ?string $table = 'mc_entities';

    /**
     * 保留框架构造器类型，用实例回调阻止实际删除。
     * @param QueryBuilder $query 当前连接的底层查询
     * @return ModelBuilder 已安装删除策略的原生构造器
     * @prompt 类型相同不代表实例可替换，必须检查目标行仍存在。
     */
    public function newModelBuilder($query): ModelBuilder
    {
        $builder = parent::newModelBuilder($query);
        $builder->onDelete(static fn (ModelBuilder $builder): int => 42);
        return $builder;
    }
}

/**
 * 用可控时钟和故障注入验证请求副本与共享存储之间的可见性。
 * @prompt 对照后端调用序列，分别验证明确拒绝与结果未知。
 */
final class QueryStoreTest extends TestCase
{
    private ?ContainerInterface $previous;
    private Container $container;
    private Config $config;
    private MemoryQueryStore $store;
    private MySqlConnection $db;

    /**
     * 每例单独安装连接、事件和内存适配器。
     * @return void
     * @prompt 同一测试进程可能复用容器和模型静态状态，单独运行及整套运行都应得到相同结果。
     */
    protected function setUp(): void
    {
        // SQLite 提供确定的数据，MySQL 连接类让查询经过生产编译器的驱动检查。
        $this->previous = ApplicationContext::hasContainer() ? ApplicationContext::getContainer() : null;
        // 以真实分页依赖构建独立容器，避免全局服务掩盖缺失绑定。
        $this->container = new Container(new DefinitionSource((new ConfigProvider())()['dependencies']));
        ApplicationContext::setContainer($this->container);
        // 为模型水合提供可替换的事件分派器，便于插入并发屏障。
        $this->container->set(\Psr\EventDispatcher\EventDispatcherInterface::class,
            new \Hyperf\Event\EventDispatcher(new \Hyperf\Event\ListenerProvider()));
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE mc_entities (id INTEGER PRIMARY KEY, name BLOB)');
        $pdo->exec("INSERT INTO mc_entities VALUES (1,X'00FF'),(2,'two'),(3,NULL)");
        $this->db = new MySqlConnection($pdo, 'store', '', ['driver' => 'mysql']);
        $this->db->enableQueryLog();
        // 所有模型使用可统计查询次数的同一测试连接。
        $this->container->set(ConnectionResolverInterface::class, new ConnectionResolver(['default' => $this->db]));
        $this->config = new Config(['model_cache' => [
            'context' => ['enabled' => true], 'redis' => ['enabled' => false],
            'query' => ['enabled' => true, 'store' => 'test.store'],
        ]]);
        $this->container->set(ConfigInterface::class, $this->config);
        // 保留存储实例引用，供用例推进时钟及注入故障。
        $this->container->set('test.store', $this->store = new MemoryQueryStore());
    }

    /**
     * 恢复进程原容器，避免模拟后端影响后续测试。
     * @return void
     * @prompt 同一测试进程可能复用容器和模型静态状态，单独运行及整套运行都应得到相同结果。
     */
    protected function tearDown(): void
    {
        // 恢复用例开始前的容器，防止故障配置影响其他测试。
        (new \ReflectionProperty(ApplicationContext::class, 'container'))->setValue(null, $this->previous);
    }

    /**
     * 从模型入口构造独立查询。
     * @return QueryCacheBuilder 未设置读取策略的构造器
     * @throws Throwable 测试模型启动或查询构造失败
     * @prompt 对照后端调用序列，分别验证明确拒绝与结果未知。
     */
    private function query(): QueryCacheBuilder
    {
        $query = TestEntity::query();
        self::assertInstanceOf(QueryCacheBuilder::class, $query);
        return $query;
    }

    /**
     * 同时检查异常种类和公开消息的脱敏边界。
     * @param class-string<Throwable> $class 预期异常类型
     * @param callable():mixed $call 触发故障的操作
     * @return void
     * @prompt 将未抛异常的失败断言放在 catch 之外，避免把断言本身当成预期异常。
     */
    private function fails(string $class, callable $call): void
    {
        // 将未抛异常的失败断言放在 catch 之外，避免把断言本身当成预期异常。
        try {
            $call();
        } catch (\Throwable $e) {
            // 对照预期异常类型并检查消息脱敏，防止将任意适配器异常视为通过。
            self::assertInstanceOf($class, $e);
            // 错误消息不能包含测试注入的敏感业务值。
            self::assertStringNotContainsString('Sensitive', $e->getMessage());
            return;
        }
        self::fail('Expected ' . $class);
    }

    /**
     * 开关两种状态都必须保留自定义工厂安装的删除策略。
     * @return void
     * @throws QueryException 核对目标行时读取失败
     * @throws Throwable 模型工厂、删除处理器或水合事件失败
     * @prompt 复核用例时注意：选择真实存在的行，独立核实回调返回值和数据库状态。
     */
    public function testParentFactoryPreservesDeleteHandler(): void
    {
        $model = new /**
             * 将缓存 Trait 叠加在受保护的删除策略之上。
             * @prompt 对照后端调用序列，分别验证明确拒绝与结果未知。
             */
            class extends ProtectedDeleteModel {
            use Cacheable;
        };
        foreach ([false, true] as $enabled) {
            $this->config->set('model_cache.query.enabled', $enabled);
            // 选择真实存在的行，独立核实回调返回值和数据库状态。
            $result = $model->newQuery()->where('id', 2)->delete();
            // 独立查询确认自定义删除回调没有真正移除目标行。
            self::assertNotNull(TestEntity::query()->find(2));
            self::assertSame(42, $result);
        }
    }

    /**
     * 模型水合钩子必须在原生、冷读和两层命中时各执行一次。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：第二个请求从共享层解码，不再依赖第一次读取时的行对象。
     */
    public function testModelHydrationDispatch(): void
    {
        $model = new /**
             * 在水合前修改字段，验证每次读取只转换一次。
             * @prompt 原始对象与快照必须隔离，否则重复水合会累积模型后缀。
             */
            class extends TestEntity {
            /**
             * 修改原始行，检查复放是否重复应用了上一次的转换。
             * @param list<object> $items 水合前的行对象
             * @return ModelCollection 经模型定制的结果
             * @throws Throwable 原生模型构造或水合事件失败
             * @prompt 在水合前修改字段，验证每次读取只转换一次。
             */
            public function hydrate(array $items)
            {
                foreach ($items as $item) {
                    $item->name .= ':model';
                }
                // 水合交回新构造器，保留模型定义的分派方式。
                return $this->newQuery()->hydrate($items);
            }
        };
        // 先用不带缓存的查询确定自定义水合产生的名称。
        $expected = $model->newQuery()->find(2)->getAttribute('name');
        self::assertSame('two:model', $expected);
        // 第二个请求从共享层解码，不再依赖第一次读取时的行对象。
        foreach ([1, 2] as $request) {
            RequestScope::run(function () use ($model, $expected): void {
                foreach ([1, 2] as $attempt) {
                    $builder = $model->newQuery();
                    self::assertInstanceOf(QueryCacheBuilder::class, $builder);
                    // 共享复放与冷读都应只执行一次自定义转换。
                    self::assertSame($expected, $builder->withCache()->find(2)->getAttribute('name'));
                }
            });
        }
        // 除原生对照外，跨请求访问只应回源一次。
        self::assertCount(2, $this->db->getQueryLog());
    }

    /**
     * 验证自定义数组水合在请求内和共享命中时保持输入形态。
     * @return void
     * @throws Throwable 取行、模型水合、缓存访问或请求回调失败
     * @prompt 连接事件可在数据库执行前切换为关联数组，复放不能强制转换为对象。
     */
    public function testAssociativeHydrationAcrossRequests(): void
    {
        $listeners = new ListenerProvider();
        // 在框架设定默认取行方式后覆盖它，模拟应用对 PDO 的实际配置。
        $listeners->on(StatementPrepared::class, static fn (StatementPrepared $event) => $event->statement->setFetchMode(PDO::FETCH_ASSOC));
        // 连接事件独立于模型事件，必须在执行 SQL 的连接上安装。
        $this->db->setEventDispatcher(new EventDispatcher($listeners));
        // 使用依赖数组下标的模型，让错误的对象复放在转换时直接暴露。
        $model = new /**
             * 为关联数组取行定制模型转换。
             * @prompt 只接受原始数组输入，避免兼容分支掩盖命中时的类型变化。
             */
            class extends TestEntity {
            /**
             * 在原生水合前按数组下标追加一次标记。
             * @param list<array{name:string,id:int}> $items 本次读取的完整行
             * @return ModelCollection 转换后的模型集合
             * @throws Throwable 模型事件或构造器创建失败
             * @prompt 重复使用已转换的数据会出现两个后缀，必须从原始字段开始。
             */
            public function hydrate(array $items)
            {
                // 此用例只查询实际存在的单行，按列名访问以区分数组和对象。
                $items[0]['name'] .= ':array';
                // 交给原生构造器完成模型初始化，避免递归进入模型钩子。
                return $this->newQuery()->hydrate($items);
            }
        };
        foreach ([1, 2] as $request) {
            // 新请求必须重新解码共享载荷，避免只验证同一内存对象。
            RequestScope::run(function () use ($model): void {
                foreach ([1, 2] as $attempt) {
                    $builder = $model->newQuery();
                    self::assertInstanceOf(QueryCacheBuilder::class, $builder);
                    // 第二次读取来自请求副本，首次转换不得污染它的原始数组。
                    self::assertSame('two:array', $builder->withCache()->find(2)->getAttribute('name'));
                }
            });
        }
        // 四次水合只应取行一次，防止绕过缓存也通过类型断言。
        self::assertCount(1, $this->db->getQueryLog());
        // 首次发布经过提交后回调，第二个请求只获取共享值，两次本地命中均不访问存储。
        self::assertSame(['acquire', 'publish', 'after_commit', 'acquire'], $this->store->calls);
    }

    /**
     * 验证同批次不同形态的行在编码前后均能独立复放。
     * @return void
     * @throws JsonException 快照编码失败
     * @throws QueryCacheSerializationException 编码后的内容不能按原身份复放
     * @prompt 行类型须逐行保存，修改一次复放的对象与数组不能改变下一次输入。
     */
    public function testMixedRowReplayIsolation(): void
    {
        $snapshot = new QuerySnapshot();
        // 数组同时包含数字键与二进制内容，对象包含空值，不能按首行统一还原。
        $snapshot->capture([[0 => "\xff"], (object) ['field' => null]]);
        // 本地副本与共享解码副本应给出相同的原始类型和独立的行数据。
        foreach ([$snapshot, QuerySnapshot::decode($snapshot->encode('query'), 'query', false)] as $copy) {
            [$array, $object] = $copy->replay();
            self::assertIsArray($array);
            self::assertInstanceOf(\stdClass::class, $object);
            $array[0] = 'changed';
            $object->field = 'changed';
            [$nextArray, $nextObject] = $copy->replay();
            self::assertSame(["\xff"], $nextArray);
            self::assertNotSame($object, $nextObject);
            self::assertEquals((object) ['field' => null], $nextObject);
        }
    }

    /**
     * 拒绝无法恢复类型的行以及伪造的行类型标记。
     * @return void
     * @throws JsonException 构造错误载荷失败
     * @throws Throwable 异常断言遇到与协议无关的错误
     * @prompt 自定义对象不能静默降为普通对象，载荷也不能指定需要实例化的类。
     */
    public function testUnsupportedRowAndInvalidRowMarker(): void
    {
        $snapshot = new QuerySnapshot();
        // 混入自定义对象时整批放弃，不能只缓存第一行。
        $snapshot->capture([['id' => 1], new \ArrayObject(['id' => 2])]);
        self::assertFalse($snapshot->cacheable);
        self::assertNull($snapshot->rows);
        // 旧格式即使没有行也不能命中；新格式的对象标记必须是布尔值。
        foreach ([[1, []], [QuerySnapshot::VERSION, [['object', []]]]] as [$version, $rows]) {
            $data = json_encode([$version, 'query', null, $rows], JSON_THROW_ON_ERROR);
            // 保持摘要和身份有效，确保拒绝来自版本或行结构检查。
            $this->fails(QueryCacheSerializationException::class, fn () => QuerySnapshot::decode(hash('sha256', $data) . $data, 'query', false));
        }
    }

    /**
     * 共享刷新被拒时不能提前撤销同一请求内已有的加载许可。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：此时 good 已取得许可，但模型事件尚未结束。冲突方不得唤醒等待者并夺走许可。
     */
    public function testRejectedRefreshKeepsActiveOwner(): void
    {
        $ready = new Channel(1);
        $resume = new Channel(1);
        $listeners = new ListenerProvider();
        $listeners->on(Retrieved::class, static function (Retrieved $event) use ($ready, $resume): void {
            // 只暂停目标主键的水合，避免用来制造竞争的其他查询也进入等待。
            if ($event->getModel()->getKey() === 2) {
                $ready->push(true);
                $resume->pop(2);
            }
        });
        // 将带暂停回调的监听器装入当前模型实际使用的分派器。
        $this->container->set(EventDispatcherInterface::class, new EventDispatcher($listeners));
        RequestScope::run(function () use ($ready, $resume): void {
            // 用另一主键占住名称，确保后续刷新会被明确拒绝。
            $this->query()->withCache('busy')->find(1);
            $this->store->calls = [];
            // 持有者为第二个主键申请独立名称与分组。
            $owner = RequestScope::spawn(fn () => $this->query()->withCache('good', tags: ['red'])->find(2));
            // 确认已获得许可且水合尚未完成。
            self::assertTrue($ready->pop(1));
            // 此时 good 已取得许可，但模型事件尚未结束。冲突方不得唤醒等待者并夺走许可。
            try {
                // 用冲突名称刷新第二个主键，不得因此夺走正常持有者的占位。
                $this->fails(QueryCacheKeyConflictException::class, fn () => $this->query()->clearCache('busy')->find(2));
            } finally {
                $resume->push(true);
            }
            // 被拒绝的竞争者不能中断原查询。
            self::assertSame(2, $owner->await()->getKey());
            self::assertSame(['acquire', 'acquire', 'publish', 'after_commit'], $this->store->calls);
            // 按原标签删除可证明原任务仍完成了关联登记。
            self::assertTrue(TestEntity::forgetCache('good', ['red']));
            // 只允许预热和持有者查库，冲突方必须提前失败。
            self::assertCount(2, $this->db->getQueryLog());
        });
    }

    /**
     * 旧发布响应先返回时，等待读取仍须等到刷新确认，响应丢失也不能读回旧副本。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：允许旧调用者先收到自己的结果，但其副本在新许可返回前不可见。
     */
    public function testPendingTakeoverBlocksOldSnapshot(): void
    {
        foreach ([false, true] as $lost) {
            RequestScope::run(function () use ($lost): void {
                $ready = new Channel(1);
                $published = new Channel(1);
                $reserved = new Channel(1);
                $this->store->afterCommit = static function () use ($ready, $published): void {
                    $ready->push(true);
                    $published->pop(2);
                };
                // 先启动旧刷新，保留其尚未发布的查询结果。
                $old = RequestScope::spawn(fn () => $this->query()->clearCache()->find(2));
                // 等原任务进入可控暂停点再更改数据。
                self::assertTrue($ready->pop(1));
                $this->store->afterCommit = null;
                // 两组场景写入不同标记，用返回值区分确认刷新和丢失预留响应后的重读。
                $value = $lost ? 'lost' : 'confirmed';
                $this->db->update('UPDATE mc_entities SET name = ? WHERE id = 2', [$value]);
                $this->store->afterReserve = static function () use ($ready, $reserved, $lost): void {
                    $ready->push(true);
                    $reserved->pop(2);
                    // 在后端已完成预留后模拟响应丢失，不能把这个状态当成明确拒绝。
                    if ($lost) {
                        throw new \RuntimeException('Lost reserve reply');
                    }
                };
                // 对相同指纹发起接管，制造后端已预留但本地尚未确认的窗口。
                $refresh = RequestScope::spawn(fn () => $this->query()->clearCache()->find(2));
                // 确认新申请已进入屏障，随后才恢复原任务。
                self::assertTrue($ready->pop(1));
                $this->store->afterReserve = null;
                // 允许旧调用者先收到自己的结果，但其副本在新许可返回前不可见。
                $published->push(true);
                // 旧调用方可以取得自己查到的值，但它应区别于新一代。
                self::assertNotSame($value, $old->await()->getAttribute('name'));
                // 记录进程累计等待次数的起点，首次运行未创建计数器时按零处理。
                $before = QueryCacheManager::counters()['request_wait'] ?? 0;
                // 接管未决时加入普通读者，检查旧结果不会提前可见。
                $reader = RequestScope::spawn(fn () => $this->query()->withCache()->find(2));
                // 要求新增一次真实等待，排除读者在接管完成后才启动的普通命中。
                self::assertSame($before + 1, QueryCacheManager::counters()['request_wait'] ?? 0);
                $reserved->push(true);
                // 响应丢失时刷新方必须得到存储异常，不能声称已确认发布。
                if ($lost) {
                    // 预留响应丢失必须向刷新方报告存储失败。
                    $this->fails(QueryCacheStorageException::class, fn () => $refresh->await());
                } else {
                    // 预留确认成功时核对刷新方的新值，再与等待者取得的结果比较。
                    self::assertSame($value, $refresh->await()->getAttribute('name'));
                }
                // 等待者最终只能观察到接管后的数据库值。
                self::assertSame($value, $reader->await()->getAttribute('name'));
            });
        }
    }

    /**
     * 按增量核对两层命中及回源，避免同进程其他测试污染断言。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：两个独立请求的首读分别为冷读和共享命中，第二次都应在请求内复放。
     */
    public function testQueryCounterDeltas(): void
    {
        $before = QueryCacheManager::counters();
        // 两个独立请求的首读分别为冷读和共享命中，第二次都应在请求内复放。
        foreach ([1, 2] as $request) {
            RequestScope::run(function (): void {
                // 记录每个请求的首次读取，对比冷读与共享命中。
                $this->query()->withCache()->find(2);
                // 同一请求的第二次读取应计入本地命中。
                $this->query()->withCache()->find(2);
            });
        }
        // 显式刷新应单独计数，不能混入普通未命中。
        $this->query()->clearCache()->find(2);
        // 使用不存在的主键触发默认空结果跳过。
        $this->query()->withCache()->find(99);
        $raw = $this->query();
        $raw->whereRaw('1 = 1');
        // 原始条件走绕过路径，检查指标不会计成有效命中。
        $raw->withCache()->first();
        $after = QueryCacheManager::counters();
        foreach (['request_hit' => 2, 'shared_hit' => 1, 'miss' => 2, 'load' => 3,
            'refresh' => 1, 'empty_skipped' => 1, 'bypass_query' => 1] as $event => $count) {
            // 只比较本次操作产生的增量，前后任一计数器尚未建立时按零计算。
            self::assertSame($count, ($after[$event] ?? 0) - ($before[$event] ?? 0), $event);
        }
    }

    /**
     * 区分启动配置无效、功能关闭和请求范围缺失。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：先验证正常启动，再逐项替换配置，确保失败可归因到单一字段。
     */
    public function testBootAndMissingScope(): void
    {
        // 先验证正常启动，再逐项替换配置，确保失败可归因到单一字段。
        $listener = new QueryCacheBootListener($this->container);
        // 复用同一个启动入口逐项验证配置错误。
        $boot = fn () => $listener->process(new \stdClass());
        $boot();
        foreach (['enabled' => 'false', 'ttl' => PHP_INT_MAX, 'mode' => 'wrong', 'store' => 'unknown',
            'metadata_wait_ms' => 0, 'load_lease_ms' => 0.5, 'unknown' => 1, 'namespace' => ' '] as $key => $value) {
            $this->config->set('model_cache.query', [$key => $value] + ['enabled' => true]);
            $this->fails(QueryCacheConfigurationException::class, $boot);
        }
        $this->config->set('model_cache.query', ['enabled' => false, 'store' => 'unavailable']);
        $boot();
        // 开关关闭时，即使服务名无法解析也应直接执行查询。
        $this->query()->withCache()->first();
        $this->config->set('model_cache.query', ['enabled' => true]);
        // 用已有计数作基线，便于单独运行或整套运行时都能识别本次无范围绕过。
        $before = QueryCacheManager::counters()['no_active_scope'] ?? 0;
        // 重新启用后没有可用请求范围，应单独记录本次绕过。
        $this->query()->withCache()->first();
        // 比较累计指标增量，避免依赖整套测试的执行顺序。
        self::assertSame($before + 1, QueryCacheManager::counters()['no_active_scope']);
        $this->config->set('model_cache.context.enabled', false);
        $this->fails(QueryCacheConfigurationException::class, $boot);
        self::assertSame([], $this->store->calls);
    }

    /**
     * Redis 被禁用时必须在借连接之前拒绝适配器。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @prompt 复核用例时注意：用借用记录检测隐式连接，单凭配置异常无法判断失败时机。
     */
    public function testDisabledRedisRefusesStoreBeforeConnecting(): void
    {
        // 用借用记录检测隐式连接，单凭配置异常无法判断失败时机。
        $this->container->set('test.store', new \Hyperf\ModelCache\Query\Store\RedisQueryCacheStore(function () {
            $this->store->calls[] = 'connected';
        }));
        $listener = new QueryCacheBootListener($this->container);
        // 禁用 Redis 时启动校验必须在借用客户端之前拒绝配置。
        $this->fails(QueryCacheConfigurationException::class, fn () => $listener->process(new \stdClass()));
        self::assertSame([], $this->store->calls);
    }

    /**
     * 验证匿名命中提升到请求层后仍能补登记关联。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：本地命中不需要共享调用；增加关联时必须让后端确认，不能只修改请求副本。
     */
    public function testAnonymousHitPromotionAndRegistration(): void
    {
        // 本地命中不需要共享调用；增加关联时必须让后端确认，不能只修改请求副本。
        $this->query()->withCache('a', 1, tags: ['a'])->find(1);
        $this->store->now = 900;
        RequestScope::run(function (): void {
            $this->store->calls = [];
            // 在接近过期时匿名取回共享快照，观察本地提升。
            $row = $this->query()->withCache()->find(1);
            // 二进制名称必须按原始字节解码。
            self::assertSame("\x00\xff", $row->getAttribute('name'));
            // 已有名称可复用本地行，但必须产生独立模型。
            self::assertNotSame($row, $this->query()->withCache('a')->find(1));
            self::assertSame(['acquire'], $this->store->calls);
            // 新增名称和标签需要再次交由共享层确认。
            $this->query()->withCache('b', tags: ['b'])->find(1);
            self::assertSame(['acquire', 'acquire'], $this->store->calls);
            \Swoole\Coroutine::sleep(0.12);
            $this->store->now = 1000;
            // 跨过原始期限后再访问旧名称，检验登记没有续期。
            $this->query()->withCache('a')->find(1);
            // 只允许初次加载和到期重建两次查库。
            self::assertCount(2, $this->db->getQueryLog());
        });
        // 过期条目的补登记关系不得迁移到新一代。
        self::assertFalse(TestEntity::forgetCache('b', ['b']));
        $this->store->now += 3599999;
        // 在新快照默认期限前最后一毫秒访问。
        $this->query()->withCache()->find(1);
        // 尚未到期时应复用共享载荷。
        self::assertCount(2, $this->db->getQueryLog());
        ++$this->store->now;
        // 时钟恰好到达截止值，验证边界是否已失效。
        $this->query()->withCache()->find(1);
        // 临界点必须重新取行一次。
        self::assertCount(3, $this->db->getQueryLog());
    }

    /**
     * 跨请求补登记后检查本地匿名副本的失效范围。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：另一请求新增的关联在本地索引中不可见，删除时要依赖共享结果。
     */
    public function testForeignRegistrationInvalidatesLocalAnonymousCopy(): void
    {
        // 另一请求新增的关联在本地索引中不可见，删除时要依赖共享结果。
        RequestScope::run(function (): void {
            foreach (['name', 'tag'] as $mode) {
                // 外层先保留不含任何关联的匿名副本。
                $this->query()->withCache()->find(1);
                // 独立请求给同一共享指纹补充名称与红色标签。
                RequestScope::run(fn () => $this->query()->withCache('key', tags: ['red'])->find(1));
                // 蓝色过滤未匹配，不得误删匿名副本。
                self::assertFalse(TestEntity::forgetCache('key', ['blue']));
                $this->store->calls = [];
                // 再次匿名读取，检查条件拒绝后无需访问后端。
                $this->query()->withCache()->find(1);
                self::assertSame([], $this->store->calls);
                // 同一失效时序分别按名称和标签触发，保证两种目标都能撤销在途发布。
                self::assertTrue($mode === 'name' ? TestEntity::forgetCache('key') : TestEntity::forgetCache(tags: ['red']));
                $this->db->flushQueryLog();
                // 成功失效后本地匿名副本也必须撤销。
                $this->query()->withCache()->find(1);
                // 下一次访问只能重新执行一次数据库查询。
                self::assertCount(1, $this->db->getQueryLog());
            }
            // 另一个请求按指纹删除后，当前请求尚未观察到该变化。
            RequestScope::run(fn () => $this->query()->forgetCache('find', [1]));
            $this->db->update("UPDATE mc_entities SET name='new' WHERE id=1");
            // 登记新名称必须重新确认后端并读到更新值。
            self::assertSame('new', $this->query()->withCache('replacement')->find(1)->getAttribute('name'));
        });
    }

    /**
     * 范围上下界与否定标志都应改变查询身份。
     * @return void
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 复核用例时注意：除结果外还要数 SQL，避免全部绕过缓存仍得到正确行集。
     */
    public function testRangePredicatesCacheDistinctBindingsAndNegation(): void
    {
        // 除结果外还要数 SQL，避免全部绕过缓存仍得到正确行集。
        foreach ([[1, false, [1, 2]], [2, false, [2]], [1, true, [3]]] as [$min, $not, $ids]) {
            foreach (['cold', 'hot'] as $read) {
                $query = $this->query();
                // 在相同列上组合不同区间和否定条件，分离绑定与运算符的影响。
                $query
                    // 分别改变绑定值和否定标志，确保两者都参与身份计算。
                    ->whereBetween('id', [$min, 2], 'and', $not)
                    // 固定结果顺序以逐项比较主键。
                    ->orderBy('id');
                // 只取主键并保留返回顺序，逐轮对照不同范围的成员。
                self::assertSame($ids, $query->withCache()->get(['id'])->pluck('id')->all(), $read);
            }
        }
        // 核对独立区间的冷读数，排除每轮都绕过缓存。
        self::assertCount(3, $this->db->getQueryLog());
    }

    /**
     * 后端确认改绑后旧请求别名不能继续占用名称。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：让两层对同一名称的归属产生分歧，检查重新登记后哪一份副本仍可见。
     */
    public function testConfirmedRebindingRevokesPreviousRequestAlias(): void
    {
        // 让两层对同一名称的归属产生分歧，检查重新登记后哪一份副本仍可见。
        RequestScope::run(function (): void {
            // 首个主键同时占用请求与共享层名称。
            $this->query()->withCache('alias')->find(1);
            // 另一个请求只撤销共享归属，故意保留外层的旧视图。
            RequestScope::run(fn () => TestEntity::forgetCache('alias'));
            // 后端确认新的主键归属后应撤销旧的本地关联。
            $this->query()->withCache('alias')->find(2);
            // 原主键再次请求该名称必须看到已确认的新归属。
            $this->fails(QueryCacheKeyConflictException::class, fn () => $this->query()->withCache('alias')->find(1));
            // 旧归属冲突不能额外执行 SQL。
            self::assertCount(2, $this->db->getQueryLog());
        });
    }

    /**
     * 聚合终结操作必须消费缓存选项，避免复用构造器时意外刷新后续查询。
     * @return void
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 复核用例时注意：这两个方法由底层构造器执行，外层必须继续保留原生转发的返回值。
     */
    public function testForwardedAggregatesConsumeCacheOptions(): void
    {
        foreach (['aggregate', 'numericAggregate'] as $method) {
            foreach (['withCache', 'clearCache'] as $mode) {
                // 为透传入口设置一个不应参与登记的名称。
                $query = $this->query()->{$mode}('unused');
                // 这两个方法由底层构造器执行，外层必须继续保留原生转发的返回值。
                self::assertSame($query, $query->{$method}('count'));
                // 聚合之后的集合读取仍须执行普通查询。
                self::assertCount(3, $query->get());
                self::assertSame([], $this->store->calls);
            }
        }
        // PHP 对底层方法名忽略大小写，但框架 passthru 以原始拼写选择返回路径。
        $query = $this->query()->clearCache('unused');
        // 大写方法也要保留框架动态转发的返回对象。
        self::assertSame($query, $query->COUNT());
        // 再次读取完整集合检查聚合没有污染构造器。
        self::assertCount(3, $query->get());
        self::assertSame([], $this->store->calls);
        // 按每轮透传与普通读取之和检查是否意外命中。
        self::assertCount(10, $this->db->getQueryLog());
    }

    /**
     * 反序列化失败不能占用新名称或变更旧快照的分组。
     * @return void
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 复核用例时注意：先检查标签未被添加，再用另一个指纹验证名称仍可用。
     */
    public function testRejectedSnapshotCannotGainMetadata(): void
    {
        // 建立已有名称，随后只破坏候选内容。
        $this->query()->withCache('existing')->find(1);
        $this->store->corrupt = true;
        // 损坏的候选应在补登记名称或标签之前报错。
        $this->fails(QueryCacheSerializationException::class, fn () => $this->query()->withCache('fresh', tags: ['new'])->find(1));
        $this->store->corrupt = false;

        // 先检查标签未被添加，再用另一个指纹验证名称仍可用。
        self::assertFalse(TestEntity::forgetCache('existing', ['new']));
        // 用另一指纹成功取得新名称，证明失败没有占用它。
        self::assertNotNull($this->query()->withCache('fresh')->find(2));
        // 原有名称仍应指向最初的有效查询。
        self::assertNotNull($this->query()->withCache('existing')->find(1));
        // 只允许两次独立加载，拒绝操作不得重复取行。
        self::assertCount(2, $this->db->getQueryLog());
    }

    /**
     * 检查共享故障、损坏载荷和严格读取的异常边界。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws Exception 测试数据库无法切换事务状态
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：匿名读取允许降级；需要确认关联或失效的操作不能把存储错误解释成未命中。
     */
    public function testFaultBoundariesAndCorruption(): void
    {
        // 匿名读取允许降级；需要确认关联或失效的操作不能把存储错误解释成未命中。
        $this->store->fail = ['acquire'];
        // 存储获取失败时匿名读取仍可直接查库。
        $this->query()->withCache()->first();
        // 刷新需要后端明确确认，不能静默当作普通读取。
        $this->fails(QueryCacheStorageException::class, fn () => $this->query()->clearCache()->first());
        // 指定名称时无法证明归属，必须在 SQL 前报告失败。
        $this->fails(QueryCacheStorageException::class, fn () => $this->query()->withCache('key')->first());
        // 只有允许降级的匿名请求能够访问数据库。
        self::assertCount(1, $this->db->getQueryLog());
        $this->db->beginTransaction();
        try {
            // 事务内刷新应绕开故障存储，保留原生事务可见性。
            $this->query()->clearCache('key')->first();
        } finally {
            $this->db->rollBack();
        }
        $this->store->fail = ['publish'];
        // 模拟查库完成后发布失败，不能重新执行查询。
        $this->query()->withCache()->first();
        $this->store->fail = ['after_commit', 'release'];
        // 提交响应和清理同时失败时仍应报告原始存储错误。
        $this->fails(QueryCacheStorageException::class, fn () => $this->query()->clearCache('key')->first());
        // 统计各次合法回源，捕获故障路径的重复执行。
        self::assertCount(4, $this->db->getQueryLog());
        $this->store->fail = [];
        // 恢复连接后检查响应丢失前的实际提交结果。
        $this->query()->withCache('key')->first();
        // 已提交的数据应仍可命中，清理未误删它。
        self::assertCount(4, $this->db->getQueryLog());
        $this->store->corrupt = true;
        // 具名读取遇到损坏数据必须暴露解码异常。
        $this->fails(QueryCacheSerializationException::class, fn () => $this->query()->withCache('key')->first());
        // 相同损坏值允许匿名路径使用新的快照回源。
        $this->query()->withCache()->first();
        // 损坏候选只允许匿名请求增加一次 SQL。
        self::assertCount(5, $this->db->getQueryLog());
        $this->store->corrupt = false;
        RequestScope::run(function (): void {
            // 先把有效共享结果提升到当前请求。
            $this->query()->withCache()->first();
            $this->store->fail = ['forget'];
            // 删除未获确认必须通知调用方。
            $this->fails(QueryCacheStorageException::class, fn () => TestEntity::forgetCache('key'));
            $this->store->calls = [];
            // 结果未知时放弃本地副本，下次读取重新确认共享状态。
            $this->query()->withCache()->first();
            self::assertSame(['acquire'], $this->store->calls);
        });
    }

    /**
     * 逐一模拟发布结果，确保拒绝不会重跑已经完成的 SQL。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：第二次读取只有在首次发布成功时才能省掉一次 SQL。
     */
    public function testEveryPublishDecisionAndNoSqlRetry(): void
    {
        foreach (PublishResult::cases() as $outcome) {
            RequestScope::run(function () use ($outcome): void {
                $this->store->outcome = $outcome;
                $this->db->flushQueryLog();
                // 将同一刷新操作交给不同发布结果，保持查询条件一致。
                $call = fn () => $this->query()->clearCache('key')->first();
                // 名称改绑必须作为冲突暴露，不能仅返回数据库加载结果。
                if ($outcome === PublishResult::KeyConflict) {
                    $this->fails(QueryCacheKeyConflictException::class, $call);
                } else {
                    // 其他丢失许可的情况仍可返回已查到的模型，只禁止缓存回填。
                    self::assertSame(1, $call()->getKey());
                }
                // 无论发布结果如何，都不能重放已完成的 SQL。
                self::assertCount(1, $this->db->getQueryLog());
                $this->store->outcome = null;
                // 再读一次以区分成功写入和仅返回加载结果。
                $this->query()->withCache()->first();
                // 第二次读取只有在首次发布成功时才能省掉一次 SQL。
                self::assertCount($outcome === PublishResult::Published ? 1 : 2, $this->db->getQueryLog());
            });
        }
    }

    /**
     * 刷新发布冲突后禁止恢复旧快照。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：预先制造可恢复的旧副本，冲突才可能暴露错误的异常回退。
     */
    public function testPublishConflictCannotRestorePreRefreshCopy(): void
    {
        // 预先制造可恢复的旧副本，冲突才可能暴露错误的异常回退。
        RequestScope::run(function (): void {
            // 为冲突刷新预先建立可恢复的本地副本。
            $this->query()->withCache('name')->find(1);
            $this->store->outcome = PublishResult::KeyConflict;
            // 发布阶段发生名称冲突也要对外报告。
            $this->fails(QueryCacheKeyConflictException::class, fn () => $this->query()->clearCache('name')->find(1));
            $this->store->outcome = null;
            // 冲突发生后匿名读取不能恢复刷新前的旧行。
            $this->query()->withCache()->find(1);
            // 预热、刷新和冲突后重读都应执行真实查库。
            self::assertCount(3, $this->db->getQueryLog());
        });
    }

    /**
     * 在共享提交和本地提升之间删除条目。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：后端的成功响应只说明提交发生过，本地仍须重新确认发布权。
     */
    public function testDeletionDuringPublishReplyRevokesLocalPromotion(): void
    {
        // 后端的成功响应只说明提交发生过，本地仍须重新确认发布权。
        RequestScope::run(function (): void {
            $ready = new \Hyperf\Engine\Channel(1);
            $resume = new \Hyperf\Engine\Channel(1);
            $this->store->afterCommit = static function () use ($ready, $resume): void {
                $ready->push(true);
                $resume->pop(2);
            };
            // 让发布方停在后端已提交但尚未收到回复的窗口。
            $owner = RequestScope::spawn(fn () => $this->query()->withCache()->find(2));
            // 确认后端已可读取才允许另一个请求登记名称。
            self::assertTrue($ready->pop(1));
            $this->store->afterCommit = null;
            // 在独立请求中给刚提交的快照增加远端别名。
            RequestScope::run(fn () => $this->query()->withCache('remote')->find(2));
            // 通过远端名称删除，撤销尚未提升的本地发布权。
            self::assertTrue(TestEntity::forgetCache('remote'));
            $resume->push(true);
            // 失去提升资格不影响原调用方取得真实模型。
            self::assertSame(2, $owner->await()->getKey());
            // 旧响应恢复后再次读取，确认本地没有复活已删数据。
            $this->query()->withCache()->find(2);
            // 删除后必须比最初的加载多一次回源。
            self::assertCount(2, $this->db->getQueryLog());
        });
    }

    /**
     * 清理故障不得覆盖 SQL 异常，超限拒绝不得遗留预留。
     * @return void
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 复核用例时注意：对照加载失败与加载成功但无法发布两条退出路径。
     */
    public function testSqlFailureSurvivesCleanupFailureAndCapacityReleasesPermit(): void
    {
        // 对照加载失败与加载成功但无法发布两条退出路径。
        $this->config->set('model_cache.query.max_result_bytes', 1);
        // 用严格字节上限触发加载成功但无法发布的路径。
        $this->query()->withCache('limited')->find(1);
        // 另一主键可复用该名称，证明超限后已释放许可。
        $this->query()->withCache('limited')->find(2);
        self::assertSame(['acquire', 'release', 'acquire', 'release'], $this->store->calls);
        $this->store->fail = ['release'];
        // 在释放也失败时仍须保留缺列导致的原始查询异常。
        $this->fails(\Hyperf\Database\Exception\QueryException::class,
            fn () => $this->query()->clearCache('bad')->get(['missing_column']));
    }

    /**
     * 验证关联上限及名称冲突在破坏旧结果前生效。
     * @return void
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 复核用例时注意：保留初次成功的关联，作为后续拒绝操作的对照。
     */
    public function testLimitsAndConflictBeforeRefresh(): void
    {
        // 保留初次成功的关联，作为后续拒绝操作的对照。
        $this->config->set('model_cache.query.max_aliases', 1);
        $this->config->set('model_cache.query.max_tags', 1);
        // 删除参数也受标签数量限制，超限应在访问存储前拒绝。
        $this->fails(QueryCacheInvalidArgumentException::class, fn () => TestEntity::forgetCache(tags: ['a', 'b']));
        self::assertSame([], $this->store->calls);
        // 重复标签去重后只占一个名额。
        $this->query()->withCache('name', tags: ['a', 'a'])->find(1);
        // 刷新追加别名超限时不能先清空原关联。
        $this->fails(QueryCacheInvalidArgumentException::class, fn () => $this->query()->clearCache('other')->find(1));
        // 普通命中追加标签也要核对合并后的配额。
        $this->fails(QueryCacheInvalidArgumentException::class, fn () => $this->query()->withCache(tags: ['b'])->find(1));
        // 刷新不能用现有名称抢占另一主键。
        $this->fails(QueryCacheKeyConflictException::class, fn () => $this->query()->clearCache('name')->find(2));
        // 所有拒绝结束后原名称仍应可以命中。
        $this->query()->withCache('name')->find(1);
        // 只允许初始预热执行查询，拒绝操作不应改变快照。
        self::assertCount(1, $this->db->getQueryLog());
        // 确认初始名称与分组的关联仍可用于精确删除。
        self::assertTrue(TestEntity::forgetCache('name', ['a']));
    }

    /**
     * 验证加载竞争、租期到期与删组撤销许可。
     * @return void
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 复核用例时注意：直接持有许可模拟未返回的加载者，无需依赖协程调度顺序。
     */
    public function testBusyLeaseAndTagRevocation(): void
    {
        // 直接持有许可模拟未返回的加载者，无需依赖协程调度顺序。
        $this->config->set('model_cache.query.metadata_wait_ms', 10);
        // 先建立带标签的记录再模拟无法确认的后端状态。
        $this->query()->withCache('name', tags: ['tag'])->find(1);
        $target = $this->store->last->target;
        $first = $this->store->acquire($target, true, 50)->permit;
        // 不能确认绑定时具名操作必须失败。
        $this->fails(QueryCacheStorageException::class, fn () => $this->query()->withCache('name')->find(1));
        // 未完成登记的请求不得为规避故障再次查库。
        self::assertCount(1, $this->db->getQueryLog());
        // 匿名路径仍允许直接回源。
        $this->query()->withCache()->find(1);
        // 只有匿名降级可以增加一条查询。
        self::assertCount(2, $this->db->getQueryLog());
        $second = $this->store->acquire($target, true, 50)->permit;
        // 接管后的旧令牌不能继续提交。
        self::assertSame(PublishResult::Superseded, $this->store->publish($first, 'old', 1));
        $this->store->release($first);
        $this->store->now = 50;
        // 没有后继接管者也要执行租期检查。
        self::assertSame(PublishResult::LeaseExpired, $this->store->publish($second, 'old', 1));
        $third = $this->store->acquire($target, false, 50)->permit;
        TestEntity::forgetCache(tags: ['tag']);
        // 分组换代后拒绝持有旧版本的发布。
        self::assertSame(PublishResult::TagInvalidated, $this->store->publish($third, 'old', 1));
    }

    /**
     * 验证没有请求副本时空结果和分页仍可跨调用复用。
     * @return void
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 复核用例时注意：关闭请求层才能用 SQL 次数证明共享快照独立生效。
     */
    public function testSharedNegativeAndPaginationWithoutContext(): void
    {
        // 关闭请求层才能用 SQL 次数证明共享快照独立生效。
        $this->config->set('model_cache.context.enabled', false);
        foreach ([true, false] as $force) {
            // 强制保存缺行也必须重现原生找不到模型的异常。
            $this->fails(ModelNotFoundException::class, fn () => $this->query()->withCache(force: $force)->findOrFail(42));
            // 越界空页仍须保留查询总数，不能按零行推断总数。
            self::assertSame(3, $this->query()->withCache(force: $force)->paginate(2, ['id'], 'p', 4)->total());
            // 简单分页命中要依靠额外探测行保留下一页标记。
            self::assertTrue($this->query()->withCache()->simplePaginate(2)->hasMorePages());
        }
        // 按缺行、完整分页和简单分页的原生成本核算冷读。
        self::assertCount(4, $this->db->getQueryLog());
    }

    /**
     * 检查基础模式的键格式、负缓存期限与后端失败处理。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：前缀后只接受 32 位小写摘要，例如 mcq.d. 后接 32 个 a，拒绝 mcq.d.ABC。
     */
    public function testPsr16MissNegativeExpiryAndFailures(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $state = new /**
             * 在多个 PSR 缓存调用间共享模拟状态。
             * @prompt 对照后端调用序列，分别验证明确拒绝与结果未知。
             */
            class {
            public array $items = [];
            public bool $fail = false;
        };
        // 禁止先探测存在性再取值，避免两次访问之间发生变化。
        $cache->expects(self::never())->method('has');
        // 用调用方哨兵模拟缺键，保留有效空值的区别。
        $cache->method('get')->willReturnCallback(static function ($key, $default) use ($state) {
            // 前缀后只接受 32 位小写摘要，例如 mcq.d. 后接 32 个 a，拒绝 mcq.d.ABC。
            self::assertMatchesRegularExpression('/^mcq\.d\.[a-f0-9]{32}$/', $key);
            // 缺键时返回调用者的哨兵对象，模拟基础存储区分未命中与有效数据的方式。
            return $state->items[$key] ?? $default;
        });
        // 让替身能明确拒绝写入，检查适配器是否传播结果。
        $cache->method('set')->willReturnCallback(static function ($key, $value, $ttl) use ($state) {
            // 模拟后端明确拒绝写入，保留原值供后续读取检查。
            if ($state->fail) {
                return false;
            }
            self::assertSame(2, $ttl);
            $state->items[$key] = $value;
            return true;
        });
        // 删除失败时保留原条目，模拟后端未执行操作。
        $cache->method('delete')->willReturnCallback(static function ($key) use ($state) {
            // 模拟删除未获确认，不能先移除条目再报告失败。
            if ($state->fail) {
                return false;
            }
            unset($state->items[$key]);
            return true;
        });
        // 注入可推进的毫秒时钟，精确验证基础存储到期边界。
        $this->container->set('test.store', new Psr16QueryCacheStore($cache, fn () => $this->store->now));
        // 缺少原子能力时不能按完整模式启用基础实现。
        $this->fails(QueryCacheConfigurationException::class, fn () => $this->query()->withCache()->first());
        $this->config->set('model_cache.query.mode', 'basic');
        RequestScope::run(function (): void {
            // 为不存在的主键保存短寿命匿名负缓存。
            self::assertNull($this->query()->withCache(ttl: 2, force: true)->find(42));
            // 基础后端无法保证名称独占，必须拒绝具名读取。
            $this->fails(QueryCacheConfigurationException::class, fn () => $this->query()->withCache('alias')->find(42));
            // 没有标签索引时不能承诺已完成分组失效。
            $this->fails(QueryCacheConfigurationException::class, fn () => TestEntity::forgetCache(tags: ['tag']));
        });
        $this->store->now = 1999;
        // 在有效期内应复用已确认的缺行结果。
        self::assertNull($this->query()->withCache()->find(42));
        // 拒绝的扩展能力与负缓存命中都不能增加 SQL。
        self::assertCount(1, $this->db->getQueryLog());
        $this->store->now = 2000;
        // 推进时钟后访问同一缺行，检查适配器自己的期限验证。
        $this->query()->withCache()->find(42);
        // 过期后必须再次查询数据库确认缺行。
        self::assertCount(2, $this->db->getQueryLog());
        // 基础模式仍支持根据终结方法精确删除指纹。
        self::assertTrue($this->query()->forgetCache('find', [42]));
        $state->fail = true;
        // 触发基础写入失败，观察匿名请求的降级行为。
        $this->query()->withCache()->first();
        // 后端返回删除失败时不可报告精确清理成功。
        $this->fails(QueryCacheStorageException::class, fn () => $this->query()->forgetCache('first'));
        // 刷新若未能删除旧值必须停止，不能再执行数据库读取。
        $this->fails(QueryCacheStorageException::class, fn () => $this->query()->clearCache()->first());
        // 删除失败的两条路径不得增加额外查询。
        self::assertCount(3, $this->db->getQueryLog());
    }
}
