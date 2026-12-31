<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Exception;

/**
 * 用固定操作名和阶段标识报告存储错误，避免泄露查询及连接参数。
 * @prompt 响应丢失时提交结果未知，错误信息不得包含业务键或载荷。
 */
final class QueryCacheStorageException extends QueryCacheException
{
    /**
     * 保留故障阶段供协调器区分明确拒绝与结果未知。
     * @param string $operation 失败的存储操作名
     * @param string $stage 操作内的失败阶段，例如 metadata_capacity
     * @return void
     * @prompt 操作与阶段用于区分预留、发布和清理失败，消息中不要嵌入适配器原始响应。
     */
    public function __construct(public readonly string $operation, public readonly string $stage)
    {
        parent::__construct("Query cache {$operation} failed at {$stage}.");
    }
}
