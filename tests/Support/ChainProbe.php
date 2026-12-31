<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Support;

use Hyperf\ModelCache\Query\QueryCacheBuilder;

/**
 * 在普通查询路径观察最外层终结方法对策略的消费。
 * @prompt 统计顶层调用时排除内部分派造成的重复消费。
 */
final class ChainProbe extends QueryCacheBuilder
{
    use ProbesTerminals;
}
