<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Metadata;

use Hyperf\Database\Model\Model;
use Hyperf\ModelCache\Contract\CacheScopeProvider;

/**
 * 默认禁止带全局作用域的模型复用无法确认授权的快照。
 * @prompt 全局作用域可能携带租户条件，缺少隔离依据时绕过两层缓存。
 */
final class SafeScopeProvider implements CacheScopeProvider
{
    /**
     * 判定模型在当前读取上下文允许复用的缓存范围。
     * @param Model $model 提供表名、主键及连接信息的模型
     * @return string|null null 禁用缓存，空串允许共享，非空串标识请求内隔离范围
     * @prompt 授权策略返回的空串与 null 具有不同权限，测试两者和显式租户范围。
     */
    public function scope(Model $model): ?string
    {
        // 全局作用域可能依赖当前用户，无法判定隔离边界时返回 null 绕过，只有无作用域才允许共享。
        return $model->getGlobalScopes() ? null : '';
    }
}
