<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Context;

use Closure;
use Hyperf\Database\Model\ModelNotFoundException;
use Hyperf\Engine\Coroutine;
use Hyperf\ModelCache\Exception\QueryCacheInvalidArgumentException as InvalidArgumentException;
use Hyperf\ModelCache\Exception\QueryCacheKeyConflictException;
use Hyperf\ModelCache\Exception\QueryCacheStorageException;
use Hyperf\ModelCache\Exception\QueryCacheSerializationException;
use Hyperf\ModelCache\Query\CallbackCodec;
use Hyperf\ModelCache\Query\CallbackQuery;
use Hyperf\ModelCache\Query\QueryCacheManager;
use Hyperf\ModelCache\Query\QueryPlan;
use Hyperf\ModelCache\Query\QuerySnapshot;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * 单个请求内按指纹合并加载。请求结束时统一撤销，不参与主键缓存的写入失效。
 * @internal
 * @phpstan-import-type QueryOptions from QueryCacheManager
 * @prompt 共享刷新可能被拒绝；只有换发许可后才能接管仍在回源的加载者。
 */
final class QueryCacheState
{
    /** @var array<string, QueryEntry> */
    private array $entries = [];

    /** @var array<string,Flight> 同一指纹的刷新只串行等待预留决议，不等待旧加载者完成 SQL。 */
    private array $takeovers = [];

    private int $bytes = 0;

    /** @var array<int,int> 本请求中等待者到加载者的有向边 */
    private array $waitingFor = [];

    /**
     * 复用请求生命周期及等待策略，查询快照单独计费。
     * @param RequestCacheState $request 负责检查请求关闭和协程取消的宿主
     * @param int $limit 允许同时保留的查询条目数，含加载中的占位
     * @param float $timeout 同请求等待加载完成的总秒数
     * @return void
     * @prompt 共享主键请求的关闭和取消信号，但查询条目单独限额，主键失效不推进查询代次。
     */
    public function __construct(
        private readonly RequestCacheState $request,
        private readonly int $limit,
        private readonly float $timeout,
    ) {
    }

    /**
     * 合并同指纹读取。仅请求缓存时在本地维护关联，有共享层时由后端确认新增关联。
     * @param QueryPlan|CallbackQuery $plan 查询身份和本次预算
     * @param QueryOptions $options 名称及标签已转换为摘要的策略
     * @param Closure $run ORM 接收行快照；闭包回源接收有效分组并返回结果和发布资格
     * @param (Closure(QueryEntry,Closure():bool,?Closure):mixed)|null $shared 共享加载、发布权检查及可选的接管确认
     * @return mixed 本次独立水合得到的原生结果
     * @throws LogicException 请求关闭或同协程递归加载同一指纹
     * @throws RuntimeException 请求任务已取消或等待超时
     * @throws InvalidArgumentException 名称或标签数量超限
     * @throws QueryCacheKeyConflictException 有效名称已绑定其他查询
     * @throws QueryCacheStorageException 登记超出字节预算或严格存储操作失败
     * @throws ModelNotFoundException 必需查询未找到模型
     * @throws Throwable 原生读取、模型事件或共享加载回调自行抛出的异常
     * @prompt 刷新接管可多次唤醒同一等待者。每次醒来重查索引，但不能重置等待期限。
     */
    public function execute(QueryPlan|CallbackQuery $plan, array $options, Closure $run, ?Closure $shared = null): mixed
    {
        $id = $plan->fingerprint;
        $key = $options['key'];
        $refresh = $options['refresh'];
        $config = $plan->config;
        // 刷新接管可多次唤醒同一等待者。每次醒来重查索引，但不能重置等待期限。
        $deadline = hrtime(true) + $this->timeout * 1e9;
        $restored = null;
        while (true) {
            $this->request->assertActive();
            $this->expire();
            // 等待期间条目可能过期或被替换，每次唤醒都重新查索引，缺项按冷读处理。
            $current = $this->entries[$id] ?? null;
            // 共享名称可能已被其他请求删除或改绑，本地旧副本不能裁决远端冲突。
            if (
                // 启用共享层时由后端判定归属，避免本地旧副本误报冲突。
                ! $shared
                // 匿名读取没有名称需要检查，跳过全表扫描。
                && $key !== null
            ) {
                foreach ($this->entries as $entry) {
                    // 只在同一隔离范围内检查名称归属，校验摘要不同则拒绝复用并保留原绑定。
                    if (
                        // 不同隔离范围允许复用名称。
                        $entry->scope === $plan->scope
                        // 只有已登记该名称的条目才有排他权。
                        && in_array($key, $entry->names, true)
                        // 相同查询可重复登记，只有身份不同才构成冲突。
                        && $entry->verification !== $plan->verification
                    ) {
                        throw new QueryCacheKeyConflictException('Query cache name already assigned to another query.');
                    }
                }
            }
            // 定位指纹相同而校验摘要不同，直接回源，保留原条目及其发布权。
            if (
                // 只有找到当前条目才需要做二次身份校验。
                $current
                // 定位指纹相同而验证摘要不同意味着不能安全复放。
                && $current->verification !== $plan->verification
            ) {
                QueryCacheManager::record('bypass_identity');
                // 闭包身份不符时禁止覆盖原条目。
                if ($plan instanceof CallbackQuery) {
                    throw new QueryCacheStorageException('acquire', 'identity');
                }
                // 用独立快照承接本次原生读取，避免冲突结果污染现有占位。
                return $run(new QuerySnapshot());
            }
            // 冲突检查可能让出协程。后续调用等待该次决议，原加载者仍可按自己的许可完成发布。
            $waiting = $this->takeovers[$id] ?? null;
            // 没有接管决议在途时，才可依据当前条目的发布状态决定是否等待。
            if (! $waiting) {
                // 在计算标签增量前完成整树验证。恢复过程可能解析连接或分页路径。
                if (
                    // ORM 快照仍走原有行复放路径。
                    $plan instanceof CallbackQuery
                    // 刷新无需读回旧载荷。
                    && ! $refresh
                    // 在途占位没有编码结果。
                    && is_string($current?->snapshot)
                    // 共享补登记须校验后端当前载荷，不能先恢复本地旧代次。
                    && (! $shared
                        // 已登记的标签允许请求内直接命中。
                        || ! array_diff($options['tags'], $current->tags))
                ) {
                    try {
                        $restored = $plan->codec->restore($current->snapshot);
                    } catch (QueryCacheSerializationException $error) {
                        // 严格读和降级读都应暴露损坏副本的数量。
                        QueryCacheManager::record('callback_invalid_payload');
                        // 只移除仍属于当前代次的损坏副本。
                        if (($this->entries[$id] ?? null) === $current) {
                            unset($this->entries[$id]);
                            $this->bytes -= $current->bytes;
                        }
                        // 带标签时不能把未经验证的候选登记成有效命中。
                        if ($options['tags']) {
                            throw $error;
                        }
                        // 无标签时只回源一次，禁止发布。
                        return $run([])[0];
                    }
                    $this->request->assertActive();
                    // 解析过程中被接管或到期时重查，不能把旧结果交给新代次。
                    if (
                        // 删除或接管已经换掉原条目。
                        ($this->entries[$id] ?? null) !== $current
                        // 恢复期间耗尽剩余寿命。
                        || $current->expires <= hrtime(true)
                    ) {
                        continue;
                    }
                }
                // 无条目可直接加载，已有快照可复放；两者都无需等待加载者。
                if (
                    // 没有条目时可直接争取加载权。
                    ! $current
                    // 已有快照表示加载完成，不需要继续等待。
                    || $current->snapshot
                ) {
                    break;
                }
                // 刷新可尝试接管其他协程的加载，当前协程重入仍须交给下方递归检查。
                if (
                    // 只有显式刷新可以尝试接管尚未完成的读取。
                    $refresh
                    // 不得接管当前协程自己的加载，留给递归检查报告错误。
                    && $current->flight->owner !== Coroutine::id()
                ) {
                    break;
                }
                $waiting = $current->flight;
            }
            // 等待自己永远无法取得结果，立即拒绝同一协程的递归加载。
            if ($waiting->owner === Coroutine::id()) {
                throw new LogicException('Recursive query cache load.');
            }
            QueryCacheManager::record('request_wait');
            $remaining = ($deadline - hrtime(true)) / 1e9;
            // 闭包可嵌套其他键，等待前检查请求内的跨协程环。
            if ($plan instanceof CallbackQuery) {
                $owner = Coroutine::id();
                $next = $waiting->owner;
                while (isset($this->waitingFor[$next])) {
                    $next = $this->waitingFor[$next];
                    // 继续等待将闭合环路，失败方退出并释放自己的槽位。
                    if ($next === $owner) {
                        throw new LogicException('Circular callback query wait.');
                    }
                }
                // 多次唤醒不得重置截止时间。
                if ($remaining <= 0) {
                    QueryCacheManager::record('callback_wait_timeout');
                    throw new QueryCacheStorageException('acquire', 'request_wait');
                }
                $this->waitingFor[$owner] = $waiting->owner;
                try {
                    $waiting->wait($remaining);
                } catch (RuntimeException) {
                    // 取消优先于普通等待超时。
                    $this->request->assertActive();
                    QueryCacheManager::record('callback_wait_timeout');
                    throw new QueryCacheStorageException('acquire', 'request_wait');
                } finally {
                    unset($this->waitingFor[$owner]);
                }
                continue;
            }
            // 多次唤醒共用同一截止时间，预算耗尽后不能再进入等待。
            if ($remaining <= 0) {
                throw new \RuntimeException('Timed out waiting for a query cache load.');
            }
            $waiting->wait($remaining);
        }

        // 共享模式的关联由后端裁决，不能用请求内的名称列表自行追加绑定。
        if ($shared) {
            // 只有已确认的关联子集可零往返复放。补登记时必须重新获取后端当前代次。
            if (
                // 没有本地副本时必须访问共享层。
                $current
                // 强制刷新必须回源，不能直接复放请求内结果。
                && ! $refresh
                // 匿名请求无需确认名称绑定。
                && ($key === null
                    // 显式名称必须已由后端确认，新增名称需要重新登记。
                    || in_array($key, $current->names, true))
                // 请求的所有标签都已登记时才允许跳过远端补登记。
                && ! array_diff($options['tags'], $current->tags)
            ) {
                // 闭包热读已在等待循环中完成整树复放。
                if ($plan instanceof CallbackQuery) {
                    $plan->outcome = 'hit_context';
                    return $restored;
                }
                QueryCacheManager::record('request_hit');
                return $run(clone $current->snapshot);
            }
            return $this->shared($plan, $current, $shared);
        }

        // 新指纹从空列表开始，已有指纹保留此前登记的其他名称。
        $names = $current->names ?? [];
        // 匿名读取无需登记，重复名称也不能再次占用别名配额。
        if (
            // 匿名读取不创建名称。
            $key !== null
            // 已存在的名称不能重复占用单条配额。
            && ! in_array($key, $names, true)
        ) {
            $names[] = $key;
        }
        // 普通读取追加分组；只有显式刷新且提供非空标签时才替换旧分组。
        $inherit = ! $refresh
            // 刷新未给出新标签时继续沿用旧分组，避免丢失失效入口。
            || ! $options['tags'];
        // 继承时从现有标签起步，否则从空集开始；合并去重后重排索引，重复标签不占额外配额。
        $tags = array_values(array_unique(array_merge($inherit ? ($current->tags ?? []) : [], $options['tags'])));
        // 对合并后的完整关联计数，防止分多次命中绕过单条限制。
        if (
            // 检查合并后的别名总数，防止逐次追加绕过限制。
            count($names) > $config['max_aliases']
            // 标签有独立上限，名称未超额也不能放宽分组限制。
            || count($tags) > $config['max_tags']
        ) {
            // 两项同时超限时优先报告名称配额，便于调用方定位需要缩减的列表。
            throw new InvalidArgumentException(count($names) > $config['max_aliases'] ? 'Exceeded max_aliases.' : 'Exceeded max_tags.');
        }
        // 关联也占用请求内存，按序列化后的实际字节计费，不能只计算行数据。
        $metadata = strlen(serialize([$names, $tags]));
        // 普通命中可原地补关联；强制刷新必须继续回源，不能返回旧行。
        if (
            // 已有实体才能按增量计算关联占用。
            $current
            // 刷新需要重新加载，不得返回只更新了关联的旧结果。
            && ! $refresh
        ) {
            // 命中只收取关联增长的差额。两项预算都通过后再修改条目，不延长过期时间。
            $delta = $metadata - strlen(serialize([$current->names, $current->tags]));
            // 任一预算不足都在写入前拒绝，避免只改了关联却没有同步字节计数。
            if (
                // 单条快照加上新增关联不能超过单条上限。
                $current->bytes + $delta > $config['max_result_bytes']
                // 同一增量也要计入整个请求已用的预算。
                || $this->bytes + $delta > $config['max_context_bytes']
            ) {
                // 闭包请求的补登记失败单独统计。
                if ($plan instanceof CallbackQuery) {
                    QueryCacheManager::record('callback_capacity');
                }
                throw new QueryCacheStorageException('acquire', 'metadata_capacity');
            }
            $current->names = $names;
            $current->tags = $tags;
            $current->bytes += $delta;
            $this->bytes += $delta;
            // 快照存在即命中，不以恢复后的业务值判断。
            if ($plan instanceof CallbackQuery) {
                $plan->outcome = 'hit_context';
                return $restored;
            }
            QueryCacheManager::record('request_hit');
            return $run(clone $current->snapshot);
        }
        // 仅新增指纹消耗新槽位，已有指纹在索引满时仍允许刷新。
        if (
            // 替换现有指纹不需要新的索引槽位。
            ! $current
            // 新条目无可用槽位时只返回结果，不再扩大请求索引。
            && count($this->entries) >= $this->limit
        ) {
            QueryCacheManager::record('bypass_capacity');
            // 无槽位时仍按只读约束执行一次，但不能发布。
            if ($plan instanceof CallbackQuery) {
                QueryCacheManager::record('callback_capacity');
                return $run($tags)[0];
            }
            // 使用临时快照返回原生查询结果，避免容量不足影响读取或挤掉已有条目。
            return $run(new QuerySnapshot());
        }

        // 先替换索引再唤醒等待者。旧加载者即便稍后成功，也不能发布或移除后继条目。
        $entry = new QueryEntry($plan->scope, $plan->verification, new Flight(Coroutine::id(), 0), $names, $tags);
        // 替换时先扣除旧快照占用，新建条目没有可释放的字节。
        $this->bytes -= $current->bytes ?? 0;
        $this->entries[$id] = $entry;
        // 在唤醒旧等待者前扣除已知标签预算，嵌套调用只能使用剩余空间。
        if ($plan instanceof CallbackQuery) {
            // 刷新即使容量不足也必须撤销旧值。
            if (
                // 元数据本身已超过单项限制。
                $metadata > $config['max_result_bytes']
                // 请求没有足够的剩余容量。
                || $this->bytes + $metadata > $config['max_context_bytes']
            ) {
                unset($this->entries[$id]);
                $current?->flight->finish();
                QueryCacheManager::record('callback_capacity');
                // 只返回业务值，不向外暴露内部发布标志。
                return $run($tags)[0];
            }
            $entry->bytes = $metadata;
            $this->bytes += $metadata;
        }
        $current?->flight->finish();
        // 刷新是主动回源，已单独记账，不能再计作普通未命中。
        if (! $refresh) {
            QueryCacheManager::record('miss');
        }
        try {
            // 闭包快照保存最终返回值，不能走 ORM 空行或模型缺失异常的处理流程。
            if ($plan instanceof CallbackQuery) {
                [$result, $publish] = $run($tags);
                $this->request->assertActive();
                // 旧加载仅可交还结果，禁止修改后继条目。
                if (
                    // 写入尝试或路由漂移撤销资格。
                    ! $publish
                    // 删除或刷新已替换占位。
                    || ($this->entries[$id] ?? null) !== $entry
                ) {
                    return $result;
                }
                // 仅顶层空值受 force 影响，布尔假和数字零照常发布。
                if (
                    // 强制缓存仍须通过后续安全检查。
                    ! $options['force']
                    // 空集合和空分页与空数组遵循相同规则。
                    && CallbackCodec::emptyResult($result)
                ) {
                    QueryCacheManager::record('callback_empty_skipped');
                    return $result;
                }
                // 标签已预付费用，按两项预算的较小余额检查整树。
                $limit = min($config['max_result_bytes'] - $metadata, $config['max_context_bytes'] - $this->bytes);
                $value = $plan->codec->encode($result, $limit);
                $this->request->assertActive();
                // 整树可复用才提交；其他情况由 finally 释放预留。
                if (
                    // 非空字节串也可以表示合法 null。
                    $value !== null
                    // 模型类型解析可能让出协程，重新确认加载权。
                    && ($this->entries[$id] ?? null) === $entry
                    // 其他条目可能已占用原先的余额。
                    && $this->bytes + strlen($value) <= $config['max_context_bytes']
                ) {
                    $entry->snapshot = $value;
                    $entry->bytes += strlen($value);
                    $this->bytes += strlen($value);
                    // 寿命从发布开始计算，未指定时继承查询策略。
                    $entry->expires = hrtime(true) + ($options['ttl'] ?? $config['ttl']) * 1000000000;
                    $plan->outcome = 'loaded';
                }
                return $result;
            }
            $snapshot = new QuerySnapshot();
            $missing = null;
            try {
                $result = $run($snapshot);
            } catch (ModelNotFoundException $error) {
                // 只有已捕获空行的单条必需查询能延后抛错；事件异常不能伪装成负缓存。
                if (
                    // 不支持缺行复放的方法必须保留原始异常。
                    ! $plan->negativeException
                    // 即使是必需读取，也只有捕获到空列表才能排除事件异常。
                    || $snapshot->rows !== []
                ) {
                    throw $error;
                }
                $missing = $error;
            }
            $this->request->assertActive();
            // 回源和模型事件都可能让出协程。按对象身份复核删除、取消或接管是否已撤权。
            if (
                // 加载期间可能被删除或接管，先确认占位仍属于本次调用。
                ($this->entries[$id] ?? null) === $entry
                // 捕获到无法安全复放的属性时必须放弃发布。
                && $snapshot->cacheable
                // 未捕获行集不能推断为已经查证的空结果。
                && $snapshot->rows !== null
                // 非空行按默认策略允许发布。
                && ($snapshot->rows !== []
                    // 空列表只有调用方要求缓存空结果时才可保留。
                    || $options['force'])
            ) {
                // 把范围、校验摘要、行和分页总数连同关联一起计费，空页也会占用空间。
                $bytes = $metadata + strlen(serialize([$entry->scope, $entry->verification, $snapshot->rows, $snapshot->total]));
                // 单条和请求总预算必须同时满足，才允许把本次结果留给后续读取。
                if (
                    // 先检查独立快照能否容纳完整载荷。
                    $bytes <= $config['max_result_bytes']
                    // 再确认加入本条后不会挤占请求总预算。
                    && $this->bytes + $bytes <= $config['max_context_bytes']
                ) {
                    $entry->snapshot = $snapshot;
                    // 自定义寿命优先，缺省使用配置秒数，统一换算为单调时钟的纳秒截止值。
                    $entry->expires = hrtime(true) + ($options['ttl'] ?? $config['ttl']) * 1000000000;
                    $entry->bytes = $bytes;
                    $this->bytes += $bytes;
                } else {
                    // 超额时保留本次查询结果但不保存副本，由退出清理释放占位。
                    QueryCacheManager::record('CapacityExceeded');
                }
            } elseif (
                // 只统计已证实为空的行集，排除未捕获状态。
                $snapshot->rows === []
                // 调用方已允许缓存空结果时，跳过原因不能归为默认空值策略。
                && ! $options['force']
            ) {
                // 已确认空行且未要求负缓存时单独计数，区别于未捕获数据或超限。
                QueryCacheManager::record('empty_skipped');
            }
            // 允许缓存缺行也不能改变必需读取的异常契约，完成发布后再抛回原异常。
            if ($missing) {
                throw $missing;
            }
            return $result;
        } finally {
            // 未发布时仅清理自己仍持有的占位，防止误删并发刷新刚装入的新条目。
            if (
                // 成功发布的副本应保留给后续读者。
                ! $entry->snapshot
                // 失败时也只能撤回自己的占位，不能删除接管者的条目。
                && ($this->entries[$id] ?? null) === $entry
            ) {
                $this->bytes -= $entry->bytes;
                unset($this->entries[$id]);
            }
            $entry->flight->finish();
        }
    }

    /**
     * 为共享读取占位，后端返回后仅接纳仍有效且预算允许的副本。
     * @param QueryPlan|CallbackQuery $plan 提供指纹及请求字节上限
     * @param QueryEntry|null $previous 被本次刷新或补登记取代的条目
     * @param Closure(QueryEntry,Closure():bool,?Closure):mixed $load 接收占位、发布权检查和可选的接管确认
     * @return mixed 后端命中或数据库回源的原生结果
     * @throws Throwable 撤销本次占位后原样传播加载、取消或水合异常
     * @prompt 刷新预留等待期间旧加载者可能先完成。明确冲突时保留其结果，响应丢失时撤销可疑副本。
     */
    private function shared(QueryPlan|CallbackQuery $plan, ?QueryEntry $previous, Closure $load): mixed
    {
        $id = $plan->fingerprint;
        // 用当前协程标识临时加载者；后端确认前不继承旧副本的名称或标签。
        $entry = new QueryEntry($plan->scope, $plan->verification, new Flight(Coroutine::id(), 0), [], []);
        // 请求索引已满时仍履行后端登记约定，临时对象不进入请求索引和预算。
        if (
            // 已有指纹可复用槽位，不因索引满而绕过刷新。
            ! $previous
            // 新指纹超出请求上限时仍需履行后端登记契约。
            && count($this->entries) >= $this->limit
        ) {
            QueryCacheManager::record('bypass_capacity');
            return $load($entry, static fn () => true, null);
        }
        // 在途加载没有可恢复的快照。只有原子后端确认换发许可后，才可撤销旧加载者。
        $decision = null;
        // 只有原子模式接管在途加载需要等待后端许可，拒绝时原加载者仍可发布。
        if (
            // 只有存在前任时才可能发生加载权竞争。
            $previous
            // 已发布结果可直接替换，未完成的加载才需要保留原许可。
            && ! $previous->snapshot
            // 原子后端可明确确认换发结果，基础后端没有预留决议。
            && $plan->config['mode'] === 'atomic'
        ) {
            // 其他调用先等待接管决议，避免同时发起第二次换发许可。
            $decision = $this->takeovers[$id] = new Flight(Coroutine::id(), 0);
        }
        $claim = function () use ($id, $entry, $decision): void {
            // 预留往返期间原加载可能已经完成或退出，以接管时实际占用的字节为准。
            $old = $this->entries[$id] ?? null;
            // 旧条目可能已被删除，此时不能再次扣减请求预算。
            $this->bytes -= $old->bytes ?? 0;
            $this->entries[$id] = $entry;
            unset($this->takeovers[$id]);
            $old?->flight->finish();
            $decision?->finish();
        };
        // 无需等后端裁决时立即占位，让同时到达的请求合并到本次加载。
        if (! $decision) {
            $claim();
        }
        // 每次检查都按对象身份重新查索引，同一指纹的后继条目不属于当前加载者。
        $owns = fn () => ($this->entries[$id] ?? null) === $entry;
        try {
            // 只有待裁决的接管才传入回调，让后端成功换发许可后再切换占位。
            $result = $load($entry, $owns, $decision ? $claim : null);
            $this->request->assertActive();
            // 等待共享关联时遇到组删除，保留原调用结果，但下一次读取须重查后端。
            if (
                // 标签尚未返回时无法证明本次命中与删除无关。
                $entry->promotionBlocked
                // 后继占位不能由旧响应移除。
                && $owns()
            ) {
                unset($this->entries[$id]);
                return $result;
            }
            // 发布响应在途时也可能发生删除；失去占位后不能把旧响应计入新条目。
            if (
                // 存储返回前可能被撤权，提升前复核当前占位。
                $owns()
                // 没有取得快照的普通回源不能计入请求命中。
                && $entry->snapshot
                // 网络耗时可能已用完剩余寿命，过期副本不能提升。
                && $entry->expires > hrtime(true)
                // 提升后的累计字节必须留在请求预算内。
                && $this->bytes + $entry->bytes <= $plan->config['max_context_bytes']
            ) {
                $this->bytes += $entry->bytes;
            } elseif ($owns()) {
                // 仍持有占位但未通过提升检查时释放它，已被接管的条目由新加载者管理。
                // 仅存在实际快照时区分超期和容量拒绝，普通跳过发布不计入这两类。
                if ($entry->snapshot) {
                    // 共享确认后仍可能没有空间容纳本地副本。
                    if (
                        // 仅补充新协议计数。
                        $plan instanceof CallbackQuery
                        // 排除本地期限耗尽。
                        && $entry->expires > hrtime(true)
                    ) {
                        QueryCacheManager::record('callback_capacity');
                    }
                    // 先核对剩余寿命，仍然有效却无法提升时才归入容量限制。
                    QueryCacheManager::record($entry->expires <= hrtime(true) ? 'expired' : 'CapacityExceeded');
                }
                unset($this->entries[$id]);
            }
            return $result;
        } catch (\Throwable $error) {
            // 加载失败仍需向调用方传播，清理过程中不能覆盖并发建立的新副本。
            // 仅撤回自己的占位，失去所有权后恢复旧值也会覆盖新结果。
            if ($owns()) {
                unset($this->entries[$id]);
                // 仅明确未改变后端关联时恢复。网络错误可能发生在提交之后，不能猜测旧值仍有效。
                if (
                    // 只有原先已经发布的快照可恢复。
                    $previous?->snapshot
                    // 仅明确拒绝才能证明后端未改动，响应丢失不能猜测成功与否。
                    && $entry->registrationRejected
                    // 登记被拒绝也不能恢复并发组删除前的旧副本。
                    && ! $entry->promotionBlocked
                ) {
                    $this->entries[$id] = $previous;
                    $this->bytes += $previous->bytes;
                }
            }
            throw $error;
        } finally {
            // 明确拒绝时保留原加载。提交状态未知时只撤销本地副本，不猜测后端是否已换发许可。
            if (
                // 未发起接管时没有待唤醒的决议。
                $decision
                // 确认索引仍指向本轮决议，防止清除下一次接管。
                && ($this->takeovers[$id] ?? null) === $decision
            ) {
                unset($this->takeovers[$id]);
                // 预留结果未知时旧许可可能已撤销，只移除仍指向旧加载者的副本。
                if (
                    // 明确拒绝时原加载者保留资格，结果未知才撤销可疑副本。
                    ! $entry->registrationRejected
                    // 只撤回接管前的条目，不能波及随后发布的新结果。
                    && ($this->entries[$id] ?? null) === $previous
                ) {
                    $this->bytes -= $previous->bytes;
                    unset($this->entries[$id]);
                    $previous->flight->finish();
                }
                $decision->finish();
            }
            $entry->flight->finish();
        }
    }

    /**
     * 后端确认名称归属后，移除同一范围内仍占用该名称的旧指纹。
     * @param QueryEntry $owner 刚取得后端确认的加载者
     * @param list<string> $names 当前快照或预留的完整名称摘要
     * @return void
     * @prompt 唤醒操作可能立即切换协程，须先完成全部旧索引和预算的撤销。
     */
    public function confirmBindings(QueryEntry $owner, array $names): void
    {
        // 没有确认的名称时无需扫描其他指纹，也不据此清空已有绑定。
        if (! $names) {
            return;
        }
        $owner->names = $names;
        $removed = [];
        foreach ($this->entries as $id => $entry) {
            // 同范围内名称已改绑，撤销旧指纹占用；其他范围允许使用相同名称。
            if (
                // 后端刚确认的所有者本身必须保留。
                $entry !== $owner
                // 名称只在同一隔离范围内互斥。
                && $entry->scope === $owner->scope
                // 任一名称重叠都意味着另一条目的本地归属已经过时。
                && array_intersect($names, $entry->names)
            ) {
                unset($this->entries[$id]);
                $this->bytes -= $entry->bytes;
                $removed[] = $entry->flight;
            }
        }
        // 唤醒操作可能立即切换协程，须先完成全部旧索引和预算的撤销。
        foreach ($removed as $flight) {
            $flight->finish();
        }
    }

    /**
     * 撤销请求副本及在途发布权。内部允许空选择器清理本范围，不向后端扩大删除范围。
     * @param string $scope 必须匹配的隔离范围摘要
     * @param string|null $id 精确指纹，省略时不限制指纹
     * @param string|null $name 需要匹配的名称摘要
     * @param list<string> $tags 非空时要求至少匹配一个标签摘要
     * @return bool 带标签的精确删除未匹配时为假，其他删除幂等成功
     * @throws LogicException 请求已关闭
     * @throws RuntimeException 当前任务被取消
     * @prompt 标签单独使用时按并集失效，与名称合用时仅过滤该名称对应的目标。
     */
    public function forget(string $scope, ?string $id, ?string $name, array $tags): bool
    {
        $this->request->assertActive();
        $this->expire();
        // 指纹或名称任一存在就限定到单个目标，纯标签删除则作用于整个匹配并集。
        $exact = $id !== null
            // 指纹缺省时，名称仍能将删除限定到一条查询。
            || $name !== null;
        $removed = [];
        foreach ($this->entries as $fingerprint => $entry) {
            // 共享命中可能继承调用方没有传入的标签。响应返回前不确定归属，只禁止本地提升。
            if (
                // 精确删除已有指纹可定位，无需影响同范围其他占位。
                ! $exact
                // 无条件清理仍直接撤销全部匹配项。
                && $tags
                // 不影响其他模型、命名空间或协议。
                && $entry->scope === $scope
                // 已发布副本按实际标签过滤。
                && $entry->snapshot === null
                // 已获得许可的有标签加载按已确认关联处理。
                && ! $entry->tags
            ) {
                $entry->promotionBlocked = true;
            }
            // 精确目标与分组过滤同时生效，不能因同组而删除另一个指纹。
            if (
                // 跨范围的条目即使名称相同也不参与本次失效。
                $entry->scope !== $scope
                // 显式指纹要求精确定位，纯标签删除无需比较指纹。
                || ($id !== null
                    // 不同指纹必须保留，即使它属于同一分组。
                    && $fingerprint !== $id)
                // 仅当调用方按名称定位时才检查别名列表。
                || ($name !== null
                    // 没有登记目标名称的条目不能被连带删除。
                    && ! in_array($name, $entry->names, true))
                // 未附带标签时不对精确目标追加过滤。
                || ($tags
                    // 没有任何共同标签才跳过，匹配一个就满足并集语义。
                    && ! array_intersect($tags, $entry->tags))
            ) {
                continue;
            }
            unset($this->entries[$fingerprint]);
            $this->bytes -= $entry->bytes;
            $removed[] = $entry->flight;
        }
        foreach ($removed as $flight) {
            $flight->finish();
        }
        // 组删除和无标签的精确删除允许重复执行；精确目标附带标签时，必须实际移除了匹配条目才返回 true。
        return ! $exact
            // 无标签限制的精确删除允许目标已不存在。
            || ! $tags
            // 带过滤条件时只有实际移除了匹配目标才算成功。
            || $removed !== [];
    }

    /**
     * 结束请求或取消指定协程尚未完成的加载。
     * @param int|null $owner 协程 ID，null 表示整个请求结束
     * @return void
     * @prompt 任务可能已自然结束，先检查存活状态，取消前撤销仍在使用的加载权。
     */
    public function cancel(?int $owner): void
    {
        foreach ($this->entries as $id => $entry) {
            // 单个任务取消不影响已经发布给同请求其他协程的快照。
            if (
                // 整个请求结束时统一释放所有副本及等待者。
                $owner === null
                // 单协程取消只撤销尚未发布的任务。
                || (! $entry->snapshot
                    // 其他协程的加载者仍有权完成自己的查询。
                    && $entry->flight->owner === $owner)
            ) {
                unset($this->entries[$id]);
                $this->bytes -= $entry->bytes;
                $entry->flight->finish();
            }
        }
    }

    /**
     * 读取前清退到期副本，释放名称占用及字节预算。
     * @return void
     * @prompt 加载中的占位没有结果期限，由加载者或取消路径负责回收。
     */
    private function expire(): void
    {
        // 加载中的占位没有结果期限，由加载者或取消路径负责回收。
        $now = hrtime(true);
        foreach ($this->entries as $id => $entry) {
            // 只回收已发布且到期的快照，在途加载没有有效截止值，不能按过期处理。
            if (
                // 只有已发布的快照才有可用的过期时间。
                $entry->snapshot
                // 到达截止时刻即释放预算，不再复放临界时刻的旧值。
                && $entry->expires <= $now
            ) {
                QueryCacheManager::record('expired');
                unset($this->entries[$id]);
                $this->bytes -= $entry->bytes;
            }
        }
    }
}
