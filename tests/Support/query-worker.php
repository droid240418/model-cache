<?php

declare(strict_types=1);

use Hyperf\ModelCache\Exception\QueryCacheKeyConflictException;
use Hyperf\ModelCache\Query\Store\RedisQueryCacheStore;
use HyperfTest\ModelCache\Support\Fixture;
use HyperfTest\ModelCache\Support\TestEntity;

// 数据由父进程准备。子进程只建立自己的连接，避免重复初始化集成测试表。
putenv('MODEL_CACHE_INTEGRATION=0');
require dirname(__DIR__) . '/bootstrap.php';

[$script, $namespace, $server] = $_SERVER['argv'];
// 早期屏障用例不传模式，默认在回源完成后暂停，供父进程制造发布竞争。
$mode = $_SERVER['argv'][3] ?? 'publish';
// crash 会被强制终止，使用短租期让父进程能在等待期限内重新取得许可。
$container = Fixture::container(['query' => ['enabled' => true, 'namespace' => $namespace, 'store' => 'query.redis',
    'load_lease_ms' => $mode === 'crash' ? 500 : 30000]]);
// 子进程要与父进程访问相同后端，否则两个独立实例无法验证名称互斥。
$client = $server === 'cluster' ? new RedisCluster(null, explode(',', getenv('MC_TEST_CLUSTER_SEEDS')), 2, 2) : Fixture::redis();
// 独立进程只删除共享结果，父进程的请求账本必须保持独立。
if ($mode === 'callback-delete') {
    // 仅此模式启用闭包入口，其他历史用例仍只访问 ORM 缓存。
    $container->get(\Hyperf\Contract\ConfigInterface::class)->set('model_cache.callback_query.enabled', true);
    // 使用同一作用域的正式适配器，避免直接删除 Redis 字段绕过协议。
    $container->set('query.redis', new RedisQueryCacheStore(static fn (Closure $call) => $call($client)));
    // 带标签的精确删除可以区分实际匹配与幂等缺失。
    exit((new TestEntity())->forgetQueryCache('old', ['original']) ? 0 : 1);
}
$paused = false;
// 在独立进程借用客户端时插入屏障，控制登记或发布时序。
$container->set('query.redis', new RedisQueryCacheStore(static function (Closure $call) use ($client, &$paused, $mode) {
    // 竞争者应直接尝试取得名称，让父进程观察拒绝发生在 SQL 前还是发布时。
    if ($mode === 'contend') {
        return $call($client);
    }
    // register 在首次借连接前暂停；其他加载者在 SQL 已完成、尚未调用发布脚本时暂停一次。
    if (
        // 每个子进程只暂停一次，恢复后不得再次等待。
        ! $paused
        // 补登记可能直接命中，不能依赖 SQL 计数触发屏障。
        && ($mode === 'register'
            // 其他场景在第一次查库后暂停，确保已进入加载阶段。
            || Fixture::$selects === 1)
    ) {
        $paused = true;
        // 明确告知父进程当前停在登记前还是发布前，防止在错误的阶段执行删除。
        fwrite(STDOUT, $mode === 'register' ? "before_register\n" : "before_publish\n");
        stream_set_timeout(STDIN, 5);
        // 父进程退出或超时后不再发布，避免残留进程改写后续用例的共享状态。
        if (fgets(STDIN) !== "resume\n") {
            exit(2);
        }
    }
    return $call($client);
}));
try {
    $query = TestEntity::query();
    // 普通构造器无法参与预留和条件发布，继续执行会把环境错误误报成竞争结果。
    if (! $query instanceof \Hyperf\ModelCache\Query\QueryCacheBuilder) {
        throw new LogicException('Missing query builder');
    }
    $result = match ($mode) {
        // 使用不同主键争用现有名称，检查冲突不会被当作匿名冷读。
        'contend' => $query->withCache('owner')->find(78126),
        // 由子进程先占用名称并带上 red，父进程随后尝试用另一指纹绑定。
        'reverse' => $query->withCache('owner', tags: ['red'])->find(78126),
        // 对已有指纹补 blue，验证并发删除时旧快照不能被登记动作复活。
        'register' => $query->withCache('owner', tags: ['blue'])->find(78125),
        // 刷新强制产生新许可，使父进程可在回源与发布之间撤销它或终止进程。
        default => $query->clearCache('owner', tags: ['red'])->find(78125),
    };
    $value = $result->getAttribute('name');
} catch (QueryCacheKeyConflictException) {
    // 预期的名称冲突作为进程间结果返回，其他故障仍应使测试失败。
    $value = 'conflict';
}
// 父进程同时核对结果和本进程 SQL 次数，区分发布前冲突与预留阶段拒绝。
fwrite(STDOUT, $value . ':' . Fixture::$selects . "\n");
