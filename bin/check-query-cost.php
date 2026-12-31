<?php

declare(strict_types=1);

use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Query\QueryCacheBuilder;
use Hyperf\ModelCache\Query\Store\RedisQueryCacheStore;
use HyperfTest\ModelCache\Support\Fixture;
use HyperfTest\ModelCache\Support\TestEntity;

// 基准会写入测试行并读取实例级统计，必须由调用方显式确认隔离环境。
if (getenv('MODEL_CACHE_INTEGRATION') !== '1') {
    throw new LogicException('Requires isolated model-cache services.');
}
require dirname(__DIR__) . '/tests/bootstrap.php';

/**
 * 采集服务器累计计数，前后差值只有在独占测试实例时才能归因到本次读取。
 * @param Redis $redis 执行基准的单机连接
 * @return array<string,int> 按命令名索引的调用次数
 */
function commandCounts(Redis $redis): array
{
    $stats = $redis->info('commandstats');
    $counts = [];
    foreach (['eval', 'time', 'hget', 'hsetex', 'hpexpiretime', 'hdel'] as $command) {
        // Redis 尚未执行过的命令不会出现在统计中，按零计算首轮增量。
        sscanf($stats['cmdstat_' . $command] ?? 'calls=0', 'calls=%d', $counts[$command]);
    }
    return $counts;
}

// 每轮使用独立随机范围，避免上次留下的快照改变冷读和预热次数。
$container = Fixture::container(['query' => ['enabled' => true, 'namespace' => bin2hex(random_bytes(16)), 'store' => 'cost', 'ttl' => 60]]);
// 从分页组件自身加载接口绑定，确保对照和缓存路径使用相同分页实现。
foreach ((new Hyperf\Paginator\ConfigProvider())()['dependencies'] as $interface => $implementation) {
    $container->define($interface, $implementation);
}
$redis = Fixture::redis();
// 独占同一客户端测量脚本调用，避免将连接创建开销算作每次命中成本。
$store = new RedisQueryCacheStore(static fn (Closure $op) => $op($redis));
$store->verify();
$container->set('cost', $store);
$pdo = Fixture::pdo();
$first = random_int(10000000, 99999999);
$last = $first + 499;
$rows = [];
for ($id = $first; $id <= $last; ++$id) {
    $rows[] = "($id,REPEAT('x',64))";
}
// 一次插入固定测试数据，避免准备工作进入后面的查询测量窗口。
$pdo->exec('INSERT INTO mc_entities(id,name) VALUES ' . implode(',', $rows));
try {
    echo "rows mode sql eval inner bytes peak_delta median_ms p95_ms\n";
    foreach ([1, 20, 500] as $size) {
        $read = static function (string $mode, int $i = 0) use ($size, $first, $last) {
            $query = TestEntity::query();
            // 未接入查询构造器时测到的只是原生读取，不能据此报告缓存耗时。
            if (! $query instanceof QueryCacheBuilder) {
                throw new LogicException('Missing query builder');
            }
            // 固定集合和排序后再调整绑定，确保不同模式测量的是同一页数据。
            $query
                // 固定在本轮插入的 500 行内，避免冷读的附加条件改变命中集合。
                ->whereBetween('id', [$first, $last])
                // 保证原生与缓存分页按同一顺序返回。
                ->orderBy('id');
            // 每轮改变绑定但保持结果集相同，避免把主动删除的耗时算进冷读。
            if ($mode === 'cold') {
                // Distinct bindings keep every measured read cold without a measured delete.
                $query->where('id', '>', $first - $i - 1);
            }
            // 不同页容量产生不同指纹，名称按容量区分以免触发名称冲突。
            if ($mode === 'named') {
                $query->withCache('page' . $size, tags: ['bench']);
            } elseif ($mode !== 'native') {
                // 其余缓存场景共用自动指纹；原生对照组完全不设置缓存选项。
                $query->withCache();
            }
            // 单条读取不需要总数，分页样本则包含计数与取行两部分成本。
            return $size === 1 ? $query->first(['id', 'name']) : $query->paginate($size, ['id', 'name'], 'p', 1);
        };
        // 以原生结果的序列化表示作对照，同时核对字段类型、行序和分页结构。
        $expected = serialize($read('native')->toArray());
        $read('redis');
        foreach (['native', 'cold', 'redis', 'named', 'local'] as $mode) {
            $measure = static function () use ($read, $expected, $mode, $size, $redis): void {
                // 在统计窗口前完成一次共享层提升，排除请求副本首次装载的开销。
                if ($mode === 'local') {
                    $read('local');
                }
                // 名称首次登记包含额外校验，必须在稳定命中的统计窗口外完成。
                if ($mode === 'named') {
                    // 首次补登记单列计费，不能把候选校验和提交混入稳定命中样本。
                    $beforeSql = Fixture::$selects;
                    $start = commandCounts($redis);
                    $read('named');
                    $end = commandCounts($redis);
                    // 分开报告顶层脚本和全部命令增量，防止将内部命令误认为额外的网络往返。
                    printf("%d register eval=%d total=%d\n", $size, $end['eval'] - $start['eval'], array_sum($end) - array_sum($start));
                    // 补登记只允许候选校验与提交两次脚本调用，额外 SQL 表明错误回源。
                    if (
                        // 为已有快照登记名称不应再次访问数据库。
                        Fixture::$selects !== $beforeSql
                        // 候选校验和登记提交各需一次脚本，多一次就改变了成本模型。
                        || $end['eval'] - $start['eval'] !== 2
                    ) {
                        throw new RuntimeException('Unexpected registration cost.');
                    }
                }
                $counts = commandCounts($redis);
                Fixture::$selects = 0;
                $peak = 0;
                $samples = [];
                for ($i = 0; $i < 100; ++$i) {
                    memory_reset_peak_usage();
                    $base = memory_get_usage();
                    $start = hrtime(true);
                    // 只有本地命中复用同一范围，其他样本每次隔离以免被请求层截获。
                    $result = $mode === 'local' ? $read($mode, $i) : RequestScope::run(static fn () => $read($mode, $i));
                    $samples[] = (hrtime(true) - $start) / 1e6;
                    // 扣除采样前已占用的内存，保留所有轮次中最大的增量。
                    $peak = max($peak, memory_get_peak_usage() - $base);
                    // 结果形状或行序不同会改变序列化成本，不能纳入同一组性能对照。
                    if (serialize($result->toArray()) !== $expected) {
                        throw new RuntimeException('Result differs from native ORM');
                    }
                    unset($result);
                }
                $after = commandCounts($redis);
                $evals = $after['eval'] - $counts['eval'];
                $inner = array_sum($after) - array_sum($counts) - $evals;
                sort($samples);
                // 将百次调用总数归一到每次读取，耗时取排序后的中位与第 95 百分位样本。
                printf("%d %s %.2f %.2f %.2f %d %d %.3f %.3f\n", $size, $mode, Fixture::$selects / 100, $evals / 100,
                    $inner / 100, strlen($expected), $peak, $samples[49], $samples[94]);
                // 百轮原生与冷读每次查一条或查总数加页面；所有稳定命中均不应访问数据库。
                $sql = in_array($mode, ['native', 'cold'], true) ? ($size === 1 ? 100 : 200) : 0;
                $calls = match ($mode) {
                    // 冷读先预留再发布，每轮需要两次脚本调用。
                    'cold' => 200,
                    // 稳定命中已完成关联登记，无论是否命名都只读取一次共享层。
                    'named', 'redis' => 100,
                    // 原生查询和请求副本都不应借用 Redis 连接执行脚本。
                    default => 0,
                };
                // 实例级计数异常可能来自其他流量，拒绝将受污染的样本判为通过。
                if (
                    // 数据库调用数能识别意外回源或重复计数。
                    Fixture::$selects !== $sql
                    // 脚本调用数能识别多余的远端读取和登记。
                    || $evals !== $calls
                ) {
                    throw new RuntimeException('Unexpected SQL or Redis calls; use an idle isolated instance.');
                }
            };
            // 本地基准的预热与采样必须处于同一个请求，才能持续命中请求副本。
            if ($mode === 'local') {
                RequestScope::run($measure);
            } else {
                // 其他模式由每次读取建立独立范围，避免额外嵌套请求的生命周期成本。
                $measure();
            }
        }
    }
} finally {
    $pdo->exec("DELETE FROM mc_entities WHERE id BETWEEN $first AND $last");
}
