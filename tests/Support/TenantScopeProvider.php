<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Support;

use Hyperf\Context\Context;
use Hyperf\Database\Model\Model;
use Hyperf\ModelCache\Contract\CacheScopeProvider;

/**
 * 为测试提供可区分的租户缓存范围。
 * @prompt 显式非空范围仅允许请求内复用。
 */
final class TenantScopeProvider implements CacheScopeProvider
{
    /**
     * 判定模型在当前读取上下文允许复用的缓存范围。
     * @param Model $model 提供表名、主键及连接信息的模型
     * @return string 带 tenant: 前缀的请求内隔离范围，缺省租户为 1
     * @prompt 在同一请求中切换租户并复用主键，确保不会从未隔离的 Redis 实体取值。
     */
    public function scope(Model $model): ?string
    {
        return 'tenant:' . Context::get('mc_test_tenant', 1);
    }
}
