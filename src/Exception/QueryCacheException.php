<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Exception;

/**
 * 归类显式查询缓存的运行失败，便于调用方区分缓存和业务错误。
 * @prompt 保持各子类可单独捕获，数据库异常沿原生路径传播。
 */
class QueryCacheException extends CacheException
{
}
