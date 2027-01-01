<?php

declare(strict_types=1);

use Hyperf\Context\Context;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Database\Model\Builder as ModelBuilder;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Query\QueryCacheManager;
use Hyperf\ModelCache\Query\Store\RedisQueryCacheStore;
use HyperfTest\ModelCache\Support\Fixture;
use HyperfTest\ModelCache\Support\TestEntity;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

// 只允许显式指定的本地隔离库，夹具固定使用回环地址上的 Redis。
if (
    // 脚本会写入临时样本和随机缓存空间。
    getenv('MODEL_CACHE_INTEGRATION') !== '1'
    // 不得使用远程服务。
    || getenv('MC_TEST_MYSQL_HOST') !== '127.0.0.1'
    // 不允许隐式解析数据库端口。
    || ! getenv('MC_TEST_MYSQL_PORT')
    // 不允许隐式解析共享后端端口。
    || ! getenv('MC_TEST_REDIS_PORT')
) {
    throw new LogicException('Explicit isolated MySQL and Redis endpoints required.');
}
// 使用已准备的表，禁止重新初始化其他测试数据。
define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

// 竞争与补登记均使用真实的公开方法，按整组延迟分别计时。
Coroutine\run(static function (): void {
    // 每轮独立命名空间，禁止继承上次验收的标签。
    $container = Fixture::container(['callback_query' => ['enabled' => true], 'query' => ['namespace' => bin2hex(random_bytes(16))]]);
    $model = new TestEntity();
    $id = random_int(10000000, 99999999);
    $db = Fixture::pdo();
    $db->exec("INSERT INTO mc_entities(id,name,amount) VALUES ($id,'matrix',1)");
    try {
        // 预建独占连接，避免每批重新建连以及协程间共用套接字。
        $connections = [];
        for ($i = 0; $i < 16; ++$i) {
            $connections[] = $model->getConnection();
            Context::destroy(Fixture::class);
        }
        $redis = Fixture::redis();
        $stats = (object) ['io' => 0];
        // 仅串行补登记使用此客户端，协程竞争只测试请求层。
        $store = new RedisQueryCacheStore(static function (Closure $op) use ($redis, $stats) {
            ++$stats->io;
            return $op($redis);
        });
        $store->verify();
        $container->set('matrix', $store);
        // 与数组基准保持相同的内容和键布局。
        $expected = array_fill(0, 32, str_repeat('matrix', 12));
        $batch = static function () use ($connections, $model, $id, $expected): void {
            $gate = new Channel(1);
            $tasks = [];
            $before = QueryCacheManager::counters();
            $load = static function (ModelBuilder $query) use ($gate, $id): array {
                // 持有占位，直到父协程核实其余读者均已进入等待队列。
                if (! $gate->pop(2)) {
                    throw new RuntimeException('Missing contention barrier.');
                }
                // 真实查询只允许执行一次。
                $row = $query->findOrFail($id, ['id', 'name', 'amount']);
                // 数组键和值均由缓存协议复放。
                return array_fill(0, 32, str_repeat($row->getAttribute('name'), 12));
            };
            foreach ($connections as $connection) {
                $tasks[] = RequestScope::spawn(static function () use ($model, $load, $connection): array {
                    Context::set(Fixture::class, $connection);
                    try {
                        return $model->cacheQuery($load, 'batch');
                    } finally {
                        Context::destroy(Fixture::class);
                    }
                });
            }
            // 预建连接不让出协程，spawn 返回时应有一位加载者和十五位等待者。
            if ((QueryCacheManager::counters()['request_wait'] ?? 0) - ($before['request_wait'] ?? 0) !== 15) {
                throw new RuntimeException('Expected fifteen waiters.');
            }
            $gate->push(true);
            foreach ($tasks as $task) {
                // 所有返回值均保留到请求结束，峰值包含同时持有的十六份结果。
                if ($task->await() !== $expected) {
                    throw new RuntimeException('Wrong batch result.');
                }
            }
            $after = QueryCacheManager::counters();
            // 即使所有查询结果相同，也要排除重复回源及绕过。
            foreach (['callback_invoked' => 1, 'callback_loaded' => 1, 'callback_hit_context' => 15] as $key => $count) {
                // 首批计数器尚未出现，从零起算。
                if (($after[$key] ?? 0) - ($before[$key] ?? 0) !== $count) {
                    throw new RuntimeException("Unexpected $key count.");
                }
            }
        };
        foreach (['batch', 'register'] as $mode) {
            $registration = $mode === 'register';
            // 关联验收要求真实共享命中，竞争验收仅共享请求状态。
            $container->get(ConfigInterface::class)->set('model_cache.query.store', $registration ? 'matrix' : null);
            $times = [];
            $peak = $io = $queries = 0;
            for ($i = -100; $i < 1000; ++$i) {
                // 每次以固定初始标签重新发布，准备成本不计入补登记。
                if ($registration) {
                    $model->clearQueryCache(static fn () => $expected, 'tag', tags: ['base']);
                }
                $before = $stats->io;
                $selects = Fixture::$selects;
                memory_reset_peak_usage();
                $used = memory_get_usage();
                $start = hrtime(true);
                // 共享补登记必须读取候选，校验后按代次再提交。
                if ($registration) {
                    // 回源哨兵不能与正确结果相同。
                    if ($model->cacheQuery(static fn () => [], 'tag', tags: ['added']) !== $expected) {
                        throw new RuntimeException('Registration missed the original payload.');
                    }
                } else {
                    // 每批重建请求，保证十六个调用争用新的占位。
                    RequestScope::run($batch);
                }
                $duration = hrtime(true) - $start;
                // 单批检查，不能用跨批平均数掩盖额外调用。
                if (
                    // 共享补登记两次，纯请求竞争零次。
                    $stats->io - $before !== ($registration ? 2 : 0)
                    // 只有竞争中的唯一加载者查询数据库。
                    || Fixture::$selects - $selects !== ($registration ? 0 : 1)
                ) {
                    throw new RuntimeException("Unexpected $mode I/O.");
                }
                // 预热批次同样校验结果，但不进入报告。
                if ($i >= 0) {
                    // 记录整轮中单批额外峰值的最大值。
                    $peak = max($peak, memory_get_peak_usage() - $used);
                    $times[] = $duration;
                    $io += $stats->io - $before;
                    $queries += Fixture::$selects - $selects;
                }
            }
            sort($times);
            // 输出整批分位数，禁止把批延迟除以并发数当作单次耗时。
            echo json_encode(['mode' => $mode, 'p50' => $times[499] / 1000, 'p95' => $times[949] / 1000,
                'peak' => $peak, 'sql' => $queries, 'io' => $io], JSON_THROW_ON_ERROR), PHP_EOL;
        }
    } finally {
        // 清理本次写入的测试行，随机空间由隔离实例销毁。
        $db->exec("DELETE FROM mc_entities WHERE id=$id");
    }
});
