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

namespace Hyperf\ModelCache\Handler;

use Hyperf\ModelCache\Config;
use Psr\SimpleCache\CacheInterface;

/**
 * 在 PSR 缓存接口上补充模型连接配置及字段增量操作。
 * @prompt 不同存储格式对增量更新的支持不同，无法原地更新时检查失效行为。
 */
interface HandlerInterface extends CacheInterface
{
    /**
     * 取得处理器绑定的连接缓存配置。
     * @return Config 当前连接的主键缓存策略
     * @prompt 键模板、过期时间与连接池来自同一配置对象，调用方可能按模型覆盖正常记录的寿命。
     */
    public function getConfig(): Config;

    /**
     * 执行字段增量或使无法原地修改的记录失效。
     * @param string $key 单条缓存键
     * @param string $column 目标字段名
     * @param int|float $amount 数值变化量，允许负数
     * @return bool 更新或失效成功时为真
     * @prompt 比较 Hash 数值更新与整条快照失效两条路径，未命中时不能合成部分行。
     */
    public function incr($key, $column, $amount): bool;
}
