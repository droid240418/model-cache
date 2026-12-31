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
 * 提供批量读取 Redis Hash 的脚本及扁平字段对解码。
 * @prompt 区分无记录的空响应和携带缺失标记的 Hash。
 */
class HashGetMultiple implements OperatorInterface
{
    /**
     * 取得由当前操作器解释返回值的 Lua 源码。
     * @return string 传给 Redis 的脚本文本
     * @prompt 脚本与响应解析成对维护，用空响应和正常结果分别验证字段及类型。
     */
    public function getScript(): string
    {
        return <<<'LUA'
    local values = {}; 
    for i,v in ipairs(KEYS) do 
        if(redis.call('type',v).ok == 'hash') then
            values[#values+1] = redis.call('hgetall',v);
        end
    end
    return values;
LUA;
    }

    /**
     * 将 Lua 返回值还原为当前操作的结果。
     * @param mixed $data 处理器返回的原始字段或标记
     * @return list<array> 由交替的字段名和值组成的属性映射列表，空响应不占位置
     * @prompt 脚本与响应解析成对维护，用空响应和正常结果分别验证字段及类型。
     */
    public function parseResponse($data)
    {
        $result = [];
        // 无响应项时返回空结果，未命中的主键留给管理器统一回源。
        foreach ($data ?? [] as $item) {
            // 仅非空数组包含可配对的字段和值，跳过缺键占位以免生成空模型。
            if (
                // 空响应代表缺键，不应生成空模型。
                ! empty($item)
                // 仅数组可逐对提取字段及对应值。
                && is_array($item)
            ) {
                $temp = [];
                $count = count($item);
                for ($i = 0; $i < $count; ++$i) {
                    // 每次依次消费字段名和紧随的值，内部递增与循环步进共同跨过一对元素。
                    $temp[$item[$i]] = $item[++$i];
                }

                $result[] = $temp;
            }
        }

        return $result;
    }
}
