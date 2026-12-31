<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query\Store;

use Closure;
use Hyperf\ModelCache\Exception\QueryCacheSerializationException;
use Hyperf\ModelCache\Exception\QueryCacheStorageException;
use Psr\SimpleCache\CacheException as SimpleCacheException;
use Psr\SimpleCache\CacheInterface;

/**
 * PSR-16 基础存储，仅支持匿名查询。跨主机共享时需校时，不保证删除后能阻止旧回填。
 * @prompt 基础接口缺少条件发布，不能承诺阻止并发删除后的旧值回填。
 */
final class Psr16QueryCacheStore implements QueryCacheStore
{
    /**
     * 适配调用方提供的缓存实现，无需 Redis 能力。
     * @param CacheInterface $cache 负责实际存取及过期回收的后端
     * @param (Closure():int)|null $nowMs 返回 Unix 毫秒数的时钟，省略时使用系统时间
     * @return void
     * @prompt PSR-16 没有剩余寿命查询接口，读取时还需检查封装在值内的截止时间。
     */
    public function __construct(private readonly CacheInterface $cache, private readonly ?Closure $nowMs = null)
    {
    }

    /**
     * 一次 get 读取版本、绝对到期时间和快照，换算可提升到请求层的剩余寿命。
     * @param string $fingerprint 已含隔离范围的查询指纹
     * @return StoredSnapshot|null 缺失或过期返回 null，负缓存仍有完整快照
     * @throws QueryCacheSerializationException 版本或封装字段类型无效
     * @throws SimpleCacheException 底层缓存读取失败
     * @prompt 对象身份能区分键缺失与损坏的 null 值，也避免 has 与 get 之间发生并发删除。
     */
    public function read(string $fingerprint): ?StoredSnapshot
    {
        // 对象身份能区分键缺失与损坏的 null 值，也避免 has 与 get 之间发生并发删除。
        $missing = new \stdClass();
        $value = $this->cache->get('mcq.d.' . $fingerprint, $missing);
        // 只有同一个哨兵对象代表缺键，存储返回的 null 应在下方报告格式错误。
        if ($value === $missing) {
            return null;
        }
        // 先核对封装版本、毫秒截止时间和载荷类型，禁止把损坏记录当成可复放命中。
        if (
            // 先确认存储返回的是位置数组。
            ! is_array($value)
            // 只按已知版本解析后续槽位。
            || ($value[0] ?? null) !== 1
            // 毫秒截止时间必须支持整数计算。
            || ! is_int($value[1] ?? null)
            // 载荷必须是可交给快照解码器的字节串。
            || ! is_string($value[2] ?? null)
        ) {
            throw new QueryCacheSerializationException('Invalid PSR-16 query envelope.');
        }
        $remaining = $value[1] - $this->now();
        // PSR-16 没有比较删除，过期只按缺失处理，避免误删读取之后写入的新值。
        return $remaining > 0 ? new StoredSnapshot($value[2], $remaining) : null;
    }

    /**
     * 后端 TTL 负责回收，封装内的绝对期限用于读取时计算剩余寿命。
     * @param string $fingerprint 查询定位摘要
     * @param string $payload 已编码的原始快照
     * @param int $ttlSeconds 写入时设置的有效秒数
     * @return void
     * @throws QueryCacheStorageException 后端返回写入失败
     * @throws SimpleCacheException 底层缓存抛出写入异常
     * @prompt 基础存储只承诺单次操作结果，检查后端拒绝、键缺失和剩余寿命的区别。
     */
    public function write(string $fingerprint, string $payload, int $ttlSeconds): void
    {
        $value = [1, $this->now() + $ttlSeconds * 1000, $payload];
        // PSR 后端可能以 false 拒绝写入，转换为明确失败后上层才不会提升未发布的副本。
        if (! $this->cache->set('mcq.d.' . $fingerprint, $value, $ttlSeconds)) {
            throw new QueryCacheStorageException('write', 'set');
        }
    }

    /**
     * 删除当前指纹，不阻止其他进程已开始的加载随后写入。
     * @param string $fingerprint 查询定位摘要
     * @return void
     * @throws QueryCacheStorageException 后端未确认删除成功
     * @throws SimpleCacheException 底层缓存抛出删除异常
     * @prompt 基础存储只承诺单次操作结果，检查后端拒绝、键缺失和剩余寿命的区别。
     */
    public function delete(string $fingerprint): void
    {
        // 删除未获确认时必须报告故障，不能让刷新逻辑假定旧快照已清理。
        if (! $this->cache->delete('mcq.d.' . $fingerprint)) {
            throw new QueryCacheStorageException('delete', 'delete');
        }
    }

    /**
     * 读取可跨进程比较的墙上时钟，测试可注入固定时刻。
     * @return int Unix 时间戳，单位毫秒
     * @prompt 注入时钟与系统时钟使用相同单位，不能持久化只对当前机器有意义的单调时钟值。
     */
    private function now(): int
    {
        // 注入时钟与系统时钟使用相同单位，不能持久化只对当前机器有意义的单调时钟值。
        return $this->nowMs ? ($this->nowMs)() : (int) floor(microtime(true) * 1000);
    }
}
