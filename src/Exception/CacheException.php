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
 * 表示传统模型缓存处理器无法满足操作契约。
 * @prompt 区分禁止的操作和正常未命中，不能把失败当成空实体。
 */
class CacheException extends RuntimeException
{
}
