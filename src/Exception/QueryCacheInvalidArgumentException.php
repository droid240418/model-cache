<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Exception;

/**
 * 表示查询缓存调用参数或关联数量违反约定。
 * @prompt 无效删除目标必须在操作存储前拒绝，避免扩大失效范围。
 */
final class QueryCacheInvalidArgumentException extends \InvalidArgumentException
{
}
