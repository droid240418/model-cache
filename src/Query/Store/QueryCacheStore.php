<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query\Store;

use Hyperf\ModelCache\Exception\QueryCacheSerializationException;
use Hyperf\ModelCache\Exception\QueryCacheStorageException;

/**
 * 基础后端仅支持匿名无标签查询，不承诺并发删除能阻止已开始的旧回源写入。
 * @prompt 基础接口缺少原子关联能力，不能接受命名或分组操作。
 */
interface QueryCacheStore
{
    /**
     * 读取快照及剩余寿命，不能通过读取重置过期时间。
     * @param string $fingerprint 已包含隔离范围的查询指纹
     * @return StoredSnapshot|null 缺失或过期返回 null；缓存的空结果仍返回快照
     * @throws QueryCacheSerializationException 存储封装格式无效
     * @throws QueryCacheStorageException 无法读取后端
     * @prompt 基础存储只承诺单次操作结果，检查后端拒绝、键缺失和剩余寿命的区别。
     */
    public function read(string $fingerprint): ?StoredSnapshot;

    /**
     * 写入完整快照，后端返回失败时必须报告异常。
     * @param string $fingerprint 已包含隔离范围的查询指纹
     * @param string $payload 版本化查询载荷
     * @param int $ttlSeconds 有效秒数
     * @return void
     * @throws QueryCacheStorageException 写入失败或结果未知
     * @prompt 基础存储只承诺单次操作结果，检查后端拒绝、键缺失和剩余寿命的区别。
     */
    public function write(string $fingerprint, string $payload, int $ttlSeconds): void;

    /**
     * 幂等删除指定快照，调用方负责清理请求层。
     * @param string $fingerprint 已包含隔离范围的查询指纹
     * @return void
     * @throws QueryCacheStorageException 删除失败或结果未知
     * @prompt 基础存储只承诺单次操作结果，检查后端拒绝、键缺失和剩余寿命的区别。
     */
    public function delete(string $fingerprint): void;
}
