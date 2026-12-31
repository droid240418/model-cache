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

use DateInterval;
use Hyperf\ModelCache\Config;
use Hyperf\ModelCache\Handler\HandlerInterface;

/**
 * 为空读取和模拟成功写入提供无存储的处理器替身。
 * @prompt 保持无外部副作用，测试应独立观察调用行为。
 */
class NonHandler implements HandlerInterface
{
    public $config;

    /**
     * 记录模拟处理器对外提供的配置。
     * @param Config $config 当前连接的缓存策略
     * @return void
     * @prompt 保持无外部副作用，测试应独立观察调用行为。
     */
    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /**
     * 模拟单键未命中。
     * @param string $key 单条缓存键
     * @param mixed $default 键不存在时的默认值
     * @return null 固定返回 null
     * @prompt 保持无外部副作用，测试应独立观察调用行为。
     */
    public function get($key, $default = null): mixed
    {
        return null;
    }

    /**
     * 模拟 set 成功，不访问实际存储。
     * @param string $key 单条缓存键
     * @param mixed $value 要写入的实体属性或缺失标记
     * @param int|DateInterval|null $ttl 寿命秒数或时间间隔，省略时由处理器决定
     * @return bool 固定为真
     * @prompt 保持无外部副作用，测试应独立观察调用行为。
     */
    public function set($key, $value, $ttl = null): bool
    {
        return true;
    }

    /**
     * 模拟 delete 成功，不访问实际存储。
     * @param string $key 单条缓存键
     * @return bool 固定为真
     * @prompt 保持无外部副作用，测试应独立观察调用行为。
     */
    public function delete($key): bool
    {
        return true;
    }

    /**
     * 模拟 clear 成功，不访问实际存储。
     * @return bool 固定为真
     * @prompt 保持无外部副作用，测试应独立观察调用行为。
     */
    public function clear(): bool
    {
        return true;
    }

    /**
     * 模拟整批未命中。
     * @param iterable $keys 本次操作的缓存键集合
     * @param mixed $default 键不存在时的默认值
     * @return iterable 固定为空数组
     * @prompt 批量响应不一定保留每个未命中的位置，核对缺失标记和主键映射。
     */
    public function getMultiple($keys, $default = null): iterable
    {
        return [];
    }

    /**
     * 模拟 setMultiple 成功，不访问实际存储。
     * @param iterable $values 字段及其新值
     * @param int|DateInterval|null $ttl 寿命秒数或时间间隔，省略时由处理器决定
     * @return bool 固定为真
     * @prompt 各记录的寿命及缺失表示可能不同，保留现有拒绝批量写入的契约。
     */
    public function setMultiple($values, $ttl = null): bool
    {
        return true;
    }

    /**
     * 模拟 deleteMultiple 成功，不访问实际存储。
     * @param iterable $keys 本次操作的缓存键集合
     * @return bool 固定为真
     * @prompt Redis DEL 返回删除数量，目标已不存在时可能返回零，上层需区分幂等语义。
     */
    public function deleteMultiple($keys): bool
    {
        return true;
    }

    /**
     * 模拟 has 成功，不访问实际存储。
     * @param string $key 单条缓存键
     * @return bool 固定为真
     * @prompt 已知缺失的占位也占用物理键，存在性不能证明数据库中存在实体。
     */
    public function has($key): bool
    {
        return true;
    }

    /**
     * 取得处理器绑定的连接缓存配置。
     * @return Config 当前连接的主键缓存策略
     * @prompt 键模板、过期时间与连接池来自同一配置对象，调用方可能按模型覆盖正常记录的寿命。
     */
    public function getConfig(): Config
    {
        return $this->config;
    }

    /**
     * 模拟 incr 成功，不访问实际存储。
     * @param string $key 单条缓存键
     * @param string $column 目标字段名
     * @param int|float $amount 数值变化量，允许负数
     * @return bool 固定为真
     * @prompt 比较 Hash 数值更新与整条快照失效两条路径，未命中时不能合成部分行。
     */
    public function incr($key, $column, $amount): bool
    {
        return true;
    }
}
