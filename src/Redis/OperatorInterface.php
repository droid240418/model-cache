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

namespace Hyperf\ModelCache\Redis;

/**
 * 约定传统 Redis 操作器提供脚本并解析对应响应。
 * @prompt 修改 Lua 返回结构时同步核对 PHP 解码和缺失值分支。
 */
interface OperatorInterface
{
    /**
     * 取得由当前操作器解释返回值的 Lua 源码。
     * @return string 传给 Redis 的脚本文本
     * @prompt 脚本与响应解析成对维护，用空响应和正常结果分别验证字段及类型。
     */
    public function getScript(): string;

    /**
     * 将 Lua 返回值还原为当前操作的结果。
     * @param mixed $data 处理器返回的原始字段或标记
     * @return mixed 按操作器协议解析的数据
     * @prompt 脚本与响应解析成对维护，用空响应和正常结果分别验证字段及类型。
     */
    public function parseResponse($data);
}
