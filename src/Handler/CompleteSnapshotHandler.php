<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Handler;

/**
 * 标记支持完整替换并保留标量类型和空值的主键处理器。
 * Opt-in guarantee: atomic whole-value replacement and scalar/null round trips.
 * @prompt 部分字段合并会残留旧列，只有满足整行替换契约的实现才能声明此能力。
 */
interface CompleteSnapshotHandler extends HandlerInterface
{
}
