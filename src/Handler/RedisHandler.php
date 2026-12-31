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

use DateInterval;
use Hyperf\Contract\Arrayable;
use Hyperf\ModelCache\Config;
use Hyperf\ModelCache\Exception\CacheException;
use Hyperf\ModelCache\Exception\OperatorNotFoundException;
use Hyperf\ModelCache\Redis\HashGetMultiple;
use Hyperf\ModelCache\Redis\HashIncr;
use Hyperf\ModelCache\Redis\LuaManager;
use Hyperf\Redis\RedisProxy;
use Hyperf\Support\Traits\InteractsWithTime;
use Psr\Container\ContainerInterface;
use RedisException;

use function Hyperf\Support\make;

/**
 * 通过 Redis Hash 维护传统主键缓存，支持负缓存标记和字段增量。
 * @prompt 保留旧 Hash 字段与占位格式，整行快照使用独立处理器。
 */
class RedisHandler implements HandlerInterface, DefaultValueInterface
{
    use InteractsWithTime;

    protected RedisProxy $redis;

    protected LuaManager $manager;

    protected string $defaultKey = 'HF-DATA';

    protected string $defaultValue = 'DEFAULT';

    /**
     * 按缓存配置绑定 Redis 代理及格式所需的依赖。
     * @param ContainerInterface $container 提供应用服务的依赖容器
     * @param Config $config 当前连接的缓存策略
     * @return void
     * @throws CacheException 主键缓存处理器不接受本次操作或数据格式
     * @prompt 代理与 Lua 操作器必须使用相同连接池，否则批量读取和单条读取会看到不同的数据。
     */
    public function __construct(protected ContainerInterface $container, protected Config $config)
    {
        // 连接代理是 Hash 读写的必需依赖，缺失时在初始化阶段直接报告配置错误。
        if (! $container->has(RedisProxy::class)) {
            // 指明缺失的容器服务，便于区分注册问题和运行期 Redis 连接故障。
            throw new CacheException(sprintf('Entry[%s] of the container is not exist.', RedisProxy::class));
        }

        // 按当前模型连接配置选择 Redis 池，避免把同名键发往默认实例。
        $this->redis = make(RedisProxy::class, ['pool' => $config->getPool()]);
        $this->manager = make(LuaManager::class, [$config]);
    }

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
        // Hash 不存在时返回调用方默认值，保留未命中和负缓存之间的区别。
        if (! $data) {
            return $default;
        }

        unset($data[$this->defaultKey]);

        // 去掉内部占位列后没有业务属性表示已确认缺行，返回空数组阻止重复回源。
        if (empty($data)) {
            return [];
        }

        return $data;
    }

    /**
     * 写入一条主键缓存并应用指定寿命。
     * @param string $key 单条缓存键
     * @param mixed $value 要写入的实体属性或缺失标记
     * @param int|DateInterval|null $ttl 寿命秒数或时间间隔，省略时由处理器决定
     * @return bool 后端确认写入时为真
     * @throws CacheException 主键缓存处理器不接受本次操作或数据格式
     * @throws RedisException Redis 命令执行失败或连接中断
     * @prompt 传统 Hash 会保留标记字段；检查空数组写入仍能表示已确认缺失。
     */
    public function set($key, $value, $ttl = null): bool
    {
        // 原始属性数组可直接作为字段映射，避免二次转换改变键名。
        if (is_array($value)) {
            $data = $value;
        } elseif ($value instanceof Arrayable) {
            // 仅按 Arrayable 契约展开对象，避免把对象内部属性写成 Hash 字段。
            $data = $value->toArray();
        } else {
            // 其他输入无法确定列名与值的对应关系，写入前拒绝。
            throw new CacheException('The value must is array.');
        }

        $data = array_merge([$this->defaultKey => $this->defaultValue], $data);
        $res = $this->redis->hMSet($key, $data);
        // 未指定有效寿命时不额外发送 EXPIRE，沿用 Redis 对该键已有的期限处理。
        if ($ttl) {
            $seconds = $this->secondsUntil($ttl);
            // 时间间隔换算后可能不再为正，避免 EXPIRE 立即删除刚写入的记录。
            if ($seconds > 0) {
                $this->redis->expire($key, $seconds);
            }
        }

        return $res;
    }

    /**
     * 删除单个物理缓存键。
     * @param string $key 单条缓存键
     * @return bool 实际删除键时为真
     * @throws RedisException Redis 命令执行失败或连接中断
     * @prompt Redis DEL 返回删除数量，目标已不存在时可能返回零，上层需区分幂等语义。
     */
    public function delete($key): bool
    {
        return (bool) $this->redis->del($key);
    }

    /**
     * 拒绝清空共享缓存空间。
     * @return bool 此操作始终抛出异常
     * @throws CacheException 主键缓存处理器不接受本次操作或数据格式
     * @prompt 同一实例可能存有其他业务数据，禁止将清理请求翻译成 FLUSHDB。
     */
    public function clear(): bool
    {
        throw new CacheException('Method clear is forbidden.');
    }

    /**
     * 批量读取主键缓存并按处理器协议解码。
     * @param iterable $keys 本次操作的缓存键集合
     * @param mixed $default 键不存在时的默认值
     * @return iterable 处理器返回的批量结果
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws OperatorNotFoundException 脚本操作器未注册或类型无效
     * @prompt 批量响应不一定保留每个未命中的位置，核对缺失标记和主键映射。
     */
    public function getMultiple($keys, $default = null): iterable
    {
        $data = $this->manager->handle(HashGetMultiple::class, (array) $keys);
        $result = [];
        foreach ($data as $item) {
            // 批读只保留有字段的响应，未命中的主键由管理器通过差集补查。
            if (! empty($item)) {
                $result[] = $item;
            }
        }
        return $result;
    }

    /**
     * 拒绝未经逐条处理的批量写入。
     * @param iterable $values 字段及其新值
     * @param int|DateInterval|null $ttl 寿命秒数或时间间隔，省略时由处理器决定
     * @return bool 此操作始终抛出异常
     * @throws CacheException 主键缓存处理器不接受本次操作或数据格式
     * @prompt 各记录的寿命及缺失表示可能不同，保留现有拒绝批量写入的契约。
     */
    public function setMultiple($values, $ttl = null): bool
    {
        throw new CacheException('Method setMultiple is forbidden.');
    }

    /**
     * 删除指定的多个物理缓存键。
     * @param iterable $keys 本次操作的缓存键集合
     * @return bool 至少删除一个键时为真
     * @throws RedisException Redis 命令执行失败或连接中断
     * @prompt Redis DEL 返回删除数量，目标已不存在时可能返回零，上层需区分幂等语义。
     */
    public function deleteMultiple($keys): bool
    {
        return (bool) $this->redis->del(...$keys);
    }

    /**
     * 检查物理缓存键是否存在。
     * @param string $key 单条缓存键
     * @return bool 存在时为真，包含负缓存
     * @throws RedisException Redis 命令执行失败或连接中断
     * @prompt 已知缺失的占位也占用物理键，存在性不能证明数据库中存在实体。
     */
    public function has($key): bool
    {
        return (bool) $this->redis->exists($key);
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
     * 执行字段增量或使无法原地修改的记录失效。
     * @param string $key 单条缓存键
     * @param string $column 目标字段名
     * @param int|float $amount 数值变化量，允许负数
     * @return bool 更新或失效成功时为真
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws OperatorNotFoundException 脚本操作器未注册或类型无效
     * @prompt 比较 Hash 数值更新与整条快照失效两条路径，未命中时不能合成部分行。
     */
    public function incr($key, $column, $amount): bool
    {
        $data = $this->manager->handle(HashIncr::class, [$key, $column, $amount], 1);

        return is_numeric($data);
    }

    /**
     * 用主键值构造负缓存占位。
     * @param mixed $primaryValue 记录缺失的主键值
     * @return array 可与正常属性区分的缺失标记
     * @prompt 缺失标记要携带主键，避免批量读取将已确认缺失项重新加入回源列表。
     */
    public function defaultValue(mixed $primaryValue): array
    {
        return [
            $this->defaultKey => $primaryValue,
        ];
    }

    /**
     * 检测读取结果是否仅含缺失标记。
     * @param array $data 处理器返回的原始字段或标记
     * @return bool 是负缓存时为真
     * @prompt 缺失标记要携带主键，避免批量读取将已确认缺失项重新加入回源列表。
     */
    public function isDefaultValue(array $data): bool
    {
        $value = current($data);
        return $this->defaultValue($value) === $data;
    }

    /**
     * 从负缓存标记提取原主键。
     * @param array $data 处理器返回的原始字段或标记
     * @return mixed 标记携带的主键值
     * @prompt 批量响应可能省略未命中的位置，必须从占位本身恢复主键。
     */
    public function getPrimaryValue(array $data): mixed
    {
        return current($data);
    }

    /**
     * 移除内部标记后再交给模型水合。
     * @param array $data 处理器返回的原始字段或标记
     * @return array 去除标记后的属性
     * @prompt 内部字段只用于区分负缓存，水合前移除且不得修改真实属性。
     */
    public function clearDefaultValue(array $data): array
    {
        unset($data[$this->defaultKey]);
        return $data;
    }
}
