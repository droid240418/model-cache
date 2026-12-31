<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query\Store;

use Hyperf\ModelCache\Exception\QueryCacheInvalidArgumentException;
use Hyperf\ModelCache\Exception\QueryCacheKeyConflictException;
use Hyperf\ModelCache\Exception\QueryCacheSerializationException;
use Hyperf\ModelCache\Exception\QueryCacheStorageException;

/**
 * 原子后端负责名称唯一性、标签版本和条件发布。禁止提供绕过许可的无条件写入路径。
 * 竞争结果与存储故障分开报告，不能将提交结果未知表示为成功或未命中。
 * @prompt 删除或改绑后旧令牌必须失效，禁止无条件回填。
 */
interface AtomicQueryCacheStore
{
    /**
     * 在回源前判断名称归属、已有标签和容量。补登记须先通过 QueryTarget::validateRegistration()，
     * 再原子复核同一代次、合并关联并保留原期限。刷新时以新许可接管有效关联。
     * @param QueryTarget $target 目标查询、关联及容量上限
     * @param bool $refresh 是否令旧快照和旧许可失效
     * @param int $leaseMs 加载许可的有效毫秒数
     * @return LoadDecision 命中、已预留或需要在等待期限内重试
     * @throws QueryCacheKeyConflictException 名称属于另一个有效指纹
     * @throws QueryCacheInvalidArgumentException 合并后的名称或标签过多
     * @throws QueryCacheSerializationException 补登记候选无法解码
     * @throws QueryCacheStorageException 无法可靠判断状态或元数据超过容量
     * @prompt 名称冲突必须在修改任何关联前拒绝；新登记要复核已验证的载荷代次。
     */
    public function acquire(QueryTarget $target, bool $refresh, int $leaseMs): LoadDecision;

    /**
     * 仅在令牌、绑定和标签版本仍有效时提交载荷并结束加载。
     * @param LoadPermit $permit 本次回源前取得的独占许可
     * @param string $payload 版本化的完整查询快照
     * @param int $ttlSeconds 发布成功后快照的寿命，单位秒
     * @return PublishResult 原子操作确认的结果，只有 Published 可提升至请求层
     * @throws QueryCacheStorageException 操作失败或无法确认提交结果
     * @prompt SQL 返回时许可可能已过期，只有令牌、名称和标签版本都匹配才允许发布。
     */
    public function publish(LoadPermit $permit, string $payload, int $ttlSeconds): PublishResult;

    /**
     * 幂等释放仍由本次加载持有的预留，保留已发布的快照和后继加载者的许可。
     * @param LoadPermit $permit 需要回收的旧许可
     * @return void
     * @throws QueryCacheStorageException 无法确认清理结果
     * @prompt 后继加载者可能复用指纹，释放必须检查原令牌且允许重复清理。
     */
    public function release(LoadPermit $permit): void;

    /**
     * 在同一原子操作内校验标签条件并撤销快照和在途发布权。
     * @param ForgetTarget $target 按名称、指纹或标签并集选择的目标
     * @return ForgetResult 精确删除返回实际指纹，条件不符时保留原状态
     * @throws QueryCacheStorageException 删除失败或结果未知
     * @prompt 标签单独使用时按并集失效，与名称合用时仅过滤该名称对应的目标。
     */
    public function forget(ForgetTarget $target): ForgetResult;
}
