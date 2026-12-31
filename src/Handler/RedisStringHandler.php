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
use Hyperf\Codec\Packer\PhpSerializerPacker;
use Hyperf\Contract\Arrayable;
use Hyperf\Contract\PackerInterface;
use Hyperf\ModelCache\Config;
use Hyperf\ModelCache\Exception\CacheException;
use Hyperf\Redis\RedisProxy;
use Hyperf\Support\Traits\InteractsWithTime;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use RedisException;

use function Hyperf\Support\make;

/**
 * 将完整主键属性打包为 Redis 字符串，替换整条记录。
 * @prompt 字符串不能安全地原地递增模型字段，数值变更后清除旧值。
 */
class RedisStringHandler implements HandlerInterface, CompleteSnapshotHandler
{
    use InteractsWithTime;

    protected RedisProxy $redis;

    protected PackerInterface $packer;

    /**
     * 按缓存配置绑定 Redis 代理及格式所需的依赖。
     * @param ContainerInterface $container 提供应用服务的依赖容器
     * @param Config $config 当前连接的缓存策略
     * @return void
     * @throws CacheException 主键缓存处理器不接受本次操作或数据格式
     * @throws NotFoundExceptionInterface 未注册 PHP 序列化服务
     * @throws ContainerExceptionInterface 序列化服务实例化失败
     * @prompt 已写入的字符串依赖原有打包格式；更换序列化服务前检查旧值兼容性。
     */
    public function __construct(protected ContainerInterface $container, protected Config $config)
    {
        // 字符串处理器依赖 Redis 代理，容器没有注册时停止初始化，避免在首次读取时才失败。
        if (! $container->has(RedisProxy::class)) {
            // 错误定位到服务名，避免把代理未安装误认为序列化器故障。
            throw new CacheException(sprintf('Entry[%s] of the container is not exist.', RedisProxy::class));
        }

        // 将读写绑定到该连接指定的池，确保打包后的整条记录从同一实例取回。
        $this->redis = make(RedisProxy::class, ['pool' => $config->getPool()]);
        $this->packer = $container->get(PhpSerializerPacker::class);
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
        $data = $this->redis->get($key);
        // 没有序列化载荷时直接返回默认值，不能把缺键响应交给解包器。
        if (! $data) {
            return $default;
        }

        return $this->packer->unpack($data);
    }

    /**
     * 写入一条主键缓存并应用指定寿命。
     * @param string $key 单条缓存键
     * @param mixed $value 要写入的实体属性或缺失标记
     * @param int|DateInterval|null $ttl 寿命秒数或时间间隔，省略时由处理器决定
     * @return bool 后端确认写入时为真
     * @throws CacheException 主键缓存处理器不接受本次操作或数据格式
     * @throws RedisException Redis 命令执行失败或连接中断
     * @prompt 整值打包应保留二进制和 null，检查带期限与无期限两种写入。
     */
    public function set($key, $value, $ttl = null): bool
    {
        // 属性数组保留原始键和值，空数组也要作为负缓存正常打包。
        if (is_array($value)) {
            $data = $value;
        } elseif ($value instanceof Arrayable) {
            // 可转换对象先展开为属性数组，避免将对象本身持久化。
            $data = $value->toArray();
        } else {
            // 拒绝无法还原为属性集合的值，防止后续模型水合失败。
            throw new CacheException('The value must is array.');
        }

        $serialized = $this->packer->pack($data);
        // 只有提供寿命时才计算秒数，未指定时走普通 SET。
        if ($ttl) {
            $seconds = $this->secondsUntil($ttl);
            // Redis 的 EX 参数必须为正，非正值沿用下方不带期限的写法。
            if ($seconds > 0) {
                return $this->redis->set($key, $serialized, ['EX' => $seconds]);
            }
        }
        return $this->redis->set($key, $serialized);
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
     * @prompt 批量响应不一定保留每个未命中的位置，核对缺失标记和主键映射。
     */
    public function getMultiple($keys, $default = null): iterable
    {
        $data = $this->redis->mget((array) $keys);
        $result = [];
        foreach ($data as $item) {
            // MGET 的缺键位置没有有效载荷，跳过后仅解包真正返回的记录。
            if (! empty($item)) {
                $result[] = $this->packer->unpack($item);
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
     * @prompt 比较 Hash 数值更新与整条快照失效两条路径，未命中时不能合成部分行。
     */
    public function incr($key, $column, $amount): bool
    {
        return $this->delete($key);
    }
}
