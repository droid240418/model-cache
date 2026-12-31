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

namespace HyperfTest\ModelCache\Stub;

/**
 * 用隐藏属性验证模型缓存和对外序列化的区别。
 * @prompt 隐藏字段仍可能是完整水合必需的属性。
 */
class UserHiddenModel extends UserModel
{
    protected array $hidden = ['created_at', 'updated_at'];
}
