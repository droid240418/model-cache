<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Integration;

use Exception;
use HyperfTest\ModelCache\Support\ChainEntity;
use HyperfTest\ModelCache\Support\ChainProbe;
use HyperfTest\ModelCache\Support\Fixture;
use HyperfTest\ModelCache\Support\TestEntity;
use Hyperf\Database\Exception\QueryException;
use Hyperf\Database\Model\Builder;
use Hyperf\Database\Model\Collection;
use Hyperf\Database\MySqlConnection;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Exception\QueryCacheException;
use Hyperf\ModelCache\Query\QueryCacheBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Throwable;

/**
 * 用真实 MySQL 补足内存夹具无法验证的锁、二进制字段与写入语义。
 * @prompt SQLite 无法证明锁和写连接路由，保留真实数据库对照。
 */
final class QueryPrototypeMysqlTest extends TestCase
{
    /**
     * 只在明确启用隔离服务时初始化集成容器。
     * @return void
     * @throws ContainerExceptionInterface 初始化测试监听器失败
     * @throws NotFoundExceptionInterface 测试容器缺少监听器
     * @prompt 同一测试进程可能复用容器和模型静态状态，单独运行及整套运行都应得到相同结果。
     */
    protected function setUp(): void
    {
        // 真实 MySQL 语法对照只允许在明确启用的隔离环境运行。
        if (getenv('MODEL_CACHE_INTEGRATION') !== '1') {
            self::markTestSkipped('Isolated MySQL required.');
        }
        Fixture::container();
    }

    /**
     * 用实际 MySQL 连接验证闭包直接返回集合、修改模型和刷新。
     * @return void
     * @throws Throwable 数据库读取或请求复放失败
     * @prompt 不依赖测试行的可变业务字段，只比较固定主键和二进制表达式。
     */
    public function testCallbackCollectionOnMysql(): void
    {
        Fixture::container(['callback_query' => ['enabled' => true]]);
        RequestScope::run(static function (): void {
            // 使用已有的隔离种子表，不写入额外测试行。
            $model = (new TestEntity())->setTable('user');
            $db = $model->getConnection();
            self::assertInstanceOf(MySqlConnection::class, $db);
            $db->enableQueryLog();
            $db->flushQueryLog();
            $load = static function (Builder $query): Collection {
                // 同时验证二进制列和无主键别名投影。
                $query->selectRaw("id AS source_id, X'00FF' AS payload");
                $query->where('id', 1);
                return $query->get();
            };
            $cold = $model->cacheQuery($load, 'mysql');
            $first = $cold->first();
            $first->setAttribute('payload', 'changed');
            $hot = $model->cacheQuery($load, 'mysql');
            self::assertNotSame($cold, $hot);
            self::assertCount(1, $hot);
            // 热读不受冷读对象变化影响。
            self::assertSame("\0\xff", $hot->first()->getAttribute('payload'));
            // 只有第一次读取执行查询。
            self::assertCount(1, $db->getQueryLog());
            $model->clearQueryCache($load, 'mysql');
            // 刷新必须再读一次。
            self::assertCount(2, $db->getQueryLog());
        });
    }

    /**
     * 带锁和联合查询在两种显式模式下都必须执行数据库读取。
     * @return void
     * @throws QueryException 加锁读取或联合查询失败
     * @throws Throwable 探针工厂初始化或水合事件失败
     * @prompt 复核用例时注意：预填数据库中不存在的行；误复放会返回一行，误刷新会改变清理计数。
     */
    public function testLockedAndUnionReadsAlwaysUseMysql(): void
    {
        foreach (['clearCache', 'withCache'] as $mode) {
            foreach (['lockForUpdate', 'sharedLock', 'union'] as $method) {
                $builder = ChainEntity::query();
                self::assertInstanceOf(ChainProbe::class, $builder);
                // 预填数据库中不存在的行；误复放会返回一行，误刷新会改变清理计数。
                $builder->slot = ['rows' => [['id' => -1]]];
                $builder->where('id', -1);
                // 联合查询需要第二个构造器，用无匹配主键保持原测试数据可比较。
                if ($method === 'union') {
                    // 用无匹配行的分支触发联合查询，保持结果集为空。
                    $builder->union(ChainEntity::query()->where('id', -2));
                } else {
                    // 其他绕过条件可直接调用无参方法，避免附带额外筛选改变被测行为。
                    $builder->{$method}();
                }
                // 从被测构造器取得实际执行连接，确保 SQL 计数对应本次查询。
                $db = $builder->getQuery()->getConnection();
                self::assertInstanceOf(MySqlConnection::class, $db);
                $db->enableQueryLog();
                $db->flushQueryLog();
                // 普通读取和刷新绕过缓存后都应保留原生空集合。
                self::assertCount(0, $builder->{$mode}()->get());
                // 绕过仍须执行一次真实查询，不能重复回源。
                self::assertCount(1, $db->getQueryLog());
                self::assertSame(0, $builder->clears);
                // 绕过也要消费选项，避免污染下一次终结操作。
                self::assertNull($builder->pendingOptions());
            }
        }
    }

    /**
     * 无主键投影需保留二进制、空串和 null，事务内的临时值不能覆盖请求副本。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws Exception 测试数据库无法切换事务状态
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：固定同一条记录以便回滚前后对照。
     */
    public function testRealProjectionAndTransactionIsolation(): void
    {
        Fixture::container(['query' => ['enabled' => true]]);
        $pdo = Fixture::pdo();
        $pdo->exec("INSERT INTO mc_entities(id,name,secret,payload,amount) VALUES (10003,'','hidden',X'00FF',NULL)");
        try {
            RequestScope::run(function (): void {
                $query = TestEntity::query();
                self::assertInstanceOf(QueryCacheBuilder::class, $query);
                // 在事务和锁测试中复用同一份无主键投影。
                $query
                    // 固定同一条记录以便回滚前后对照。
                    ->where('id', 10003)
                    // 刻意去掉主键，覆盖空串、隐藏字段、非 UTF-8 字节和 null。
                    ->select(['name', 'secret', 'payload', 'amount']);
                // 事务必须开启在查询实际使用的连接上。
                $db = $query->getQuery()->getConnection();
                // 克隆后预热名称，保留原构造器供锁和回滚路径比较。
                $row = (clone $query)->withCache('row')->first();
                // 逐字节核对原始属性，空串、不可见列和空值都不能丢失。
                self::assertSame(['name' => '', 'secret' => 'hidden', 'payload' => "\x00\xff", 'amount' => null], $row->getAttributes());
                $db->beginTransaction();
                try {
                    $db->update("update mc_entities set name = 'dirty' where id = 10003");
                    // 事务内刷新应看见本连接尚未提交的修改。
                    self::assertSame('dirty', (clone $query)->clearCache('row')->first()->getAttribute('name'));
                    // 事务期禁止撤销事务外预热的名称。
                    self::assertFalse(TestEntity::forgetCache('row'));
                } finally {
                    $db->rollBack();
                }
                foreach (['lockForUpdate', 'sharedLock', 'useWritePdo'] as $method) {
                    $locked = clone $query;
                    $locked->{$method}();
                    // 锁与写库要求必须真实执行，即使调用者指定刷新。
                    $locked->clearCache()->first();
                }
                self::assertSame(5, Fixture::$selects);
                // 回滚后匿名读取仍应复用原始投影，不能暴露事务脏值。
                self::assertSame($row->getAttributes(), $query->withCache()->first()->getAttributes());
                self::assertSame(5, Fixture::$selects);
            });
        } finally {
            $pdo->exec('DELETE FROM mc_entities WHERE id = 10003');
        }
    }

    /**
     * 验证透传写入消费一次性选项且不清理查询快照。
     * @return void
     * @throws Exception 测试数据库无法切换事务状态
     * @throws Throwable 探针工厂初始化或查询分派失败
     * @prompt 复核用例时注意：每轮回滚，保证两种模式从相同数据库状态开始。
     */
    public function testUpsertDoesNotReadOrClearSnapshots(): void
    {
        // 每轮回滚，保证两种模式从相同数据库状态开始。
        foreach (['withCache', 'clearCache'] as $mode) {
            $builder = ChainEntity::query();
            self::assertInstanceOf(ChainProbe::class, $builder);
            // 用写入所在连接控制每轮回滚。
            $db = $builder->getQuery()->getConnection();
            $db->beginTransaction();
            try {
                // 让透传写入消费两种读取选项，检查是否意外改走缓存。
                $builder->{$mode}()->upsert([['id' => 10001, 'name' => 'probe']], ['id'], ['name']);
                // 写入结束后不能残留待用的读取模式。
                self::assertNull($builder->pendingOptions());
                self::assertSame(0, $builder->clears);
                // 在回滚前独立查证写入生效，排除空操作。
                self::assertTrue(ChainEntity::query()->where('id', 10001)->exists());
            } finally {
                $db->rollBack();
            }
        }
    }
}
