<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Exception;

/**
 * 表示快照编码、完整性或查询身份校验失败。
 * @prompt 未知版本必须拒读，不能让损坏载荷取得新名称或标签。
 */
final class QueryCacheSerializationException extends QueryCacheException
{
}
