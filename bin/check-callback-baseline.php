<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Query\QueryCacheBuilder;
use Hyperf\ModelCache\Query\Store\RedisQueryCacheStore;
use HyperfTest\ModelCache\Support\Fixture;
use HyperfTest\ModelCache\Support\TestEntity;

// 只允许显式指定本机隔离实例，避免基准写入默认测试库或共享服务。
if (
    // 写入临时行及缓存需要调用方明确开启集成验证。
    getenv('MODEL_CACHE_INTEGRATION') !== '1'
    // 主机必须显式限定在回环地址。
    || getenv('MC_TEST_MYSQL_HOST') !== '127.0.0.1'
    // 不接受缺省端口。
    || ! getenv('MC_TEST_MYSQL_PORT')
    // Redis 命令统计需要独占实例。
    || ! getenv('MC_TEST_REDIS_PORT')
) {
    throw new LogicException('Explicit isolated MySQL and Redis endpoints required.');
}
// 使用测试容器所需的项目路径，避免引入会重建数据的测试引导脚本。
define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';
// 只切换本库源码，依赖和夹具在两组进程中保持相同。
$source = realpath($argv[1] ?? dirname(__DIR__) . '/src');
// 无效路径不能悄悄退回工作区版本。
if ($source === false) {
    throw new LogicException('Missing baseline source directory.');
}
$loader = new ClassLoader();
$loader->addPsr4('Hyperf\\ModelCache\\', $source);
$loader->register(true);
foreach ([RequestScope::class, QueryCacheBuilder::class, RedisQueryCacheStore::class] as $class) {
    // 检测提前加载或 Composer 回退，否则两组可能实际测到同一版。
    if (! str_starts_with((new ReflectionClass($class))->getFileName(), $source . '/')) {
        throw new LogicException('Unexpected loaded source.');
    }
}
$redis = Fixture::redis();
// 共享查询使用单个独占客户端，排除连接创建成本。
$store = new RedisQueryCacheStore(static fn (Closure $call) => $call($redis));
$store->verify();
// 隔离本进程的查询空间和主键，避免之前的样本污染预热。
$container = Fixture::container(['query' => ['enabled' => true, 'namespace' => bin2hex(random_bytes(16)), 'store' => 'baseline']]);
$container->set('baseline', $store);
$pdo = Fixture::pdo();
$id = random_int(10000000, 99999999);
$pdo->exec("INSERT INTO mc_entities(id,name,amount) VALUES ($id,'baseline',1)");
try {
    $primary = static fn () => TestEntity::findFromCache($id);
    $orm = static function () use ($id) {
        $query = TestEntity::query();
        // 原生 Builder 会使测量退化成直接查询。
        if (! $query instanceof QueryCacheBuilder) {
            throw new LogicException('Expected cached builder.');
        }
        // 每次都走完整公开入口，避免复用带条件的 Builder。
        return $query->withCache()->find($id);
    };
    $results = [];
    foreach (['pk_local' => $primary, 'orm_local' => $orm, 'pk_shared' => $primary, 'orm_shared' => $orm] as $name => $read) {
        $local = str_ends_with($name, '_local');
        // 本地命中复用请求，跨请求命中每次建立并关闭独立范围。
        $invoke = $local ? $read : static fn () => RequestScope::run($read);
        $measure = static function () use ($invoke, $redis, $name, $id): array {
            for ($i = 0; $i < 100; ++$i) {
                $invoke();
            }
            $samples = array_fill(0, 1000, 0);
            $peak = 0;
            Fixture::$selects = 0;
            $before = $redis->info('commandstats');
            for ($i = 0; $i < 1000; ++$i) {
                memory_reset_peak_usage();
                $used = memory_get_usage();
                $start = hrtime(true);
                $row = $invoke();
                $samples[$i] = hrtime(true) - $start;
                // 在结果释放前测额外峰值，断言和排序不进入计时窗口。
                $peak = max($peak, memory_get_peak_usage() - $used);
                // 校验记录身份，防止空值或错误命中被计作快速路径。
                if ($row?->getKey() !== $id) {
                    throw new RuntimeException('Incorrect benchmark row.');
                }
                unset($row);
            }
            $after = $redis->info('commandstats');
            // 只数顶层 ORM 脚本和主键哈希读取，脚本内部命令不能另算一次往返。
            $command = str_starts_with($name, 'orm') ? 'cmdstat_eval' : 'cmdstat_hgetall';
            // Redis 未见过的命令不出现在统计表中。
            sscanf($before[$command] ?? 'calls=0', 'calls=%d', $startCalls);
            // 前后均无对应命令表示本地命中未访问该共享入口。
            sscanf($after[$command] ?? 'calls=0', 'calls=%d', $endCalls);
            $calls = $endCalls - $startCalls;
            sort($samples);
            return ['p50_us' => $samples[499] / 1000, 'p95_us' => $samples[949] / 1000, 'peak' => $peak, 'sql' => Fixture::$selects, 'calls' => $calls];
        };
        // 预热和计时共用本地范围；共享组由每次调用独立维护范围。
        $results[$name] = $local ? RequestScope::run($measure) : $measure();
        // 共享命中每次读取一次，本地命中不得访问共享入口。
        $expected = $local ? 0 : 1000;
        // 异常回源或额外共享读取会污染整轮样本。
        if (
            // 稳定热读不应执行模型查询。
            $results[$name]['sql'] !== 0
            // 后端读取次数必须与所选缓存层一致。
            || $results[$name]['calls'] !== $expected
        ) {
            // 只报告聚合统计，不输出连接参数或业务数据。
            throw new RuntimeException('Unexpected I/O: ' . $name . ' ' . json_encode($results[$name], JSON_THROW_ON_ERROR));
        }
    }
    echo json_encode(['src' => $source, 'results' => $results], JSON_THROW_ON_ERROR), PHP_EOL;
} finally {
    $pdo->exec("DELETE FROM mc_entities WHERE id=$id");
}
