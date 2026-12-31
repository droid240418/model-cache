<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Context;

use Hyperf\Engine\Coroutine;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * 管理一个请求的主键快照、加载版本、子任务及独立的查询缓存状态。
 * Request-owned snapshots, never model instances or a worker-wide identity map.
 * @prompt 请求结束或任务取消后不能发布在途结果；主键失效不能清掉显式查询缓存。
 */
final class RequestCacheState
{
    private array $entries = [];
    private ?QueryCacheState $queries = null;
    private array $flights = [];
    private int $revision = 0;
    private bool $closed = false;
    private array $cancelledOwners = [];
    private array $stats = ['hits' => 0, 'loads' => 0, 'waits' => 0, 'invalidations' => 0, 'overflow_bypasses' => 0];
    public array $children = [];

    /**
     * 校验单请求条目容量和等待时限。
     * @param int $limit 可保留的最大条目数
     * @param float $timeout 等待超时秒数
     * @return void
     * @throws InvalidArgumentException 请求容量或等待时限不为正数
     * @prompt 条目上限约束内存，等待期限约束阻塞时间，二者都必须为正。
     */
    public function __construct(private readonly int $limit = 1000, private readonly float $timeout = 5.0)
    {
        // 非正容量会让全部请求绕过，非正超时无法提供有界等待，创建范围时直接拒绝。
        if (
            // 至少要有一个可分配的缓存槽位。
            $limit < 1
            // 等待必须有正时限，避免无界阻塞或立即失败。
            || $timeout <= 0
        ) {
            throw new \InvalidArgumentException('Cache limit and timeout must be positive.');
        }
    }
    /**
     * 读取当前请求的主键失效版本。
     * @return int 用于拒绝旧加载回填的版本号
     * @prompt 回源期间可能发生写入，发布前与加载开始时的版本对照。
     */
    public function revision(): int
    {
        return $this->revision;
    }

    /**
     * 按需创建当前请求的查询索引，复用请求限制但与主键条目分别计数。
     * @return QueryCacheState 本请求内共享的查询缓存状态
     * @throws LogicException 请求已经关闭
     * @throws RuntimeException 当前协程已取消
     * @prompt 查询快照与主键共享请求生命周期，但分别计费；保留按需创建以免普通读取分配查询状态。
     */
    public function queries(): QueryCacheState
    {
        $this->assertActive();
        // 首次显式查询才分配查询状态，后续读取共享同一请求的预算和等待策略。
        return $this->queries ??= new QueryCacheState($this, $this->limit, $this->timeout);
    }
    /**
     * 检查请求范围是否已经结束。
     * @return bool 已关闭时为真
     * @prompt 结束后的状态仍可能被子任务持有，不能因引用存在就允许继续读取。
     */
    private function isClosed(): bool
    {
        return $this->closed;
    }
    /**
     * 拒绝已关闭请求和被取消任务继续访问缓存。
     * @return void
     * @throws LogicException 请求范围已经关闭
     * @throws RuntimeException 当前协程已取消
     * @prompt 存储往返会让出协程，恢复后要同时检查请求是否结束和当前任务是否被取消。
     */
    public function assertActive(): void
    {
        // 关闭后不能再读取或发布副本，防止子任务越过请求生命周期。
        if ($this->isClosed()) {
            throw new \LogicException('Request cache scope is closed.');
        }
        // 按协程身份拒绝已取消的加载者，其他仍在运行的任务不受影响。
        if (isset($this->cancelledOwners[Coroutine::id()])) {
            throw new \RuntimeException('Request cache task was cancelled.');
        }
    }

    /**
     * 标记协程取消，撤销它尚未完成的查询加载，并按原主键策略推进失效版本。
     * @param int $id 失去发布权的协程 ID
     * @return void
     * @prompt 取消一个请求子任务时撤销它的加载权，不能误删其他任务已发布的查询结果。
     */
    public function cancelOwner(int $id): void
    {
        $this->cancelledOwners[$id] = true;
        $this->queries?->cancel($id);
        $this->invalidate();
    }
    /**
     * 推进当前请求的主键失效版本并释放旧条目。
     * @return void
     * @prompt 主键写入不掌握查询依赖，不能据此清除显式查询快照或标签。
     */
    public function invalidate(): void
    {
        ++$this->revision;
        ++$this->stats['invalidations'];
        $this->entries = [];
    }
    /**
     * 读取请求主键路径的计数和当前占用量。
     * @return array<string,int> 仅含数量的统计快照
     * @prompt 指标可被日志与监控消费，只返回数量，不能携带实体内容或实际键。
     */
    public function stats(): array
    {
        return $this->stats + ['entries' => count($this->entries), 'inflight' => count($this->flights)];
    }

    /**
     * 结束当前请求，释放两类缓存并唤醒尚在等待的协程。
     * @return void
     * @prompt 必须先标记关闭，避免被唤醒的协程在清理过程中重新创建查询状态或回填条目。
     */
    public function close(): void
    {
        // 必须先标记关闭，避免被唤醒的协程在清理过程中重新创建查询状态或回填条目。
        $this->closed = true;
        $this->queries?->cancel(null);
        $this->queries = null;
        $this->invalidate();
        foreach ($this->flights as $flight) {
            $flight->finish();
        }
        $this->flights = [];
    }
    /**
     * 合并同一主键的加载并复用已确认的缺失结果。
     * @param string $key 单条缓存键
     * @param callable():?array $loader 未命中时执行的回源操作
     * @return array|null 主键快照，null 表示确认缺失
     * @throws LogicException 请求范围已关闭、递归加载或回源结果缺键
     * @throws RuntimeException 任务取消或等待加载超时
     * @throws Throwable 回源回调抛出的异常原样传播
     * @prompt 单条读取和批量读取可能交错，使用同一加载索引才能合并缺失记录的查询。
     */
    public function remember(string $key, callable $loader): ?array
    {
        // 单条加载包装成键值映射，和批量读取共用同一占位及缺行协议，返回时再取出对应项。
        return $this->rememberMany([$key], static fn (array $keys): array => [$key => $loader()])[$key];
    }
    /**
     * 批量领取未命中项，合并等待者并按失效版本发布。
     * Loader returns a snapshot or null for EVERY requested key.
     * @param array $keys 本次操作的缓存键集合
     * @param callable(array):array $loader 按请求键返回快照或 null 的批量回调
     * @return array<array-key,array|null> 各请求键对应的快照或 null
     * @throws LogicException 请求范围已关闭、递归加载或回源结果缺键
     * @throws RuntimeException 任务取消或等待加载超时
     * @throws Throwable 回源回调抛出的异常原样传播
     * @prompt 两个批次可能只重叠部分键；先完成自己持有的加载，再等待其他任务，避免循环等待。
     */
    public function rememberMany(array $keys, callable $loader): array
    {
        // 重复的键只能占用一个加载槽，去重后恢复连续列表，保证容量估算与实际任务数一致。
        $keys = array_values(array_unique($keys));
        while (true) {
            $this->assertActive();
            // 重新进入循环可能已跨过请求结束，禁止在关闭的范围中分配新任务。
            if ($this->isClosed()) {
                throw new \LogicException('Request cache scope is closed.');
            }
            // 已缓存和正在加载的键都已占用预算，只计算两者都没有的新键。
            $new = count(array_filter($keys, fn ($key) => ! array_key_exists($key, $this->entries)
                // 等待已有加载者可以复用占位，不应再次占用容量。
                && ! isset($this->flights[$key])));
            // 现有条目、占位和新增键合计超限时整批直接回源，避免部分占位突破请求上限。
            if (count($this->entries) + count($this->flights) + $new > $this->limit) {
                ++$this->stats['overflow_bypasses'];
                return $loader($keys); // Bounded memory; documented overflow bypass.
            }
            $revision = $this->revision;
            $owned = [];
            foreach ($keys as $key) {
                // 负缓存也属于已回答的键，不再为同一记录申请加载任务。
                if (array_key_exists($key, $this->entries)) {
                    ++$this->stats['hits'];
                    continue;
                }
                // 其他任务已占位时先处理本批独占的键，随后统一等待，避免交叉批次互锁。
                if (isset($this->flights[$key])) {
                    // 同一协程等待自己的加载结果无法推进，立即报告递归读取。
                    if ($this->flights[$key]->owner === Coroutine::id()) {
                        throw new \LogicException('Recursive entity load for the same key.');
                    }
                    continue;
                }
                // 本批与全局索引指向同一个任务，其他协程可按键等待本次加载结束。
                $owned[$key] = $this->flights[$key] = new Flight(Coroutine::id(), $revision);
            }
            // Load owned keys before waiting for other batches, preventing overlapping-batch deadlocks.
            try {
                // 只有抢到新键才需要执行加载器，全命中或全部等待时不发送空查询。
                if ($owned) {
                    ++$this->stats['loads'];
                    // 仅加载本批持有的键，避免重复查询其他协程正在处理的记录。
                    $loaded = $loader(array_keys($owned));
                    $this->assertActive();
                    foreach ($owned as $key => $flight) {
                        // 显式 null 才表示缺行，漏掉某个键属于加载器契约错误，整批拒绝发布。
                        if (! array_key_exists($key, $loaded)) {
                            throw new \LogicException('Incomplete entity loader result.');
                        }
                    }
                    foreach ($owned as $key => $flight) {
                        // 加载期间可能发生写入或请求结束，只允许原版本仍有效的结果进入请求缓存。
                        if (
                            // 请求结束后不能再向已释放的状态写入。
                            ! $this->isClosed()
                            // 回源期间发生过写入时版本改变，旧行不得重新进入缓存。
                            && $revision === $this->revision()
                        ) {
                            // 用独立标记保存已确认的缺行，让后续读取区分负缓存与尚未加载。
                            $this->entries[$key] = $loaded[$key] ?? Missing::Record;
                        }
                    }
                }
            } finally {
                foreach ($owned as $key => $flight) {
                    unset($this->flights[$key]);
                    $flight->finish();
                }
            }
            foreach ($keys as $key) {
                // 自己的占位已释放，只等待仍由其他批次持有的键。
                if (isset($this->flights[$key])) {
                    ++$this->stats['waits'];
                    $this->flights[$key]->wait($this->timeout);
                }
            }
            // 等待期间请求可能结束，即使加载成功也不能向已关闭范围返回副本。
            if ($this->isClosed()) {
                throw new \LogicException('Request cache scope ended during load.');
            }
            // 写入已使本批结果过时，从头重新判定各键，避免拼接不同版本的行。
            if ($revision !== $this->revision()) {
                continue;
            }
            $result = [];
            foreach ($keys as $key) {
                // 其他加载者可能失败且未发布，重新竞争缺失键，不能把它误判成数据库缺行。
                if (! array_key_exists($key, $this->entries)) {
                    continue 2;
                }
                // 只在交付结果时将内部缺行标记转换为 null，保持缓存内外语义分离。
                $result[$key] = $this->entries[$key] === Missing::Record ? null : $this->entries[$key];
            }
            return $result;
        }
    }
}
