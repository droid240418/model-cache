<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query\Store;

/**
 * 单次加载的发布凭据，不能跨刷新复用，也不能用旧凭据释放后继预留。
 * @prompt 租期结束后其他调用可能接管，旧许可不能释放或覆盖后继结果。
 */
final readonly class LoadPermit
{
    /**
     * 固定取得加载权时的关联版本，供提交时与当前后端状态比较。
     * @param QueryTarget $target 预留对应的查询身份
     * @param string $token 本次预留的唯一令牌
     * @param array<string,string> $bindings 名称摘要到绑定代次的映射
     * @param array<string,string> $tagVersions 标签摘要到组版本的映射
     * @param int $leaseMs 预留时申请的租期（毫秒），不代表结果寿命
     * @return void
     * @prompt 发布和释放都要携带本次预留的令牌，不能在回源结束后重新读取最新令牌代替。
     */
    public function __construct(
        public QueryTarget $target,
        public string $token,
        public array $bindings,
        public array $tagVersions,
        public int $leaseMs,
    ) {
    }
}
