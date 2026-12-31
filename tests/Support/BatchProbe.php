<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Support;

use Hyperf\ModelCache\Builder;

/**
 * 在批量写入路径观察内部主键探测是否误用查询快照。
 * @prompt 主键探测不得误用查询结果缓存。
 */
final class BatchProbe extends Builder
{
    use ProbesTerminals;
}
