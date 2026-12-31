<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Invalidation;

use Hyperf\ModelCache\Context\RequestScope;
use InvalidArgumentException;
use LogicException;
use Redis;
use RedisCluster;
use RedisClusterException;
use RedisException;
use RuntimeException;

/**
 * 在部署停写窗口按已校验的清单扫描并清除目标表的主键缓存。
 * Deployment-facing cleanup: no SQL, no KEYS/FLUSH, no discovery from mutable business models.
 * @prompt 同一 Redis 可能承载其他项目，先验证全部目标再遍历所有主节点，禁止全库清空。
 */
final class RedisTableCacheInvalidator
{
    /**
     * 限制逐节点扫描时的批量大小。
     * @param int $batchSize 单次 SCAN 提示的键数量
     * @return void
     * @throws InvalidArgumentException 扫描批量大小超出允许范围
     * @prompt SCAN 的 COUNT 是批量提示，不保证每次都返回指定数量或非空列表。
     */
    public function __construct(private readonly int $batchSize = 200)
    {
        // 限制每次扫描的提示量，避免无效参数或过大的批次占用清理连接。
        if (
            // 非正批次无法作为有效的扫描提示。
            $batchSize < 1
            // 限制单批规模，避免清理连接一次处理过多键。
            || $batchSize > 10000
        ) {
            throw new \InvalidArgumentException('Invalid SCAN batch size.');
        }
    }
    /**
     * 在停写条件下验证整个清单，按目标逐节点扫描并删除。
     * @param array $manifest 部署工具生成的目标清单
     * @param array<string,Redis|RedisCluster> $clients 按连接池映射的独占 Redis 客户端
     * @param bool $quiescent 是否已确认受影响的读写任务全部停止
     * @return int 实际删除的键数
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws RedisClusterException 集群路由或节点通信失败
     * @throws InvalidArgumentException 清单、目标键模板或客户端配置不安全
     * @throws LogicException 未确认受影响的请求和写入已停止
     * @throws RuntimeException 无法枚举主节点或确认删除结果
     * @prompt 游标归零也可能是 SCAN 失败。检查最后错误，拒绝带隐式前缀的客户端并保留其他项目键。
     */
    public function invalidate(array $manifest, array $clients, bool $quiescent = false): int
    {
        // 清理期间若仍有写入或在途回填，游标经过后旧键可能重现，因此先要求业务停写。
        if (! $quiescent) {
            throw new \LogicException('Drain affected requests and writers before table cache cleanup.');
        }
        // 只接受已知清单版本和表列表，避免按错误结构推导删除范围。
        if (
            // 缺少版本或版本未知时不能按当前格式解释清单。
            ($manifest['version'] ?? null) !== 1
            // 目标表必须能逐项预检，缺失时不能默认为全库。
            || ! is_array($manifest['tables'] ?? null)
        ) {
            throw new \InvalidArgumentException('Unsupported cache cleanup manifest.');
        }
        $targets = [];
        foreach ($manifest['tables'] as $target) {
            foreach (['pool', 'template', 'prefix', 'table', 'primary_key'] as $name) {
                // 任一定位字段缺失都中止整个预检，不能用空前缀代替明确目标。
                if (
                    // 定位字段必须存在且为字符串，避免隐式转换改变匹配模式。
                    ! is_string($target[$name] ?? null)
                    // 空标识会丢失清理边界，不能用空串代替明确范围。
                    || $target[$name] === ''
                ) {
                    throw new \InvalidArgumentException('Incomplete cache cleanup target: ' . $name);
                }
            }
            $template = $target['template'];
            $literal = str_replace('%s', '', $template);
            // 四个占位对应前缀、表、主键列和值，禁止模板额外引入通配符或格式指令。
            if (
                // 缺少或多出占位符都会使前缀、表、主键或值错位。
                substr_count($template, '%s') !== 4
                // 固定文本不能夹带通配符或其他格式指令，以免扩大删除范围。
                || strpbrk($literal, '%*?[]\\') !== false
            ) {
                throw new \InvalidArgumentException('Unsafe or unsupported cache key template.');
            }
            // A fixed project prefix and explicit entity components prevent expanding the deletion domain.
            foreach (['prefix', 'table', 'primary_key'] as $name) {
                // 限制实体标识可用字符，防止替换后出现新的扫描通配符。
                if (! preg_match('/\A[A-Za-z0-9_.:-]+\z/', $target[$name])) {
                    throw new \InvalidArgumentException('Unsafe cache target identifier.');
                }
            }
            // 严格按清单指定池查找客户端，缺失时不得改用默认实例。
            $client = $clients[$target['pool']] ?? null;
            // 只接受可明确控制游标和节点的原生连接，拒绝路由不透明的代理。
            if (
                // 原生单机连接可直接遍历，其他客户端还需核对集群能力。
                ! $client instanceof \Redis
                // 仅额外接受支持逐主节点扫描的原生集群连接。
                && ! $client instanceof \RedisCluster
            ) {
                throw new \InvalidArgumentException('Cleanup needs a native Redis/RedisCluster client for every pool.');
            }
            // 隐式前缀会改变扫描或删除的实际键名，必须在任何删除前拒绝。
            if ((string) $client->getOption(\Redis::OPT_PREFIX) !== '') { throw new \InvalidArgumentException('Cache cleanup requires a dedicated Redis client without OPT_PREFIX.'); }
            // 单机连接未就绪时不能取得可信游标，预检阶段即停止。
            if (
                // 单机连接提供独立的连接状态检查，集群走下方节点发现。
                $client instanceof \Redis
                // 未建立连接时不能把扫描失败误认为空库。
                && ! $client->isConnected()
            ) { throw new \RedisException('Redis cache cleanup client is not connected.'); }
            $pattern = sprintf($template, $target['prefix'], $target['table'], $target['primary_key'], '*');
            // 集群逐个主节点遍历，单机只执行一次且不传节点路由参数。
            $nodes = $client instanceof \RedisCluster ? $client->_masters() : [null];
            // 空节点列表意味着无法证明已覆盖所有槽，不能报告零键清理成功。
            if (! $nodes) {
                throw new \RuntimeException('Redis Cluster master discovery failed.');
            }
            $targets[] = [$client, $pattern, $nodes];
        }
        RequestScope::invalidate();
        $deleted = 0;
        foreach ($targets as [$client, $pattern, $nodes]) {
            foreach ($nodes as $node) {
                $cursor = null;
                do {
                    $client->clearLastError();
                    // 集群扫描必须绑定当前主节点，单机则按原生签名传入游标和模式。
                    $keys = $client instanceof \RedisCluster
                        ? $client->scan($cursor, $node, $pattern, $this->batchSize)
                        : $client->scan($cursor, $pattern, $this->batchSize);
                    $scanError = (string) $client->getLastError();
                    // 游标归零也可能是权限或命令失败，先检查错误再判断是否结束。
                    if ($scanError !== '') { throw new \RedisException('Redis cache SCAN failed: ' . $scanError); }
                    // 没有返回键时本轮无需删除，是否继续扫描仍由游标决定。
                    foreach ($keys ?: [] as $key) {
                        try {
                            $count = $this->unlink($client, $key);
                        } catch (\RedisException $error) {
                            // 部分服务器没有异步删除命令，只有明确不支持时才允许改用同步删除。
                            // 连接中断和权限不足等故障仍须传播，不能盲目重发删除命令。
                            if (! str_contains(strtolower($error->getMessage()), 'unknown command')) {
                                throw $error;
                            }
                            $count = $client->del($key);
                        }
                        // 零表示键已消失，严格区分命令失败的 false，避免错误累计删除数。
                        if ($count === false) {
                            throw new \RuntimeException('Redis cache deletion failed.');
                        }
                        $deleted += $count;
                    }
                } while ((int) $cursor !== 0);
            }
        }
        return $deleted;
    }
    /**
     * 请求 Redis 异步释放一个已匹配的键。
     * @throws RedisException Redis can reject UNLINK on older servers.
     * @param Redis|RedisCluster $client 目标连接池的原生客户端
     * @param string $key 单条缓存键
     * @return int 删除数量，已不存在时为零
     * @throws RedisClusterException 集群路由或节点通信失败
     * @prompt 零表示目标已不存在，false 可能是后端拒绝命令；调用方需要据此决定是否回退。
     */
    private function unlink(\Redis|\RedisCluster $client, string $key): int
    {
        $result = $client->unlink($key);
        // 客户端可能只返回 false 而不抛异常，统一交由上层判断可否回退。
        if ($result === false) {
            // 优先保留服务器原因以识别不支持的命令，缺少诊断时采用通用错误并停止。
            throw new \RedisException($client->getLastError() ?: 'Redis UNLINK failed.');
        }
        return $result;
    }
}