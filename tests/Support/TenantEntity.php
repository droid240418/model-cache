<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Support;

use Hyperf\Context\Context;

/**
 * 为隔离测试安装租户全局作用域。
 * @prompt 保留同表跨租户读取的反例。
 */
class TenantEntity extends TestEntity
{
    /**
     * 注册测试租户的全局查询条件。
     * @return void
     * @prompt 保留同表跨租户读取的反例。
     */
    protected function boot(): void
    {
        parent::boot();
        // 在作用域执行时读取当前租户，便于同一请求内切换可见范围。
        static::addGlobalScope('tenant', static fn ($query) => $query->where('amount', Context::get('mc_test_tenant', 1)));
    }
}
