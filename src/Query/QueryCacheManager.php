<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query;

use Closure;
use Hyperf\Database\Model\ModelNotFoundException;
use Hyperf\ModelCache\Context\QueryCacheState;
use Hyperf\ModelCache\Context\QueryEntry;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Exception\QueryCacheConfigurationException;
use Hyperf\ModelCache\Exception\QueryCacheException;
use Hyperf\ModelCache\Exception\QueryCacheInvalidArgumentException;
use Hyperf\ModelCache\Exception\QueryCacheKeyConflictException;
use Hyperf\ModelCache\Exception\QueryCacheSerializationException;
use Hyperf\ModelCache\Exception\QueryCacheStorageException;
use Hyperf\ModelCache\Query\Store\AtomicQueryCacheStore;
use Hyperf\ModelCache\Query\Store\ForgetTarget;
use Hyperf\ModelCache\Query\Store\LoadDecision;
use Hyperf\ModelCache\Query\Store\PublishResult;
use Hyperf\ModelCache\Query\Store\QueryCacheStore;
use Hyperf\ModelCache\Query\Store\QueryTarget;
use JsonException;
use Throwable;

/**
 * 每次操作独立协调两层缓存，只有适配器调用进入存储故障处理范围。
 * @internal
 * @phpstan-import-type QueryConfig from QuerySettings
 * @phpstan-type QueryOptions array{key:?string, tags:list<string>, ttl:?int, force:bool, refresh:bool}
 * @prompt 共享提交结果可能未知，存储错误不能导致重复执行已成功的 SQL。
 */
final class QueryCacheManager
{
    private static array $counters = [];

    /**
     * 绑定当前作用域允许使用的缓存层。
     * @param QueryCacheState|null $local 无活动请求或禁用请求缓存时为空
     * @param QueryCacheStore|AtomicQueryCacheStore|null $store 作用域仅允许本地缓存时为空
     * @param QueryConfig $config 已校验的期限、容量和存储策略
     * @return void
     * @prompt 只启用请求层时共享后端为空，只有共享层时也不能假定存在当前请求。
     */
    public function __construct(
        private readonly ?QueryCacheState $local,
        private readonly QueryCacheStore|AtomicQueryCacheStore|null $store,
        private readonly array $config,
    ) {
    }

    /**
     * 记录当前进程的缓存事件，避免把查询参数写入指标。
     * @param string $reason 固定事件名或发布结果名
     * @return void
     * @prompt 事件名用于跨请求汇总，禁止包含键、SQL、标签或其他高基数业务数据。
     */
    public static function record(string $reason): void
    {
        // 每种原因独立累计，首次出现从零开始，避免重置其他路径的运行指标。
        self::$counters[$reason] = (self::$counters[$reason] ?? 0) + 1;
    }

    /**
     * 读取本进程累计值，调用后不清零。
     * @return array<string,int> 按事件名统计的发生次数
     * @prompt 同一 Worker 持续服务多个请求，按差值观测命中和回源，分页回源次数不等于 SQL 数。
     */
    public static function counters(): array
    {
        return self::$counters;
    }

    /**
     * 协调请求层和共享后端，命中时复用原生水合路径。
     * @param QueryPlan $plan 已编译的查询及作用域
     * @param QueryOptions $options 本次读取策略，名称和标签尚未转换为摘要
     * @param Closure(QuerySnapshot):mixed $run 原生执行或快照水合回调
     * @return mixed 原生模型、集合、分页器或空结果
     * @throws QueryCacheException 配置、名称、载荷或存储无法满足读取约定
     * @throws QueryCacheInvalidArgumentException 登记数量超限
     * @throws ModelNotFoundException 原生必需查询未找到模型
     * @throws Throwable 调用方的读取或水合回调失败，保留原异常
     * @throws JsonException 结果无法编码为 JSON
     * @prompt 允许负缓存时，先完成空结果的发布，再向调用方抛出原生异常。
     */
    public function execute(QueryPlan $plan, array $options, Closure $run): mixed
    {
        [$options['key'], $options['tags']] = $this->metadata($options['key'], $options['tags']);
        // 主动刷新单独计数，避免与自然未命中混淆。
        if ($options['refresh']) {
            self::record('refresh');
        }
        // 没有共享后端时由请求层独立管理关联和预算，跳过远端预留流程。
        if (! $this->store) {
            return $this->local->execute($plan, $options, $run);
        }
        $target = new QueryTarget($plan->scope, $plan->fingerprint, $plan->verification, $options['key'], $options['tags'],
            $this->config['max_aliases'], $this->config['max_tags'], $this->config['max_result_bytes'], $plan->paginated);
        $deadline = hrtime(true) + $this->config['metadata_wait_ms'] * 1000000;
        $missing = null;
        // 允许负缓存时，先完成空结果的发布，再向调用方抛出原生异常。
        $native = static function (QuerySnapshot $snapshot) use ($run, $plan, &$missing) {
            try {
                return $run($snapshot);
            } catch (ModelNotFoundException $error) {
                // 必需读取可能以异常报告缺行，暂存原异常以便先完成允许的负缓存发布。
                // 只有已捕获空行的指定入口可延迟抛错，模型事件中的同类异常必须立即传播。
                if (
                    // 普通入口抛出的异常不能按缺行命中处理。
                    ! $plan->negativeException
                    // 捕获到非空行或未捕获行时，异常可能来自模型事件。
                    || $snapshot->rows !== []
                ) {
                    throw $error;
                }
                $missing = $error;
                return null;
            }
        };
        $load = fn (?QueryEntry $entry, Closure $owns, ?Closure $claim = null) =>
            $this->load($target, $plan->paginated, $options, $native, $entry, $owns, $deadline, $claim);
        // 未开启请求层时没有本地所有权竞争，发布权仍由后端许可控制。
        $result = $this->local ? $this->local->execute($plan, $options, $native, $load) : $load(null, static fn () => true);
        // 发布完成仍需恢复 ORM 的缺行异常，不能把必需读取变成返回 null 的普通读取。
        if ($missing) {
            throw $missing;
        }
        return $result;
    }

    /**
     * 协调闭包请求和共享存储，保持两层等待预算相互独立。
     * @param CallbackQuery $plan 闭包结果的作用域、身份和可信编码器
     * @param QueryOptions $options 已摘要化的标签和读取策略
     * @param Closure(list<string>):array{mixed,bool} $run 只读回源及发布资格
     * @return mixed 原始闭包值或独立复放结果
     * @throws Throwable 缓存协调、只读检查或业务闭包失败
     * @prompt 共享等待从实际访问后端时起算，不能把本地排队耗时重复扣减。
     */
    public function executeCallback(CallbackQuery $plan, array $options, Closure $run): mixed
    {
        // 仅请求层时不构造后端目标，也不分配租期。
        if (! $this->store) {
            return $this->local->execute($plan, $options, $run);
        }
        // 显式键已经决定指纹，无需再占用 ORM 名称索引。
        $target = new QueryTarget($plan->scope, $plan->fingerprint, $plan->verification, null, $options['tags'],
            $this->config['max_aliases'], $this->config['max_tags'], $this->config['max_result_bytes'], validator: $plan->codec);
        $load = fn (?QueryEntry $entry, Closure $owns, ?Closure $claim = null) =>
            $this->loadCallback($target, $plan, $options, $run, $entry, $owns, $claim);
        // 无请求层时仍由共享许可控制回填。
        return $this->local ? $this->local->execute($plan, $options, $run, $load) : $load(null, static fn () => true);
    }

    /**
     * 执行闭包共享读取，业务调用始终位于适配器异常处理之外。
     * @param QueryTarget $target 无名称的显式指纹目标
     * @param CallbackQuery $plan 此次操作的复放许可、预算与终态
     * @param QueryOptions $options 寿命、刷新、空值和分组策略
     * @param Closure(list<string>):array{mixed,bool} $run 返回最终结果与发布资格
     * @param QueryEntry|null $entry 可选的请求占位
     * @param Closure():bool $owns 本地加载权是否仍属于本次操作
     * @param (Closure():void)|null $claim 接管已在途的本地加载
     * @return mixed 热读独立复放结果或本次业务值
     * @throws QueryCacheStorageException 严格读取、刷新或发布未获确认
     * @throws QueryCacheSerializationException 带标签的命中无法复放
     * @throws Throwable 业务闭包、参数校验或生命周期检查失败
     * @prompt 已执行的闭包绝不能因写入、释放或响应丢失而重新执行。
     */
    private function loadCallback(QueryTarget $target, CallbackQuery $plan, array $options, Closure $run, ?QueryEntry $entry, Closure $owns, ?Closure $claim): mixed
    {
        $codec = $plan->codec;
        $refresh = $options['refresh'];
        // 刷新要求确认旧结果已被撤销。
        $strict = $refresh
            // 带标签读必须确认登记，不允许无关联降级。
            || $target->tags;
        $permit = null;
        try {
            try {
                $start = hrtime(true);
                // 闭包即使无标签也要等待当前加载者，避免并发重复组装。
                if ($this->config['mode'] === 'atomic') {
                    $deadline = $start + $this->config['metadata_wait_ms'] * 1000000;
                    [$decision, $start] = $this->acquire($target, $refresh, $deadline, true);
                    $permit = $decision->permit;
                    $hit = $decision->hit;
                } elseif ($refresh) {
                    // 基础模式刷新先确认删除，避免回源失败后恢复旧结果。
                    $this->io('delete', fn () => $this->store->delete($target->fingerprint));
                    $hit = null;
                } else {
                    // 基础后端只读取一个精确指纹。
                    $hit = $this->io('read', fn () => $this->store->read($target->fingerprint));
                }
                // 命中先验证协议和有效期，合法业务 null 不代表缺失。
                if ($hit) {
                    $tags = $hit->tags;
                    $payload = $hit->payload;
                    // 自定义后端也必须遵守关联、字节和时钟约束。
                    if (
                        // 刷新必须取得新加载权。
                        $refresh
                        // 闭包协议没有别名。
                        || $hit->names
                        // 不能漏记任何调用方要求的标签。
                        || array_diff($target->tags, $tags)
                        // 后端不能绕过本地关联上限。
                        || count($tags) > $target->maxTags
                        // 载荷和关联共用单条预算。
                        || strlen($payload) + strlen(serialize([[], $tags])) > $target->maxBytes
                        // 到期条目不可复放。
                        || $hit->remainingMs <= 0
                        // 限制毫秒到单调时钟的转换。
                        || $hit->remainingMs > intdiv(PHP_INT_MAX - $start, 1000000)
                    ) {
                        throw new QueryCacheSerializationException('Invalid callback cache hit.');
                    }
                    $result = $codec->restore($payload);
                    $expires = $start + $hit->remainingMs * 1000000;
                }
            } catch (QueryCacheInvalidArgumentException $error) {
                // 后端明确拒绝补登记，原本地快照仍可使用。
                if ($entry) {
                    $entry->registrationRejected = true;
                }
                throw $error;
            } catch (QueryCacheStorageException|QueryCacheSerializationException $error) {
                // 仅统计读取阶段的故障，用户闭包可能抛出同名异常。
                if ($error instanceof QueryCacheSerializationException) {
                    self::record('callback_invalid_payload');
                } elseif ($error->stage === 'metadata_wait') {
                    // 两种超时降级策略共享原因计数。
                    self::record('callback_wait_timeout');
                }
                // 请求取消优先于降级回源。
                RequestScope::current()?->assertActive();
                // 元数据不足发生在提交前；其他刷新故障须按接管未知处理。
                if (
                    // 序列化拒绝没有存储阶段。
                    $error instanceof QueryCacheStorageException
                    // 此时旧许可尚未改变。
                    && $error->stage === 'metadata_capacity'
                ) {
                    self::record('callback_capacity');
                    // 无请求层时不保留拒绝标志。
                    if ($entry) {
                        $entry->registrationRejected = true;
                    }
                } elseif ($refresh) {
                    // 无法确认后端是否接管，只清除此协议与作用域的本地状态。
                    $this->local?->forget($target->scope, null, null, []);
                }
                // 严格读取必须把故障交给调用方。
                if ($strict) {
                    throw $error;
                }
                // 无许可回源只允许返回结果，不能提升到任一缓存层。
                return $run([])[0];
            }
            // 取得许可时请求可能已经关闭。
            RequestScope::current()?->assertActive();
            // 只有确认后端换发许可后才允许接管本地旧加载。
            if ($permit) {
                $claim?->__invoke();
            }
            // 热读不调用业务闭包，也不续期。
            if ($hit) {
                $plan->outcome = 'hit_shared';
            } else {
                // 继承的标签同样参与递归删除检查。
                $tags = array_keys($permit->tagVersions ?? []);
                // 让本地条件删除也能识别在途加载。
                if ($entry) {
                    $entry->tags = $tags;
                }
                [$result, $publish] = $run($tags);
                // 关闭中的请求不能继续编码结果。
                RequestScope::current()?->assertActive();
                // 路由漂移或写入拒绝时不能继续编码。
                if (! $publish) {
                    return $result;
                }
                // 只统计因顶层空值跳过的结果。
                if (
                    // force 只放宽顶层空值。
                    ! $options['force']
                    // 空分页依据当前页判断。
                    && CallbackCodec::emptyResult($result)
                ) {
                    self::record('callback_empty_skipped');
                    return $result;
                }
                // 共享容量独立于请求剩余容量，后者只约束提升。
                $payload = $codec->encode($result, $target->maxBytes - strlen(serialize([[], $tags])));
                // 编码可能调用当前分页路径解析器。
                RequestScope::current()?->assertActive();
                // 编码期间可能发生取消、删除或接管。
                if (
                    // 整树无法无损复放。
                    $payload === null
                    // 后继加载有独立发布权。
                    || ! $owns()
                ) {
                    return $result;
                }
                // 从提交开始计时，网络耗时不延长本地有效期。
                $ttl = $options['ttl'] ?? $this->config['ttl'];
                $expires = hrtime(true) + $ttl * 1000000000;
                try {
                    // 原子许可不能退化成无条件基础写入。
                    if ($permit) {
                        // 仅原始令牌可以提交这份载荷。
                        $status = $this->io('publish', fn () => $this->store->publish($permit, $payload, $ttl));
                    } else {
                        // basic 没有跨请求撤销旧发布权的保证。
                        $this->io('write', fn () => $this->store->write($target->fingerprint, $payload, $ttl));
                        $status = PublishResult::Published;
                    }
                } catch (QueryCacheStorageException) {
                    // 发布响应丢失时不能推断写入失败。
                    self::record('callback_commit_unknown');
                    // 存储故障不能掩盖请求取消。
                    RequestScope::current()?->assertActive();
                    // 不能根据断连推断后端未提交，更不能重试写入。
                    if ($strict) {
                        throw new QueryCacheStorageException('publish', 'commit_unknown');
                    }
                    return $result;
                }
                // 后端提交完成后再决定本地提升资格。
                RequestScope::current()?->assertActive();
                // 闭包没有名称，任何名称决议都意味着适配器协议不兼容。
                if (in_array($status, [PublishResult::KeyConflict, PublishResult::BindingChanged], true)) {
                    throw new QueryCacheStorageException('publish', 'protocol');
                }
                // 租期、代次、标签或容量拒绝时仅返回业务结果。
                if ($status !== PublishResult::Published) {
                    // 容量拒绝和令牌或关联失效有不同的排查方向。
                    self::record($status === PublishResult::CapacityExceeded ? 'callback_capacity' : 'callback_lease_lost');
                    return $result;
                }
                $plan->outcome = 'loaded';
                $permit = null;
            }
            // 请求层在返回时再次核对代次、剩余寿命和累计预算。
            if ($entry) {
                $entry->tags = $tags;
                $entry->expires = $expires;
                // 关联与已编码载荷同时占用请求余额。
                $entry->bytes = strlen($payload) + strlen(serialize([[], $tags]));
                $entry->snapshot = $payload;
            }
            return $result;
        } finally {
            // 清理只针对尚未确认的许可，禁止覆盖业务异常和后继结果。
            if ($permit) {
                try {
                    $this->store->release($permit);
                } catch (Throwable) {
                    // 依赖租期回收，不能因为释放失败再次执行闭包。
                    self::record('callback_release_failure');
                }
            }
        }
    }

    /**
     * 删除已规范化的闭包键或标签，不重复摘要化。
     * @param string $scope 当前闭包范围
     * @param string|null $id 精确指纹，组删除时为空
     * @param list<string> $tags 规范化的标签摘要
     * @return bool 删除成功或幂等缺失为真
     * @throws QueryCacheException 共享删除失败
     * @prompt 共享端精确缺失仍应移除对应本地副本，不能误删整个模型范围。
     */
    public function forgetCallback(string $scope, ?string $id, array $tags): bool
    {
        return $this->invalidate($scope, $id, null, $tags, true);
    }

    /**
     * 先确认共享删除结果，再撤销本请求可继续命中的副本。
     * @param string $scope 当前隔离范围摘要
     * @param string|null $id 构造器提供的精确指纹
     * @param string|null $name 模型入口提供的原始名称
     * @param list<string> $tags 过滤精确目标或选择多个分组的原始标签
     * @return bool 精确过滤未匹配时为假，无条件删除允许目标已缺失
     * @throws QueryCacheInvalidArgumentException 标签去重后仍超限
     * @throws QueryCacheException 后端能力不足或无法确认删除结果
     * @prompt 标签单独使用时按并集失效，与名称合用时仅过滤该名称对应的目标。
     */
    public function forget(string $scope, ?string $id, ?string $name, array $tags): bool
    {
        [$name, $tags] = $this->metadata($name, $tags);
        return $this->invalidate($scope, $id, $name, $tags, false);
    }

    /**
     * 统一处理后端删除确认和请求副本撤销。
     * @param string $scope 隔离范围摘要
     * @param string|null $id 精确指纹
     * @param string|null $name ORM 名称摘要
     * @param list<string> $tags 标签摘要
     * @param bool $callback 闭包使用精确指纹或按组失效
     * @return bool 已确认幂等成功或实际删除
     * @throws QueryCacheException 无法确认后端结果
     * @prompt 共享层决定过滤结果，不能用过时本地标签替代。
     */
    private function invalidate(string $scope, ?string $id, ?string $name, array $tags, bool $callback): bool
    {
        // 仅请求模式没有共享状态需要协调，本地过滤结果就是最终删除结果。
        if (! $this->store) {
            return $this->local->forget($scope, $id, $name, $tags);
        }
        try {
            // 基础后端只接受匿名指纹，不能向它传递名称或标签条件。
            if ($this->config['mode'] === 'basic') {
                // 通过统一异常边界删除精确键，后端拒绝时不能继续报告成功。
                $this->io('forget', fn () => $this->store->delete($id));
            } else {
                // 原子后端需要在同一步验证名称归属、标签条件并撤销发布许可。
                $target = new ForgetTarget($scope, $id, $name, $tags);
                // 让后端返回实际处理的指纹，避免依据过时的请求副本判断名称归属。
                $result = $this->io('forget', fn () => $this->store->forget($target));
                // 标签不符或带过滤条件的目标不存在都没有实际匹配，保留本地副本并返回 false。
                if (
                    // 过滤不匹配时必须保留本地副本。
                    $result->status === 'FilterMismatch'
                    // 后端没有找到目标时还要区分是否要求验证标签。
                    || ($result->status === 'Absent'
                        // 带标签时无法证明匹配，不能报告条件删除成功。
                        && $tags)
                ) {
                    return false;
                }
                // ORM 名称可能重新绑定，闭包始终以调用时的精确指纹为准。
                if (! $callback) {
                    $id = $result->fingerprint;
                }
            }
        } catch (QueryCacheException $error) {
            // 后端可能已提交。只撤销当前范围的本地状态，不能重发更宽泛的后端删除。
            $this->local?->forget($scope, null, null, []);
            throw $error;
        }
        // 组删除和幂等缺失可能没有精确指纹；名称改绑时还要撤销本地旧归属。
        // 闭包组删除只清除匹配的本地标签，精确删除已由共享层裁决。
        $groups = $callback
            // 有指纹时不能再次用本地标签过滤。
            && $id === null ? $tags : [];
        $this->local?->forget($scope, $id, null, $groups);
        // 后端按名称返回了指纹时，还要清除本地名称曾指向的旧副本。
        if (
            // 只有按名称定位时需要把别名映射回本地指纹。
            $name !== null
            // 后端确认指纹后才可精确清理，避免按过时名称扩大范围。
            && $id !== null
        ) {
            $this->local?->forget($scope, null, $name, []);
        }
        return true;
    }

    /**
     * 统一处理读取和删除的关联输入，确保两条路径使用相同的摘要及顺序。
     * @param string|null $name 原始名称，匿名时为空
     * @param list<string> $tags 允许重复且无顺序要求的标签
     * @return array{?string,list<string>} 可空名称摘要及去重排序后的标签摘要
     * @throws QueryCacheInvalidArgumentException 标签数量超过配置上限
     * @throws QueryCacheConfigurationException 基础后端不能履行关联请求
     * @prompt 匿名用 null 表示，不能给匿名查询分配一个共同的名称摘要。
     */
    private function metadata(?string $name, array $tags): array
    {
        // 同一标签只占一个配额，去重后重新编号，保证传给适配器的是连续列表。
        $tags = array_values(array_unique($tags));
        // 在访问后端前拒绝超额列表，避免部分标签登记成功。
        if (count($tags) > $this->config['max_tags']) {
            throw new QueryCacheInvalidArgumentException('Exceeded max_tags.');
        }
        // 共享基础模式无法保证名称唯一性或标签失效，不能静默丢弃这些约束。
        if (
            // 只有接入共享存储才受后端能力约束。
            $this->config['store'] !== null
            // 基础模式缺少原子维护关联的能力。
            && $this->config['mode'] === 'basic'
            // 显式名称需要独占归属，不能降级成匿名读写。
            && ($name !== null
                // 标签要求跨请求失效，基础存储无法履约。
                || $tags)
        ) {
            throw new QueryCacheConfigurationException('Basic query storage cannot register names or tags.');
        }
        // 匿名用 null 表示，不能给匿名查询分配一个共同的名称摘要。
        $digest = static fn (string $value) => hash('sha256', $value);
        $tags = array_map($digest, $tags);
        sort($tags, SORT_STRING);
        // 保留 null 表示匿名请求；只有显式名称才需要与已登记的摘要比较。
        return [$name === null ? null : $digest($name), $tags];
    }

    /**
     * 获取共享快照或加载权，执行一次原生读取或复放，再按许可决定能否发布。
     * @param QueryTarget $target 已隔离的查询身份和关联约束
     * @param bool $paginated 是否需要校验分页总数
     * @param QueryOptions $options 已规范化的读取与回填策略
     * @param Closure(QuerySnapshot):mixed $run 原生读取或水合入口
     * @param QueryEntry|null $entry 本次请求占位，未启用请求层时为空
     * @param Closure():bool $owns 检查本地占位是否仍属于当前加载者
     * @param int $deadline 登记等待的单调时钟截止时间（纳秒）
     * @param (Closure():void)|null $claim 原子刷新取得许可后切换请求内加载者
     * @return mixed 独立水合的结果，失去发布权时仍可返回给原调用者
     * @throws QueryCacheInvalidArgumentException 关联数量超限
     * @throws QueryCacheKeyConflictException 预留或发布时名称已被其他查询占用
     * @throws QueryCacheSerializationException 严格读取遇到无效快照
     * @throws QueryCacheStorageException 严格操作失败或登记超时
     * @throws QueryCacheConfigurationException 后端环境不满足协议
     * @throws Throwable 原生 SQL、模型事件及请求生命周期异常原样传播
     * @throws JsonException 结果无法编码为 JSON
     * @prompt 匿名读取可以降级，命名和刷新必须确认关联。将 SQL 和水合放在存储异常处理之外以防重跑。
     */
    private function load(QueryTarget $target, bool $paginated, array $options, Closure $run, ?QueryEntry $entry, Closure $owns, int $deadline, ?Closure $claim): mixed
    {
        $refresh = $options['refresh'];
        // 直接回源无法证明已清旧值或已登记关联，只有普通匿名读允许在存储故障时降级。
        $strict = $refresh
            // 自定义名称必须确认归属，查库成功无法替代绑定确认。
            || $target->name !== null
            // 调用方依赖后续按组删除，不能丢弃标签后静默返回。
            || $target->tags;
        $permit = null;
        $snapshot = new QuerySnapshot();
        try {
            try {
                $start = hrtime(true);
                // 原子模式一次取得命中结果或加载许可，后续写入必须受该许可约束。
                if ($this->config['mode'] === 'atomic') {
                    [$decision, $start] = $this->acquire($target, $refresh, $deadline);
                    $permit = $decision->permit;
                    $hit = $decision->hit;
                    // 匿名读取遇到其他加载者可自行查库，但无许可时不能走基础写入分支。
                    if (
                        // 没有共享快照可复放，本次需要自行查库。
                        ! $hit
                        // 其他加载者持有发布权，本次结果只能返回给调用方。
                        && ! $permit
                    ) {
                        $snapshot->cacheable = false;
                    }
                } elseif ($refresh) {
                    // 基础刷新无法条件覆盖，先删除旧值再回源，避免后续继续命中旧快照。
                    // 删除失败必须中止刷新，不能把单纯查库当成已完成清理。
                    $this->io('delete', fn () => $this->store->delete($target->fingerprint));
                    $hit = null;
                } else {
                    // 普通基础读取没有预留步骤，未命中时才进入后续加载。
                    // 读取只使用指纹定位，封装的版本与查询身份还需在复放前核验。
                    $hit = $this->io('read', fn () => $this->store->read($target->fingerprint));
                }
                // 非空命中才携带有效期和关联信息，冷读则由后续 ORM 执行填充快照。
                if ($hit) {
                    // 自定义适配器也须返回完整关联和可表示的剩余寿命，不能把刷新当作命中。
                    if (
                        // 刷新必须取得新结果，不能接受后端返回旧命中。
                        $refresh
                        // 载荷超过本次预算时禁止解码和提升。
                        || strlen($hit->payload) > $target->maxBytes
                        // 剩余时间非正表示副本已失效。
                        || $hit->remainingMs <= 0
                        // 毫秒换算为纳秒后必须能安全加到起始时间。
                        || $hit->remainingMs > intdiv(PHP_INT_MAX - $start, 1000000)
                        // 匿名读取没有名称需要核验。
                        || ($target->name !== null
                            // 显式名称必须已在命中中登记，否则不能宣称绑定成功。
                            && ! in_array($target->name, $hit->names, true))
                        // 缺少任一请求标签都会破坏后续按组删除的语义。
                        || array_diff($target->tags, $hit->tags)
                    ) {
                        throw new QueryCacheSerializationException('Invalid query cache hit.');
                    }
                    $snapshot = QuerySnapshot::decode($hit->payload, $target->verification, $paginated);
                    // 从发出请求时起算，网络和解码耗时不能延长本地副本的有效期。
                    $expires = $start + $hit->remainingMs * 1000000;
                    $names = $hit->names;
                    $tags = $hit->tags;
                    $payload = $hit->payload;
                }
            } catch (QueryCacheInvalidArgumentException|QueryCacheKeyConflictException $error) {
                // 参数和名称冲突属于明确拒绝，不能按存储超时降级或尝试覆盖原绑定。
                self::record('registration_rejected');
                // 只有启用请求层才存在需要恢复的本地状态，记录拒绝原因供接管流程判断。
                if ($entry) {
                    $entry->registrationRejected = true;
                }
                throw $error;
            } catch (QueryCacheStorageException|QueryCacheSerializationException $error) {
                // 容量拒绝发生在提交前；超时、响应丢失或损坏数据均不能据此恢复旧副本。
                if (
                    // 只在本地存在占位时记录拒绝状态。
                    $entry
                    // 存储异常才携带可辨识的失败阶段。
                    && $error instanceof QueryCacheStorageException
                    // 元数据容量拒绝发生在写入前，其他失败无法保证原状态仍在。
                    && $error->stage === 'metadata_capacity'
                ) {
                    $entry->registrationRejected = true;
                }
                self::record('read_failure');
                // 存储调用可能让出协程，降级查库前先排除请求已取消的情况。
                RequestScope::current()?->assertActive();
                // 刷新及带关联的请求不能仅靠查库履约，必须向调用方报告后端失败。
                if ($strict) {
                    throw $error;
                }
                // 匿名读可用独立空快照重新取行，不再使用校验失败的共享数据。
                return $run(new QuerySnapshot());
            }

            // 后端返回期间请求可能已结束，切换加载者前先确认仍有效。
            RequestScope::current()?->assertActive();
            // 仅成功换发的许可可以接管。唤醒等待者可能切换协程，随后重新核对占位。
            if (
                // 确认后端已换发许可后才能切换加载者。
                $permit
                // 仅存在待接管的本地任务时才执行回调。
                && $claim
            ) {
                $claim();
            }
            // 仅通过载荷验证的共享结果计入命中，避免损坏快照抬高命中率。
            if ($hit) {
                self::record('shared_hit');
            } elseif (! $refresh) {
                // 刷新在入口已单独计数，此处只统计普通读未命中。
                self::record('miss');
            }
            // 仅当前占位持有者能修改请求内名称，防止过时响应撤销后继绑定。
            if (
                // 未启用请求层时没有待同步的本地关联。
                $entry
                // 等待后重新确认所有权，旧加载者不能撤销后继名称。
                && $owns()
            ) {
                // 命中采用已确认名称，冷读采用许可中的绑定键；基础模式没有许可，按空列表处理。
                $this->local?->confirmBindings($entry, $hit->names
                    // 冷读只同步已获许可的名称，不采用请求中尚未确认的名称。
                    ?? array_keys($permit->bindings
                        // 基础后端没有预留协议，也没有可同步的别名。
                        ?? []));
            }
            // SQL 与模型事件位于存储异常边界之外，避免把业务异常当作缓存失败再次执行。
            $result = $run($snapshot);
            // SQL 或模型事件可能挂起，恢复后先检查请求取消再处理发布。
            RequestScope::current()?->assertActive();
            // 失去占位仍可返回本次 ORM 结果，但不能写回或提升到请求层。
            if (! $owns()) {
                return $result;
            }
            // 只有冷读需要编码并写入，共享命中不能因再次读取而续期。
            if (! $hit) {
                // force 只放行已捕获的空列表，不能把未捕获的结果当成空查询发布。
                if (
                    // 无法无损复放的字段会使整条快照不可用。
                    ! $snapshot->cacheable
                    // 尚未捕获行不能视为已查证缺行。
                    || $snapshot->rows === null
                    // 通过前面的空值检查后，空列表才表示查询确实没有结果。
                    || (! $snapshot->rows
                        // 调用方未要求保留空结果时跳过写入。
                        && ! $options['force'])
                ) {
                    self::record('skipped');
                    // 明确空结果且未启用强制缓存时另计跳过原因，区别于没有捕获行。
                    if (
                        // 只为确认过的空行集记录空结果指标。
                        $snapshot->rows === []
                        // 允许缓存空结果时，跳过原因不能归到默认空值策略。
                        && ! $options['force']
                    ) {
                        self::record('empty_skipped');
                    }
                    return $result;
                }
                // 许可保存名称到代次的映射，本地只需名称列表，基础写入不登记名称。
                $names = array_keys($permit->bindings ?? []);
                // 后端负责验证标签版本，请求副本只保存过滤所需的标签键。
                $tags = array_keys($permit->tagVersions ?? []);
                $payload = $snapshot->encode($target->verification);
                // 载荷和关联共同占用单条预算，超限仍返回查询结果但不发布。
                if (strlen($payload) + strlen(serialize([$names, $tags])) > $target->maxBytes) {
                    self::record('CapacityExceeded');
                    return $result;
                }
                // 只有本次显式指定的寿命才覆盖默认值，命中路径不重新起算。
                $ttl = $options['ttl'] ?? $this->config['ttl'];
                $expires = hrtime(true) + $ttl * 1000000000;
                try {
                    // 已获许可时必须条件发布，禁止绕过后端的删除和代次校验。
                    if ($permit) {
                        // 将载荷和原许可一起提交，由存储判断回源期间是否发生失效。
                        $status = $this->io('publish', fn () => $this->store->publish($permit, $payload, $ttl));
                        self::record($status->name);
                        // 名称在回源期间已改绑，显式报告冲突，避免调用方误认注册成功。
                        if ($status === PublishResult::KeyConflict) {
                            throw new QueryCacheKeyConflictException('Query cache name was reassigned.');
                        }
                        // 其他未发布状态允许返回已查到的结果，但不能把它提升为本地命中。
                        if ($status !== PublishResult::Published) {
                            return $result;
                        }
                        // 只有确认发布成功才解除清理责任，其他退出路径统一按令牌释放。
                        $permit = null;
                    } else {
                        // 基础模式没有加载令牌，按指纹直接写入，不承诺并发删除保护。
                        // 适配器拒绝写入时统一转换为发布失败，避免请求层保存未确认的值。
                        $this->io('write', fn () => $this->store->write($target->fingerprint, $payload, $ttl));
                    }
                } catch (QueryCacheStorageException $error) {
                    // 发布响应失败可能发生在写入之后，不能盲目重试或再次执行 SQL。
                    self::record('publish_failure');
                    // 匿名请求也要先检查取消状态，避免把请求终止当作普通缓存降级。
                    RequestScope::current()?->assertActive();
                    // 带名称、标签或刷新意图时需要明确的提交结果，向上报告失败。
                    if ($strict) {
                        throw $error;
                    }
                    return $result;
                }
            }
            // 发布等待可能跨过请求结束时刻，不能再向已关闭的状态写入候选。
            RequestScope::current()?->assertActive();
            // 此处只填充候选对象，调用方还会在 I/O 返回后复核索引归属及请求预算。
            if ($entry) {
                $entry->names = $names;
                $entry->tags = $tags;
                $entry->expires = $expires;
                // 与发布前采用相同的载荷和关联计费口径，避免请求层漏算元数据。
                $entry->bytes = strlen($payload) + strlen(serialize([$names, $tags]));
                $entry->snapshot = $snapshot;
            }
            return $result;
        } finally {
            // 未确认发布成功的许可由当前加载者负责释放，防止后续请求一直等待租期结束。
            if ($permit) {
                try {
                    $this->store->release($permit);
                } catch (\Throwable) {
                    // 适配器清理错误不能覆盖原异常或成功取得的查询结果，残余预留由租期回收。
                    self::record('release_failure');
                }
            }
        }
    }

    /**
     * 在执行 SQL 前等待关联登记机会，重试共用原截止时间。
     * @param QueryTarget $target 每次重新检查的查询及关联
     * @param bool $refresh 刷新要求立即接管，不等待其他加载者
     * @param int $deadline 本次登记等待截止时刻（单调时钟纳秒）
     * @param bool $waitForOwner 闭包普通读即使没有名称和标签也要等待当前加载者
     * @return array{LoadDecision,int} 最终决策及该次调用的起始纳秒数
     * @throws QueryCacheStorageException 等待超时或适配器失败
     * @throws QueryCacheException 名称冲突、候选无效或配置错误
     * @throws QueryCacheInvalidArgumentException 关联数量超限
     * @prompt 名称冲突必须在修改任何关联前拒绝；新登记要复核已验证的载荷代次。
     */
    private function acquire(QueryTarget $target, bool $refresh, int $deadline, bool $waitForOwner = false): array
    {
        $delay = 1000;
        while (true) {
            $start = hrtime(true);
            // 每次竞争都重新申请受租期约束的许可，不能复用上轮忙状态对应的数据。
            $decision = $this->io('acquire', fn () => $this->store->acquire($target, $refresh, $this->config['load_lease_ms']));
            // 忙状态只有匿名无标签读能直接返回；带关联的调用必须取得可确认的登记结果。
            if (
                // 已持有许可就交由调用方加载。
                $decision->permit
                // 已有快照就进入命中校验，避免重复申请。
                || $decision->hit
                // 普通读取可以在竞争时选择降级，刷新必须确认预留结果。
                || (! $refresh
                    // 只有旧 ORM 路径允许无关联读取在首次竞争时直接回源。
                    && ! $waitForOwner
                    // 显式名称需要等待后端确认归属。
                    && $target->name === null
                    // 不带标签才可跳过分组登记直接回源。
                    && ! $target->tags)
            ) {
                return [$decision, $start];
            }
            // 把剩余纳秒换算成退避使用的微秒，等待预算包含此前的存储往返。
            $remaining = intdiv($deadline - hrtime(true), 1000);
            // 刷新不排队重试；普通登记剩余不足一毫秒时也停止，避免越过截止时间。
            if (
                // 刷新需要明确的接管结果，不能按普通读轮询。
                $refresh
                // 剩余时间不足一轮等待时及时结束，避免超出预算。
                || $remaining < 1000
            ) {
                throw new QueryCacheStorageException('acquire', 'metadata_wait');
            }
            // 适配器已归还连接。以微秒退避，协程环境让出执行权而不阻塞整个 Worker。
            $wait = min($remaining, $delay);
            self::record('shared_wait');
            // 协程中主动让出执行权，允许同一进程的许可持有者继续发布。
            if (\Hyperf\Engine\Coroutine::id() > 0) {
                \Swoole\Coroutine::sleep($wait / 1000000);
            } else {
                // 非协程调用没有调度器可让出，按同一微秒预算执行同步退避。
                usleep($wait);
            }
            // 退避期间请求可能已取消，重试前先阻止后续存储访问。
            RequestScope::current()?->assertActive();
            // 实际唤醒时间可能晚于预期，超时后不再发出新预留请求。
            if (hrtime(true) >= $deadline) {
                throw new QueryCacheStorageException('acquire', 'metadata_wait');
            }
            $delay = min(20000, $delay * 2);
        }
    }

    /**
     * 保留协议异常，统一隔离第三方客户端错误及其可能携带的敏感信息。
     * @template TResult
     * @param string $operation 用于诊断的固定操作名
     * @param Closure():TResult $call 仅执行一次适配器操作
     * @return TResult 适配器原始返回值
     * @throws QueryCacheException 适配器报告协议错误或存储故障
     * @throws QueryCacheInvalidArgumentException 适配器拒绝无效输入
     * @prompt 不在此重试，异常发生时写入可能已经提交。
     */
    private function io(string $operation, Closure $call): mixed
    {
        // 不在此重试，异常发生时写入可能已经提交。
        try {
            return $call();
        } catch (QueryCacheException|QueryCacheInvalidArgumentException $error) {
            // 已分类的缓存异常保留原类型，调用方需要区分配置、冲突和存储故障。
            throw $error;
        } catch (\Throwable) {
            // 适配器内部异常可能带有连接或载荷信息，只暴露失败操作与阶段。
            throw new QueryCacheStorageException($operation, 'adapter');
        }
    }
}
