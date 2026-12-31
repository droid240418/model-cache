<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Exception;

/**
 * 表示查询缓存的配置或后端能力不符合启用要求。
 * @prompt 启动失败需要修正部署配置，不能按普通冷读继续写入。
 */
final class QueryCacheConfigurationException extends QueryCacheException
{
}
