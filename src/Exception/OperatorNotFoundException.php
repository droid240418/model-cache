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

namespace Hyperf\ModelCache\Exception;

use RuntimeException;

/**
 * 表示 Lua 操作名称没有对应的有效操作器。
 * @prompt 注册错误应在执行脚本前暴露，防止误用其他操作器解析结果。
 */
class OperatorNotFoundException extends RuntimeException
{
}
