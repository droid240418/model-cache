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

namespace Hyperf\ModelCache;

use DateInterval;

/**
 * 保存单个数据库连接的主键缓存键模板、连接池和有效期策略。
 * @prompt 不同连接可以共用 Redis，修改默认值先核对已部署的键和空记录寿命。
 */
class Config
{
    /**
     * Model cache key.
     *
     * mc:$prefix:m:$model:$pk:$id
     * You can rewrite it in Redis cluster, for example {mc:$prefix:m:$model}:$pk:$id
     */
    protected string $cacheKey = 'mc:%s:m:%s:%s:%s';

    protected string $prefix = 'hyperf';

    protected string $pool = 'default';

    /**
     * The lifetime of model cache.
     */
    protected DateInterval|int $ttl = 3600;

    /**
     * The lifetime of empty model cache.
     */
    protected int $emptyModelTtl = 60;

    /**
     * Whether to use default value when resolved from cache.
     */
    protected bool $useDefaultValue = false;

    protected bool $loadScript = true;

    /**
     * 按连接加载主键缓存设置，未指定前缀时采用连接名。
     * @param array $values 连接下的缓存配置
     * @param string $name 当前数据库连接名
     * @return void
     * @prompt 配置省略 prefix 时按连接名隔离，不能把所有连接收敛到同一个默认前缀。
     */
    public function __construct(array $values, string $name)
    {
        // 只有显式配置才替换物理键模板，避免升级后旧键无法定位。
        if (isset($values['cache_key'])) {
            $this->cacheKey = $values['cache_key'];
        }
        // 指定前缀代表应用已有的隔离约定，优先于连接名。
        if (isset($values['prefix'])) {
            $this->prefix = $values['prefix'];
        } else {
            // 未配置前缀时按连接名隔离，避免不同库的同表同主键互相覆盖。
            $this->prefix = $name;
        }
        // 仅在指定连接池时改变路由，省略则继续使用默认池。
        if (isset($values['pool'])) {
            $this->pool = $values['pool'];
        }
        // 允许显式零值传给处理器解释，不能用真假判断覆盖为默认寿命。
        if (isset($values['ttl'])) {
            $this->ttl = $values['ttl'];
        }
        // 显式 false 应禁用脚本预加载，缺省才沿用内置策略。
        if (isset($values['load_script'])) {
            $this->loadScript = $values['load_script'];
        }
        // 缺行标记可独立限制存活时间，避免套用普通实体的过期配置。
        if (isset($values['empty_model_ttl'])) {
            $this->emptyModelTtl = $values['empty_model_ttl'];
        }
        // 仅按连接配置决定是否补齐默认列，避免未经允许改变命中属性。
        if (isset($values['use_default_value'])) {
            $this->useDefaultValue = (bool) $values['use_default_value'];
        }
    }

    /**
     * 读取依次包含前缀、表名、主键列和主键值的模板。
     * @return string 依次包含前缀、表名、主键列和主键值的模板
     * @prompt 传统键模板由 sprintf 展开；修改占位符前核对主键读取、删除和部署清理是否仍能定位同一记录。
     */
    public function getCacheKey(): string
    {
        return $this->cacheKey;
    }

    /**
     * 设置依次包含前缀、表名、主键列和主键值的模板。
     * @param string $cacheKey 依次包含前缀、表名、主键列和主键值的模板
     * @return Config 当前配置实例，供链式设置
     * @prompt 传统键模板由 sprintf 展开；修改占位符前核对主键读取、删除和部署清理是否仍能定位同一记录。
     */
    public function setCacheKey(string $cacheKey): Config
    {
        $this->cacheKey = $cacheKey;
        return $this;
    }

    /**
     * 读取是否为传统缓存属性补表默认值。
     * @return bool 是否为传统缓存属性补表默认值
     * @prompt 传统模型允许新列回落到表默认值，增强完整快照必须拒绝这种补列方式。
     */
    public function isUseDefaultValue(): bool
    {
        return $this->useDefaultValue;
    }

    /**
     * 设置是否为传统缓存属性补表默认值。
     * @param bool $useDefaultValue 是否为传统缓存属性补表默认值
     * @return Config 当前配置实例，供链式设置
     * @prompt 传统模型允许新列回落到表默认值，增强完整快照必须拒绝这种补列方式。
     */
    public function setUseDefaultValue(bool $useDefaultValue): Config
    {
        $this->useDefaultValue = $useDefaultValue;
        return $this;
    }

    /**
     * 读取区分项目或连接的键前缀。
     * @return string 区分项目或连接的键前缀
     * @prompt 连接可共享同一 Redis 实例。切换前缀时要评估旧键回收和跨项目冲突。
     */
    public function getPrefix(): string
    {
        return $this->prefix;
    }

    /**
     * 设置区分项目或连接的键前缀。
     * @param string $prefix 区分项目或连接的键前缀
     * @return Config 当前配置实例，供链式设置
     * @prompt 连接可共享同一 Redis 实例。切换前缀时要评估旧键回收和跨项目冲突。
     */
    public function setPrefix(string $prefix): Config
    {
        $this->prefix = $prefix;
        return $this;
    }

    /**
     * 读取处理器使用的 Redis 连接池名。
     * @return string 处理器使用的 Redis 连接池名
     * @prompt 池名选择实际缓存后端，应用层的数据库连接名未必与 Redis 池名相同。
     */
    public function getPool(): string
    {
        return $this->pool;
    }

    /**
     * 设置处理器使用的 Redis 连接池名。
     * @param string $pool 处理器使用的 Redis 连接池名
     * @return Config 当前配置实例，供链式设置
     * @prompt 池名选择实际缓存后端，应用层的数据库连接名未必与 Redis 池名相同。
     */
    public function setPool(string $pool): Config
    {
        $this->pool = $pool;
        return $this;
    }

    /**
     * 读取正常记录的寿命（秒数或时间间隔）。
     * @return DateInterval|int 正常记录的寿命（秒数或时间间隔）
     * @prompt 调用方可以传秒数或 DateInterval，保留两种形式并核对模型覆盖值的优先级。
     */
    public function getTtl(): DateInterval|int
    {
        return $this->ttl;
    }

    /**
     * 设置正常记录的寿命（秒数或时间间隔）。
     * @param DateInterval|int $ttl 寿命秒数或时间间隔，省略时由处理器决定
     * @return Config 当前配置实例，供链式设置
     * @prompt 调用方可以传秒数或 DateInterval，保留两种形式并核对模型覆盖值的优先级。
     */
    public function setTtl(DateInterval|int $ttl): Config
    {
        $this->ttl = $ttl;
        return $this;
    }

    /**
     * 读取缺失主键的负缓存寿命（秒）。
     * @return int 缺失主键的负缓存寿命（秒）
     * @prompt 负缓存会影响新建记录的可见时间，不能直接沿用正常模型的长寿命。
     */
    public function getEmptyModelTtl(): int
    {
        return $this->emptyModelTtl;
    }

    /**
     * 设置缺失主键的负缓存寿命（秒）。
     * @param int $emptyModelTtl 缺失主键的负缓存寿命（秒）
     * @return Config 当前配置实例，供链式设置
     * @prompt 负缓存会影响新建记录的可见时间，不能直接沿用正常模型的长寿命。
     */
    public function setEmptyModelTtl(int $emptyModelTtl): Config
    {
        $this->emptyModelTtl = $emptyModelTtl;
        return $this;
    }

    /**
     * 读取是否预加载 Lua 脚本并使用摘要。
     * @return bool 是否预加载 Lua 脚本并使用摘要
     * @prompt 部分 Redis 环境限制 SCRIPT LOAD，禁用时仍需保留直接执行脚本的路径。
     */
    public function isLoadScript(): bool
    {
        return $this->loadScript;
    }

    /**
     * 设置是否预加载 Lua 脚本并使用摘要。
     * @param bool $loadScript 是否预加载 Lua 脚本并使用摘要
     * @return Config 当前配置实例，供链式设置
     * @prompt 部分 Redis 环境限制 SCRIPT LOAD，禁用时仍需保留直接执行脚本的路径。
     */
    public function setLoadScript(bool $loadScript): Config
    {
        $this->loadScript = $loadScript;
        return $this;
    }
}
