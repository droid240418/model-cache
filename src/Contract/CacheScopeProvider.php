<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Contract;

use Hyperf\Database\Model\Model;

/**
 * 由应用判定模型读取可使用的授权与租户隔离范围。
 * @prompt null 完全绕过，空串允许共享，非空范围只复用请求层；不能按真假值合并。
 */
interface CacheScopeProvider
{
    /**
     * 判定模型在当前读取上下文允许复用的缓存范围。
     * null disables BOTH cache layers; a string identifies the complete tenant/auth/read scope.
     * @param Model $model 提供表名、主键及连接信息的模型
     * @return string|null null 禁用缓存，空串允许共享，非空串标识请求内隔离范围
     * @prompt 授权策略返回的空串与 null 具有不同权限，测试两者和显式租户范围。
     */
    public function scope(Model $model): ?string;
}
