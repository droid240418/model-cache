<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Handler;

use DateInterval;
use Hyperf\Contract\Arrayable;
use InvalidArgumentException;
use RedisException;

/**
 * 以带格式标识的 Redis Hash 存放完整、可还原类型的实体快照。
 * Redis Hash snapshot format; legacy hashes are treated as cold misses, never guessed.
 * @prompt 旧 Hash 缺少类型信息，无法确认格式时按未命中处理。
 */
class SnapshotRedisHandler extends RedisHandler implements CompleteSnapshotHandler
{
    private const FORMAT = '__mc_snapshot_v1';
    /**
     * 读取一条主键缓存并按处理器格式还原。
     * @param string $key 单条缓存键
     * @param mixed $default 键不存在时的默认值
     * @return mixed 命中时的属性或缺失标记，未命中返回调用方默认值
     * @throws RedisException Redis 命令执行失败或连接中断
     * @prompt 分开验证物理键不存在、已知缺失和正常属性，不能用空值判断合并三种状态。
     */
    public function get($key, $default = null): mixed
    {
        $data = $this->redis->hGetAll($key);
        // 未标记版本的旧 Hash 不能按快照协议解码，返回默认值触发回源。
        if (($data[self::FORMAT] ?? null) !== '1') {
            return $default;
        }
        unset($data[self::FORMAT]);
        foreach ($data as &$value) {
            $encoded = $value;
            $value = @unserialize($encoded, ['allowed_classes' => false]);
            // 合法布尔假也会解出 false，只有其标准编码可接受；损坏或非标量字段使整条快照失效。
            if (
                // 反序列化返回 false 可能是解码失败。
                ($value === false
                    // 合法布尔假有确定编码，不能把它误报为损坏。
                    && $encoded !== 'b:0;')
                // 完整快照只接受数据库原始标量。
                || (! is_scalar($value)
                    // 允许 SQL NULL 保持原类型，拒绝其他复合值。
                    && $value !== null)
            ) {
                return $default;
            }
        }
        return $data;
    }
    /**
     * 写入一条主键缓存并应用指定寿命。
     * @param string $key 单条缓存键
     * @param mixed $value 要写入的实体属性或缺失标记
     * @param int|DateInterval|null $ttl 寿命秒数或时间间隔，省略时由处理器决定
     * @return bool 后端确认写入时为真
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws InvalidArgumentException 快照不是数组、包含非标量值或使用保留字段
     * @prompt Hash 覆盖字段无法移除旧列；整键替换及设置期限必须在同一脚本完成。
     */
    public function set($key, $value, $ttl = null): bool
    {
        // 将可转换对象先展开为字段映射，其余值保留原类型供下方严格校验。
        $data = $value instanceof Arrayable ? $value->toArray() : $value;
        // 快照按字段逐一编码，拒绝无法提供字段名的输入，避免先删旧键再失败。
        if (! is_array($data)) {
            throw new \InvalidArgumentException('Snapshot must be an attribute array.');
        }
        // 脚本首参以零表示不设置期限，随后写入版本对，让空快照也有可识别的物理标记。
        $args = [$key, $ttl === null ? 0 : max(0, $this->secondsUntil($ttl)), self::FORMAT, '1'];
        foreach ($data as $field => $item) {
            // 只允许能无损还原的原始标量和 null，写入前排除复合值。
            if (
                // 非标量通常无法按数据库原值还原。
                ! is_scalar($item)
                // 空字段是合法数据，不应因其不是标量而拒绝整行。
                && $item !== null
            ) {
                throw new \InvalidArgumentException('Snapshot values must be scalar/null.');
            }
            // 业务列若覆盖版本标记会让整行不可读，必须在执行替换脚本前拒绝。
            if ((string) $field === self::FORMAT) {
                throw new \InvalidArgumentException('Reserved snapshot field.');
            }
            $args[] = (string) $field;
            $args[] = serialize($item);
        }
        // 同一脚本内先清旧列再写完整快照，只有正寿命才设置过期，避免读到替换中间态。
        $script = "redis.call('DEL', KEYS[1]); for i=2,#ARGV,2 do redis.call('HSET',KEYS[1],ARGV[i],ARGV[i+1]); end; if tonumber(ARGV[1])>0 then redis.call('EXPIRE',KEYS[1],ARGV[1]); end; return 1";
        return (bool) $this->redis->eval($script, $args, 1);
    }
    /**
     * 批量读取主键缓存并按处理器协议解码。
     * @param iterable $keys 本次操作的缓存键集合
     * @param mixed $default 键不存在时的默认值
     * @return iterable 处理器返回的批量结果
     * @throws RedisException Redis 命令执行失败或连接中断
     * @prompt 批量响应不一定保留每个未命中的位置，核对缺失标记和主键映射。
     */
    public function getMultiple($keys, $default = null): iterable
    {
        $result = [];
        foreach ($keys as $key) {
            $result[] = $this->get($key, $default);
        }
        return $result;
    }
    /**
     * 执行字段增量或使无法原地修改的记录失效。
     * @param string $key 单条缓存键
     * @param string $column 目标字段名
     * @param int|float $amount 数值变化量，允许负数
     * @return bool 更新或失效成功时为真
     * @throws RedisException Redis 命令执行失败或连接中断
     * @prompt 比较 Hash 数值更新与整条快照失效两条路径，未命中时不能合成部分行。
     */
    public function incr($key, $column, $amount): bool
    {
        return $this->delete($key);
    }
}
