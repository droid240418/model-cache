<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Support;

use Closure;
use Hyperf\ModelCache\Exception\QueryCacheInvalidArgumentException;
use Hyperf\ModelCache\Exception\QueryCacheKeyConflictException;
use Hyperf\ModelCache\Exception\QueryCacheSerializationException;
use Hyperf\ModelCache\Exception\QueryCacheStorageException;
use Hyperf\ModelCache\Query\Store\AtomicQueryCacheStore;
use Hyperf\ModelCache\Query\Store\ForgetResult;
use Hyperf\ModelCache\Query\Store\ForgetTarget;
use Hyperf\ModelCache\Query\Store\LoadDecision;
use Hyperf\ModelCache\Query\Store\LoadPermit;
use Hyperf\ModelCache\Query\Store\PublishResult;
use Hyperf\ModelCache\Query\Store\QueryTarget;
use Hyperf\ModelCache\Query\Store\StoredSnapshot;
use Random\RandomException;
use RuntimeException;

/**
 * Single-process protocol fixture. No operation yields between validation and commit.
 * 毫秒时钟由测试推进。payload 为 null 表示预留，负缓存也必须有编码后的字节串。
 * @phpstan-type Entry array{verification:string,token:string,names:array<string,string>,tags:array<string,string>,payload:?string,expires:int}
 * @prompt 与生产协议对照预留、失效和发布顺序，区分提交前后错误。
 */
final class MemoryQueryStore implements AtomicQueryCacheStore
{
    public int $now = 0;
    public array $calls = [];
    public array $fail = [];
    public ?PublishResult $outcome = null;
    public ?LoadPermit $last = null;
    public bool $corrupt = false;
    public ?\Closure $afterCommit = null;
    /** @var (Closure():void)|null 模拟新许可已生效、预留响应尚未送达的窗口 */
    public ?\Closure $afterReserve = null;
    /** @var array<string,array<string,Entry>> 按范围和指纹隔离的预留或已发布结果 */
    private array $entries = [];
    private array $versions = [];

    /**
     * 在无协程切换的内存操作中模拟原子预留与补登记。
     * @param QueryTarget $target 查询和关联约束
     * @param bool $refresh 是否替换当前结果
     * @param int $leaseMs 预留寿命，单位毫秒
     * @return LoadDecision 读取结果或加载状态
     * @throws QueryCacheKeyConflictException 有效名称冲突
     * @throws QueryCacheInvalidArgumentException 关联数量超限
     * @throws QueryCacheStorageException 模拟存储故障、身份不符或容量不足
     * @throws QueryCacheSerializationException 补登记候选不可读
     * @throws RandomException 无法生成隔离标识或加载令牌
     * @prompt 名称冲突必须在修改任何关联前拒绝；新登记要复核已验证的载荷代次。
     */
    public function acquire(QueryTarget $target, bool $refresh, int $leaseMs): LoadDecision
    {
        $this->call(__FUNCTION__);
        $scope = $target->scope;
        $id = $target->fingerprint;
        $this->expire($scope);
        // 只在目标隔离范围中查找名称，首次访问该范围时视为空集合。
        foreach ($this->entries[$scope] ?? [] as $item) {
            // 有效名称属于其他查询时在任何写入前拒绝，避免冲突改变旧关联。
            if (
                // 匿名查询无需检查名称冲突。
                $target->name !== null
                // 同一范围内仅已绑定该名称的记录影响归属。
                && isset($item['names'][$target->name])
                // 查询摘要不同才拒绝，重复登记应当幂等。
                && $item['verification'] !== $target->verification
            ) {
                throw new QueryCacheKeyConflictException('Conflicting alias.');
            }
        }
        // 按范围与指纹同时定位记录，缺项才能走新预留流程。
        $current = $this->entries[$scope][$id] ?? null;
        // 同一定位指纹仍需核对查询摘要，防止异查询误用当前载荷。
        if (
            // 仅存在当前条目时才有可核对的身份。
            $current
            // 短指纹相同而验证摘要不同不能算命中。
            && $current['verification'] !== $target->verification
        ) {
            throw new QueryCacheStorageException('acquire', 'identity');
        }
        // 普通读遇到尚未发布的预留应报告忙，显式刷新才有机会接管。
        if (
            // 普通读应等待持有者，刷新允许接管。
            ! $refresh
            // 没有记录时可以直接申请许可。
            && $current
            // 空载荷代表尚未发布，区别于已编码的空结果。
            && $current['payload'] === null
        ) {
            return LoadDecision::busy();
        }
        // 已有条目保留原名称列表，首次登记从空映射开始。
        $names = $current['names'] ?? [];
        // 只有显式指定新分组的刷新才替换旧组，普通命中补登记和无标签刷新均继承。
        $tags = $refresh
            // 非空分组才表示替换，避免匿名刷新意外脱离原分组。
            && $target->tags ? [] : ($current['tags'] ?? []);
        // 匿名请求只按指纹读取，不能隐式创建一个共享的空名称。
        if ($target->name !== null) {
            // 首次绑定才生成代次，重复登记不能使已有许可失效。
            $names[$target->name] ??= bin2hex(random_bytes(16));
        }
        foreach ($target->tags as $tag) {
            // 同范围内相同标签共享版本，失效后首次登记才创建新代，避免复活旧成员。
            $tags[$tag] = $this->versions[$scope][$tag] ?? bin2hex(random_bytes(16));
        }
        // 在保存关联之前检查合并后的总数，超限时不修改已有版本。
        if (
            // 合并后的名称集合不能突破别名上限。
            count($names) > $target->maxAliases
            // 标签有独立配额，任一超限都拒绝整次登记。
            || count($tags) > $target->maxTags
        ) {
            // 两类配额分别报告，调用方可据此缩减名称或标签。
            throw new QueryCacheInvalidArgumentException(count($names) > $target->maxAliases ? 'Exceeded max_aliases.' : 'Exceeded max_tags.');
        }
        // 补登记仍须连同原载荷核算容量，防止热读绕过单条字节限制。
        if (
            // 刷新会产生新载荷，留到发布时核算。
            ! $refresh
            // 只有已有快照才需要核算补登记成本。
            && $current
            // 旧载荷和合并后的关联共同占用单条预算。
            && strlen($current['payload']) + strlen(serialize([$names, $tags])) > $target->maxBytes
        ) {
            throw new QueryCacheStorageException('acquire', 'metadata_capacity');
        }
        // 只有稳定命中才复用原载荷，刷新必须保留重新加载流程。
        if (
            // 刷新必须换发许可，不能复用旧结果。
            ! $refresh
            // 找到已有记录时才可按命中补充关联。
            && $current
        ) {
            // 故障注入必须发生在版本和名称写入之前，校验失败时保留旧状态。
            $payload = $this->corrupt ? 'broken' : $current['payload'];
            // 仅新增关联时执行登记校验，避免损坏的旧快照占用新名称。
            if (
                // 新增名称需要先验证候选载荷。
                $names !== $current['names']
                // 只追加标签也会修改元数据，同样需要验证。
                || $tags !== $current['tags']
            ) {
                $target->validateRegistration($payload);
            }
        }
        foreach ($tags as $tag => $version) {
            // 所有预检通过后才提交本范围的版本映射，使同标签的其他查询能复用版本。
            $this->versions[$scope][$tag] = $version;
        }
        // 已取得可用载荷时合并关联并返回命中，不再分配新的加载许可。
        if (isset($payload)) {
            // 左侧新关联优先，原载荷和截止时间继续沿用，补登记不能续期。
            $this->entries[$scope][$id] = compact('names', 'tags') + $current;
            // 返回剩余时间与关联键列表，避免将模拟时钟的绝对值传给请求层。
            return LoadDecision::hit(new StoredSnapshot($payload,
                $current['expires'] - $this->now, array_keys($names), array_keys($tags)));
        }
        // 每次新预留都要更换令牌，使旧加载者无法覆盖刷新结果。
        $token = bin2hex(random_bytes(16));
        // 预留只保存关联及租期，空载荷表示正在加载，和已发布的空查询结果区分。
        $this->entries[$scope][$id] = compact('names', 'tags', 'token') + [
            'verification' => $target->verification, 'payload' => null, 'expires' => $this->now + $leaseMs,
        ];
        // 暂停期间其他调用可能取得下一代许可，当前响应仍须携带本次令牌。
        $permit = $this->last = new LoadPermit($target, $token, $names, $tags, $leaseMs);
        $this->afterReserve?->__invoke();
        return LoadDecision::load($permit);
    }

    /**
     * 模拟条件发布；允许在写入完成、调用者尚未收到结果时注入故障。
     * @param LoadPermit $permit 预留时取得的令牌与关联版本
     * @param string $payload 编码后的查询结果
     * @param int $ttlSeconds 从当前模拟时刻开始计算的有效秒数
     * @return PublishResult 实际判定或用例指定的拒绝原因
     * @throws RuntimeException 模拟提交前或提交后的存储故障
     * @prompt SQL 返回时许可可能已过期，只有令牌、名称和标签版本都匹配才允许发布。
     */
    public function publish(LoadPermit $permit, string $payload, int $ttlSeconds): PublishResult
    {
        $this->call(__FUNCTION__);
        // 故障注入只覆盖指定的拒绝结果，正常发布仍需通过真实的版本与容量检查。
        if (
            // 未指定模拟结果时执行正常的发布检查。
            $this->outcome
            // 成功不能由故障注入直接伪造，仍需通过所有权校验。
            && $this->outcome !== PublishResult::Published
        ) {
            return $this->outcome;
        }
        $target = $permit->target;
        $scope = $target->scope;
        $id = $target->fingerprint;
        // 发布时重新读取范围内当前代次，不能使用回源前保留的条目引用。
        $current = $this->entries[$scope][$id] ?? null;
        // 即使原指纹已被删除也要检查同范围内是否发生名称改绑。
        foreach ($this->entries[$scope] ?? [] as $item) {
            // 先判断名称是否被其他查询接管，避免把必须上报的冲突误判为普通许可过期。
            if (
                // 同一查询换代由后续令牌检查处理。
                $item['verification'] !== $target->verification
                // 失效条目已经释放名称，不构成冲突。
                && $this->valid($scope, $item)
                // 只有其他有效查询占用了本次许可的名称才报告冲突。
                && array_intersect_key($permit->bindings, $item['names'])
            ) {
                return PublishResult::KeyConflict;
            }
        }
        // 同一名称重新绑定后代次可能变化，不能仅凭名称相同接受旧许可。
        if (
            // 占位消失交给后续许可检查处理。
            $current
            // 任一名称缺失或代次变化都使原绑定失效。
            && array_diff_assoc($permit->bindings, $current['names'])
        ) {
            return PublishResult::BindingChanged;
        }
        // 任一标签版本变化或消失都使旧许可失效，避免组删除后回填。
        if (array_diff_assoc($permit->tagVersions, $this->versions[$scope] ?? [])) {
            return PublishResult::TagInvalidated;
        }
        // 占位已移除、令牌改变或已有结果时均不得再次提交旧载荷。
        if (
            // 已经删除的占位不能被旧加载者恢复。
            ! $current
            // 令牌不同表示已有后继持有者。
            || $current['token'] !== $permit->token
            // 已发布载荷不能由同一许可再次覆盖。
            || $current['payload'] !== null
        ) {
            return PublishResult::Superseded;
        }
        // 租期届满后即使尚无接管者也不能继续发布。
        if ($current['expires'] <= $this->now) {
            return PublishResult::LeaseExpired;
        }
        // 将载荷和序列化关联一并计费，模拟后端对元数据增长的限制。
        if (strlen($payload) + strlen(serialize([$current['names'], $current['tags']])) > $target->maxBytes) {
            return PublishResult::CapacityExceeded;
        }
        // 以发布时刻加上秒转毫秒的寿命覆盖旧租期，同时保留原名称与标签代次。
        $this->entries[$scope][$id] = ['payload' => $payload, 'expires' => $this->now + $ttlSeconds * 1000] + $current;
        // 此后即使调用者收到异常，已发布的结果也必须经得起 finally 中的 release。
        $this->call('after_commit');
        $this->afterCommit?->__invoke();
        return PublishResult::Published;
    }

    /**
     * 清理未发布的预留，不影响接管者和已提交的条目。
     * @param LoadPermit $permit 原加载者的许可
     * @return void
     * @throws RuntimeException 用例指定清理失败
     * @prompt 后继加载者可能复用指纹，释放必须检查原令牌且允许重复清理。
     */
    public function release(LoadPermit $permit): void
    {
        $this->call(__FUNCTION__);
        $scope = $permit->target->scope;
        $id = $permit->target->fingerprint;
        // 清理时按许可范围重新定位，允许目标已因删除或过期消失。
        $item = $this->entries[$scope][$id] ?? null;
        // 提交后令牌可能仍相同，必须同时确认载荷尚未写入。
        if (
            // 允许重复释放已经消失的占位。
            $item
            // 只有当前代次的持有者能执行清理。
            && $item['token'] === $permit->token
            // 已发布的结果必须保留，即使发布回复丢失。
            && $item['payload'] === null
        ) {
            // 仅移除已确认属于本次未发布许可的占位，其他范围的相同指纹不受影响。
            unset($this->entries[$scope][$id]);
        }
    }

    /**
     * 模拟组失效或精确删除。
     * @param ForgetTarget $target 查询标识与标签条件
     * @return ForgetResult 区分组失效、已删除、不存在和条件不匹配
     * @throws RuntimeException 用例指定删除失败
     * @throws RandomException 无法生成隔离标识或加载令牌
     * @prompt 标签单独使用时按并集失效，与名称合用时仅过滤该名称对应的目标。
     */
    public function forget(ForgetTarget $target): ForgetResult
    {
        $this->call(__FUNCTION__);
        $scope = $target->scope;
        $this->expire($scope);
        // 纯标签请求推进版本；带精确目标时标签仅作过滤，不能波及同组其他查询。
        if (
            // 指纹删除只影响单条快照。
            $target->fingerprint === null
            // 名称也缺省时才推进整组版本。
            && $target->name === null
        ) {
            foreach ($target->tags as $tag) {
                // 逐个推进本范围内目标标签的版本，让命中任一标签的旧成员失效。
                $this->versions[$scope][$tag] = bin2hex(random_bytes(16));
            }
            return ForgetResult::tagsInvalidated();
        }
        // 只在指定范围内寻找精确目标，空范围自然返回不存在。
        foreach ($this->entries[$scope] ?? [] as $id => $item) {
            // 指纹和名称是两种定位入口，均不匹配时不得因标签相同而误删。
            if (
                // 指纹直接匹配即可定位，无需再检查名称。
                $target->fingerprint !== $id
                // 别名也无法定位时继续查找其他条目。
                && ! isset($item['names'][$target->name])
            ) {
                continue;
            }
            // 精确定位后才应用标签并集过滤，未匹配时保留原条目及其他分组。
            if (
                // 未指定标签时直接处理精确目标。
                $target->tags
                // 任一交集都满足过滤，只有完全不相交才保留目标。
                && ! array_intersect($target->tags, array_keys($item['tags']))
            ) {
                return ForgetResult::mismatch();
            }
            // 过滤通过后移除整个指纹记录，其别名随之消失，其他成员的标签版本保持不变。
            unset($this->entries[$scope][$id]);
            return ForgetResult::deleted($id);
        }
        return ForgetResult::absent();
    }

    /**
     * 在检查名称占用前回收过期或被删组的条目。
     * @param string $scope 本次操作所属范围
     * @return void
     * @prompt 与生产协议对照预留、失效和发布顺序，区分提交前后错误。
     */
    private function expire(string $scope): void
    {
        // 每次只清理当前范围，未初始化范围不创建空索引。
        foreach ($this->entries[$scope] ?? [] as $id => $item) {
            // 过期和标签失效都使名称不再占用，下一次获取许可前先回收。
            if (! $this->valid($scope, $item)) {
                // 按范围和指纹一起移除无效项，避免影响其他范围的同名记录。
                unset($this->entries[$scope][$id]);
            }
        }
    }

    /**
     * 判断当前时刻能否继续使用条目或预留。
     * @param string $scope 查询所属的标签版本空间
     * @param Entry $item 待验证的条目
     * @return bool 未到期且所有标签版本仍一致时为真
     * @prompt 与生产协议对照预留、失效和发布顺序，区分提交前后错误。
     */
    private function valid(string $scope, array $item): bool
    {
        // 先排除过期条目，再逐个比对标签及其代次，缺少任一版本也不能命中。
        return $item['expires'] > $this->now
            // 尚未过期也可能已被组删除，逐个核对本范围中的标签版本。
            && ! array_diff_assoc($item['tags'], $this->versions[$scope] ?? []);
    }

    /**
     * 先记录调用，再按用例要求模拟含敏感信息的后端异常。
     * @param string $stage 操作名或提交后检查点
     * @return void
     * @throws RuntimeException 命中预置故障阶段
     * @prompt 与生产协议对照预留、失效和发布顺序，区分提交前后错误。
     */
    private function call(string $stage): void
    {
        $this->calls[] = $stage;
        // 仅在测试指定的存储阶段注入失败，使读、发布和清理故障可独立复现。
        if (in_array($stage, $this->fail, true)) {
            throw new \RuntimeException('Sensitive adapter detail');
        }
    }
}
