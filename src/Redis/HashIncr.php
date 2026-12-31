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
 * 在 Redis 内检查目标 Hash 后执行数值字段增量。
 * @prompt 主键缓存不存在时不能通过递增创建局部实体。
 */
class HashIncr implements OperatorInterface
{
    /**
     * 取得由当前操作器解释返回值的 Lua 源码。
     * @return string 传给 Redis 的脚本文本
     * @prompt 脚本与响应解析成对维护，用空响应和正常结果分别验证字段及类型。
     */
    public function getScript(): string
    {
        return <<<'LUA'
    if(redis.call('type', KEYS[1]).ok == 'hash') then
        return redis.call('HINCRBYFLOAT', KEYS[1], ARGV[1], ARGV[2]);
    end
    return false;
LUA;
    }

    /**
     * 将 Lua 返回值还原为当前操作的结果。
     * @param mixed $data 处理器返回的原始字段或标记
     * @return mixed 按操作器协议解析的数据
     * @prompt 脚本与响应解析成对维护，用空响应和正常结果分别验证字段及类型。
     */
    public function parseResponse($data)
    {
        return $data;
    }
}
