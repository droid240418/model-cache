<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Support;

use Hyperf\Database\Model\Collection;
use Hyperf\Database\Model\Model;

/**
 * 用于区分模型工厂创建的集合和默认模型集合。
 * @template T of Model
 * @extends Collection<array-key, T>
 * @prompt 冷热读取都应经过模型集合工厂。
 */
final class ProbeCollection extends Collection
{
}
