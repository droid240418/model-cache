<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query\Store;

/**
 * 后端命中的原始快照；查询校验摘要在载荷内，关联列表不含发布凭据。
 * @prompt 提升到请求层时扣除往返时间，命中不得延长原始寿命。
 */
final readonly class StoredSnapshot
{
    /**
     * 返回读取时有效的完整关联，供请求层同步本地索引。
     * @param string $payload 尚未水合的版本化快照，空结果也有完整编码
     * @param int $remainingMs 后端读取时距过期的毫秒数
     * @param list<string> $names 当前绑定的全部名称摘要
     * @param list<string> $tags 当前生效的全部标签摘要
     * @return void
     * @prompt 后端返回的关联可能多于本次请求，提升副本时保留完整集合以支持后续条件删除。
     */
    public function __construct(
        public string $payload,
        public int $remainingMs,
        public array $names = [],
        public array $tags = [],
    ) {
    }
}
