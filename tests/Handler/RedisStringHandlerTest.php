<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace HyperfTest\ModelCache\Handler;

use Hyperf\ModelCache\Handler\RedisStringHandler;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * 复用主键处理器契约测试验证字符串格式。
 * @internal
 * @coversNothing
 * @prompt 字符串处理器没有 Hash 专用缺失标记接口。
 */
#[CoversNothing]
class RedisStringHandlerTest extends RedisHandlerTest
{
    protected $handler = RedisStringHandler::class;
}
