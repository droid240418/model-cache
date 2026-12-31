<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Exception;

/**
 * 报告有效名称已指向不同查询身份的冲突。
 * @prompt 冲突不能覆盖原名称、标签、快照或撤销合法加载者。
 */
final class QueryCacheKeyConflictException extends QueryCacheException
{
}
