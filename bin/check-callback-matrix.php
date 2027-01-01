<?php

declare(strict_types=1);

use Hyperf\Contract\ConfigInterface;
use Hyperf\Database\Model\Builder as ModelBuilder;
use Hyperf\Database\Model\Collection;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Query\CallbackCodec;
use Hyperf\ModelCache\Query\QueryCacheManager;
use Hyperf\ModelCache\Query\Store\Psr16QueryCacheStore;
use Hyperf\ModelCache\Query\Store\RedisQueryCacheStore;
use Hyperf\Paginator\LengthAwarePaginator;
use HyperfTest\ModelCache\Support\Fixture;
use HyperfTest\ModelCache\Support\TestEntity;
use Psr\SimpleCache\CacheInterface;

// 只对已初始化的隔离实例创建临时样本，禁止使用夹具的缺省端口。
if (
    // 必须显式允许集成测试写入。
    getenv('MODEL_CACHE_INTEGRATION') !== '1'
    // 限定数据库为本地临时实例。
    || getenv('MC_TEST_MYSQL_HOST') !== '127.0.0.1'
    // 两个端口都要在连接前核实。
    || ! getenv('MC_TEST_MYSQL_PORT')
    // Redis 夹具固定连接回环地址。
    || ! getenv('MC_TEST_REDIS_PORT')
) {
    throw new LogicException('Explicit isolated MySQL and Redis endpoints required.');
}
// 只加载当前工作区依赖，不重建测试表。
define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';

// 单独指定样本便于在独立进程复测慢路径。
$shape = $argv[1] ?? 'array';
// 短跑仅用于检查夹具，正式验收每轮至少一千次。
$size = (int) ($argv[2] ?? 1000);
// 分位数必须有实际观测值。
if ($size < 1) {
    throw new InvalidArgumentException('Positive sample count required.');
}
// 每轮独占命名空间，排除上轮残留命中。
$container = Fixture::container(['query' => ['namespace' => bin2hex(random_bytes(16))]]);
$settings = $container->get(ConfigInterface::class);
$redis = Fixture::redis();
$stats = (object) ['io' => 0, 'fault' => false, 'runs' => 0];
// 后端调用按借连接计数，启动自检在采样之前完成。
$store = new RedisQueryCacheStore(static function (Closure $op) use ($redis, $stats) {
    ++$stats->io;
    // 只在故障样本中模拟取得连接失败，不能污染正常共享测量。
    if ($stats->fault) {
        throw new RuntimeException('Injected borrow failure.');
    }
    return $op($redis);
});
$store->verify();
$container->set('matrix', $store);
$model = new TestEntity();
$id = random_int(10000000, 99999999);
$db = Fixture::pdo();
$db->exec("INSERT INTO mc_entities(id,name,amount) VALUES ($id,'matrix',1)");
try {
    $load = static function (ModelBuilder $builder) use ($id, $shape, $stats) {
        ++$stats->runs;
        // 所有样本执行同一条主键查询，集合在内存中组装为独立模型。
        $row = $builder->findOrFail($id, ['id', 'name', 'amount']);
        return match ($shape) {
            // 最小业务结果用于区分固定协调开销。
            'scalar' => $row->getKey(),
            // 多个短字段保留遍历和键编码成本。
            'array' => array_fill(0, 32, str_repeat($row->getAttribute('name'), 12)),
            // 每个成员独立，不能让共享对象身份导致跳过。
            'models' => new Collection(array_map(static fn () => clone $row, range(1, 320))),
            // 大字段页接近一兆字节编码上限。
            'page' => new LengthAwarePaginator(array_fill(0, 32, str_repeat($row->getAttribute('name'), 4050)), 100, 32, 1),
            // Base64 展开前就应拒绝此字符串。
            'oversize' => str_repeat($row->getAttribute('name'), 150000),
            // 防止拼写错误导致静默测量其他场景。
            default => throw new InvalidArgumentException('Unknown result shape.'),
        };
    };
    // 同一校验摘要下重新编码末次返回值，比较完整业务结果和具体类型。
    $codec = new CallbackCodec(['self' => $model], str_repeat('0', 64));
    // 使用未加缓存的实际业务值建立参照。
    $sample = $load($model->newQuery());
    $bytes = $codec->encode($sample);
    $oversize = $shape === 'oversize';
    // 防止本应命中的样本实际走了不支持类型或容量绕过。
    if (($bytes === null) !== $oversize) {
        throw new RuntimeException('Unexpected snapshot eligibility.');
    }
    // 超限使用原字符串比较，其他样本用整份协议字节比较。
    $expected = $bytes ?? $sample;
    $results = [];
    $modes = ['native', 'disabled', 'cold', 'context', 'redis', 'promoted', 'fault'];
    // 只在数组对照组使用每次新键，避免保留上千份大分页样本。
    if ($shape === 'array') {
        $cache = Mockery::mock(CacheInterface::class);
        // 提前检查生成的替身是否满足当前安装的 PSR-16 版本。
        if (! $cache instanceof CacheInterface) {
            throw new LogicException('Invalid PSR-16 fixture.');
        }
        $pool = new /**
         * 在独立的读写回调之间保存同一组 PSR-16 封装。
         * @prompt 仅统计适配器成本，不引入额外网络往返。
         */ class {
            /** @var array<string,array> 按适配器生成的外部键保存原值。 */
            public array $values = [];
        };
        // 真实 PSR-16 外壳配合内存替身，单独统计每次 get 与 set。
        $cache->shouldReceive('get')->andReturnUsing(static function (string $key, mixed $missing) use ($stats, $pool) {
            ++$stats->io;
            // 缺失必须返回适配器提供的哨兵。
            return $pool->values[$key] ?? $missing;
        });
        // 样本生命周期短于默认 TTL，过期校验仍由适配器执行。
        $cache->shouldReceive('set')->andReturnUsing(static function (string $key, array $value) use ($stats, $pool): bool {
            ++$stats->io;
            $pool->values[$key] = $value;
            return true;
        });
        // 与 Redis 组分开配置，避免两种后端混算延迟。
        $container->set('basic', new Psr16QueryCacheStore($cache));
        array_push($modes, 'basic_cold', 'basic', 'redis_cold');
    }
    foreach ($modes as $mode) {
        // 未发布的样本没有本地提升路径。
        if (
            // 超限不允许占用缓存。
            $oversize
            // 仍须测量真实 Redis 预留和释放。
            && $mode === 'promoted'
        ) {
            continue;
        }
        $stats->fault = $mode === 'fault';
        $basic = str_starts_with($mode, 'basic');
        $shared = in_array($mode, ['disabled', 'redis', 'redis_cold', 'promoted', 'fault'], true);
        // PSR-16 只走精确键，不向适配器要求原子许可。
        $settings->set('model_cache.query.mode', $basic ? 'basic' : 'atomic');
        // 关闭时仍配置存储，任何误用都能从借用次数看出。
        $settings->set('model_cache.query.store', $shared ? 'matrix' : ($basic ? 'basic' : null));
        $settings->set('model_cache.callback_query.enabled', $mode !== 'disabled');
        // 请求副本已有相同标签时不能再次访问 Redis。
        $tags = $mode === 'promoted' ? ['same'] : [];
        $sequence = 0;
        // 共享冷读每次使用新键，保留真实未命中及写入成本。
        $read = str_ends_with($mode, '_cold') ? static function () use ($model, $load, $mode, &$sequence) {
            return $model->cacheQuery($load, $mode . ++$sequence);
        } : static fn () => $model->cacheQuery($load, $mode, tags: $tags);
        $invoke = match ($mode) {
            // 与公开方法一样，每次原生调用创建新 Builder。
            'native' => static fn () => $load($model->newQuery()),
            // 每次关闭独立请求，保证冷读或强制走共享层。
            'cold', 'redis', 'fault', 'basic_cold', 'basic', 'redis_cold' => static fn () => RequestScope::run($read),
            // 其余组在同一请求中测量。
            default => $read,
        };
        // 超限样本没有可复用副本。
        $hit = ! $oversize
            // 只有预热后复用同一请求或共享键的场景应当命中。
            && in_array($mode, ['context', 'redis', 'promoted', 'basic'], true);
        // 本地稳定命中无借用；超限共享读需额外释放一次许可。
        $calls = match ($mode) {
            // 只在预留后拒绝的样本执行第二次调用。
            'redis' => $oversize ? 2 : 1,
            // 冷读需要一次读取及一次发布。
            'basic_cold', 'redis_cold' => 2,
            // 基础适配器使用一次 get 完成命中。
            'basic' => 1,
            // 一次借用失败后只允许回源。
            'fault' => 1,
            // 其他路径均不得读写共享层。
            default => 0,
        };
        // 预热后仅可编码的冷读样本应持续成功发布。
        $publishes = ! $oversize
            // 故障降级、关闭及稳定命中均不发布。
            && in_array($mode, ['cold', 'basic_cold', 'redis_cold'], true);
        $results[$mode] = RequestScope::run(static function () use ($invoke, $mode, $size, $hit, $calls, $expected, $codec, $stats, $publishes): array {
            for ($i = 0; $i < 100; ++$i) {
                $invoke();
            }
            $times = array_fill(0, $size, 0);
            $peak = 0;
            $initial = clone $stats;
            $queries = Fixture::$selects;
            $before = QueryCacheManager::counters();
            for ($i = 0; $i < $size; ++$i) {
                unset($result);
                memory_reset_peak_usage();
                $base = memory_get_usage();
                $start = hrtime(true);
                $result = $invoke();
                $times[$i] = hrtime(true) - $start;
                // 保留结果直到完成峰值采样，校验与排序不计入延迟。
                $peak = max($peak, memory_get_peak_usage() - $base);
            }
            $after = QueryCacheManager::counters();
            $io = $stats->io - $initial->io;
            $runs = $stats->runs - $initial->runs;
            $sql = Fixture::$selects - $queries;
            // 原生调用不记入库内计数，外部闭包和 SQL 仍须逐次对应。
            $invocations = ($after['callback_invoked'] ?? 0) - ($before['callback_invoked'] ?? 0);
            // 从未成功发布的组可能没有对应计数器。
            $loaded = ($after['callback_loaded'] ?? 0) - ($before['callback_loaded'] ?? 0);
            // 任何错误结果或额外回源都使整组数据无效。
            if (
                // 不可编码的大字符串直接按内容比较。
                ($codec->encode($result) ?? $result) !== $expected
                // 热读不能再次执行闭包。
                || $runs !== ($hit ? 0 : $size)
                // 每次实际执行只能产生一次查询。
                || $sql !== $runs
                // 直接调用绕过库内指标。
                || $invocations !== ($mode === 'native' ? 0 : $runs)
                // 不能将提交失败误判为快速冷读。
                || $loaded !== ($publishes ? $size : 0)
                // 同时约束热读、关闭、故障和许可释放。
                || $io !== $calls * $size
            ) {
                throw new RuntimeException("Invalid $mode: SQL=$sql runs=$runs invoked=$invocations io=$io");
            }
            sort($times);
            // 最近秩分位数，纳秒转微秒。
            return ['p50' => $times[(int) ceil($size * .5) - 1] / 1000, 'p95' => $times[(int) ceil($size * .95) - 1] / 1000,
                'peak' => $peak, 'sql' => $sql, 'callbacks' => $runs, 'io' => $io];
        });
    }
    // 超限没有载荷，不能把业务原值长度误报成存储字节数。
    echo json_encode(['shape' => $shape, 'bytes' => $bytes === null ? null : strlen($bytes), 'samples' => $size, 'results' => $results], JSON_THROW_ON_ERROR), PHP_EOL;
} finally {
    // 仅删除成功插入的本轮主键。
    $db->exec("DELETE FROM mc_entities WHERE id=$id");
}
