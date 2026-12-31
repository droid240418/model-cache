<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Integration;

use Hyperf\ModelCache\Invalidation\RedisTableCacheInvalidator;
use PHPUnit\Framework\TestCase;
use RedisClusterException;

/**
 * 验证部署清理能跨 Redis Cluster 主节点精确删除。
 * @prompt 同槽测试无法覆盖全部节点，保留其他项目的对照键。
 */
final class ClusterTest extends TestCase
{
    /**
     * 验证遍历所有主节点并保留其他项目的键。
     * @return void
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 让测试键分布在多个槽并保留其他项目对照键，单节点扫描可能误报成功。
     */
    public function testCleanupScansEveryMasterAndPreservesAnotherProject(): void
    {
        // 没有显式种子时无法验证真实集群路由，跳过以免误连默认服务。
        if (! $seeds = getenv('MC_TEST_CLUSTER_SEEDS')) {
            $this->markTestSkipped('Explicit isolated Redis Cluster seeds required.');
        }
        // 用全部种子发现真实拓扑，限制故障节点的等待时间。
        $redis = new \RedisCluster(null, explode(',', $seeds), 2.0, 2.0);
        // 确认测试确实覆盖三个主节点，避免单节点配置误通过。
        self::assertCount(3, $redis->_masters());
        $keys = [];
        for ($i = 0; $i < 30; ++$i) {
            $keys[] = $key = 'mc:mc_cluster_test:m:entities:id:' . $i;
            // 交替写入实体与缺行样本，确保批量清理覆盖两种值。
            $redis->set($key, $i % 2 ? 'row' : 'missing');
        }
        $other = 'mc:another_project:m:entities:id:1';
        $redis->set($other, 'keep');
        $manifest = ['version' => 1, 'tables' => [['pool' => 'cluster', 'template' => 'mc:%s:m:%s:%s:%s', 'prefix' => 'mc_cluster_test', 'table' => 'entities', 'primary_key' => 'id']]];
        try {
            $invalidator = new RedisTableCacheInvalidator(2);
            // 核对跨槽累计删除数，实体与缺行标记都应计入。
            self::assertSame(30, $invalidator->invalidate($manifest, ['cluster' => $redis], true));
            foreach ($keys as $key) {
                // 逐键复查各槽，避免计数正确却删错目标。
                self::assertFalse($redis->get($key));
            }
            // 同槽的其他业务键必须保留。
            self::assertSame('keep', $redis->get($other));
            // 重复执行不应再次报告已清理的键。
            self::assertSame(0, $invalidator->invalidate($manifest, ['cluster' => $redis], true));
        } finally {
            foreach ($keys as $key) {
                $redis->del($key);
            } $redis->del($other);
        }
    }
}
