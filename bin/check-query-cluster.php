<?php

declare(strict_types=1);

use Hyperf\ModelCache\Query\Store\PublishResult;
use Hyperf\ModelCache\Query\Store\QueryTarget;
use Hyperf\ModelCache\Query\Store\RedisQueryCacheStore;

require dirname(__DIR__) . '/vendor/autoload.php';
// 集群基准会写入并删除测试键，必须显式启用隔离环境并指定种子节点。
if (
    // 未确认隔离环境时禁止向集群写入样本。
    getenv('MODEL_CACHE_INTEGRATION') !== '1'
    // 没有种子节点就无法定位测试集群，不能回退到默认实例。
    || ! $seeds = getenv('MC_TEST_CLUSTER_SEEDS')
) {
    throw new LogicException('Explicit isolated cluster required.');
}
// 使用传入的全部种子发现拓扑，限制连接和读取时间，防止断开节点拖住基准。
$client = new RedisCluster(null, explode(',', $seeds), 2, 2);
// 基准独占客户端，所有测量操作复用连接，避免混入连接池初始化成本。
$store = new RedisQueryCacheStore(static fn (Closure $op) => $op($client));
$node = $client->_masters()[0];
$ranges = $client->rawCommand($node, 'CLUSTER', 'SLOTS');
// 每轮单独分配命名空间，防止预热命中上次留下的键。
$namespace = bin2hex(random_bytes(16));
$queries = [];
$keys = [];
try {
    // 同一查询在不同范围中分槽，按实际路由归属统计，不能假设每个节点分到相同数量的范围。
    for ($i = 0; $i < 60; ++$i) {
        $scope = hash('sha256', $namespace . ':' . $i);
        $keys[] = $key = 'mcq:v1:{' . $scope . '}';
        $slot = $client->rawCommand($node, 'CLUSTER', 'KEYSLOT', $key);
        foreach ($ranges as [$first, $last, $primary]) {
            // 按集群返回的闭区间判定主节点，边界槽也要纳入正确的端口统计。
            if (
                // 槽范围包含起点，排除落在前一个分片的样本。
                $slot >= $first
                // 终点也属于本节点，超过它的样本继续匹配后续范围。
                && $slot <= $last
            ) {
                // 不同范围使用相同查询、名称和标签，只让路由差异影响测量。
                $target = new QueryTarget($scope, md5('query'), hash('sha256', 'query'), hash('sha256', 'name'), [hash('sha256', 'tag')], 16, 32, 1048576);
                $permit = $store->acquire($target, false, 30000)->permit;
                // 未获许可时跳过发布；只有明确写入固定大小载荷后才能把该槽加入稳定命中样本。
                if (
                    // 没有预留许可时立即停止，不能把空许可传给发布接口。
                    ! $permit
                    // 预热必须确认发布成功，避免把冷读计入命中耗时。
                    || $store->publish($permit, str_repeat('x', 1024), 60) !== PublishResult::Published
                ) {
                    throw new RuntimeException('Warmup failed.');
                }
                $queries[] = [$target, $slot, $primary[1]];
                break;
            }
        }
    }
    foreach (['distributed', 'hot'] as $mode) {
        $samples = $slots = [];
        $start = hrtime(true);
        for ($i = 0; $i < 1200; ++$i) {
            // 热点场景固定访问首个范围，分散场景则轮询所有预热过的范围。
            [$target, $slot, $port] = $queries[$mode === 'hot' ? 0 : $i % count($queries)];
            $before = hrtime(true);
            // 任一未命中都会混入加载成本，停止该轮以免误报稳定读取吞吐量。
            if (! $store->acquire($target, false, 30000)->hit) {
                throw new RuntimeException('Unexpected miss.');
            }
            // 单调时钟差转成毫秒后按主节点端口分组，便于比较各节点尾延迟。
            $samples[$port][] = (hrtime(true) - $before) / 1e6;
            // 每个槽独立累加，从首次命中的零基数统计热点占比。
            $slots[$slot] = ($slots[$slot] ?? 0) + 1;
        }
        $seconds = (hrtime(true) - $start) / 1e9;
        // 1200 次访问中每 12 次占一个百分点；按端口计算的吞吐量共用整轮耗时。
        printf("%s: hottest slot %.2f%%\n", $mode, max($slots) / 12);
        ksort($samples);
        foreach ($samples as $port => $times) {
            sort($times);
            // 吞吐量按整轮墙钟时间计算，分位点在该节点已排序样本中向上取整再换成零基索引。
            printf("%d: %.0f hits/s, p95 %.3f ms\n", $port, count($times) / $seconds, $times[(int) ceil(count($times) * .95) - 1]);
        }
    }
} finally {
    foreach ($keys as $key) {
        $client->unlink($key);
    }
}
