<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query;

use Closure;
use Hyperf\Context\ApplicationContext;
use Hyperf\Context\Context;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Database\Connection;
use Hyperf\Database\Model\Model;
use Hyperf\Database\MySqlConnection;
use Hyperf\DbConnection\Model\Model as DbModel;
use Hyperf\ModelCache\Cacheable;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Contract\CacheScopeProvider;
use Hyperf\ModelCache\Exception\QueryCacheConfigurationException;
use Hyperf\ModelCache\Exception\QueryCacheInvalidArgumentException;
use Hyperf\ModelCache\Exception\QueryCacheStorageException;
use Hyperf\ModelCache\Metadata\ModelConnection;
use Hyperf\ModelCache\Metadata\SafeScopeProvider;
use LogicException;
use ReflectionMethod;
use Throwable;

/**
 * 闭包结果按模型作用域和显式键定位，回源工厂仅在未命中时执行。
 * @internal
 * @phpstan-import-type QueryConfig from QuerySettings
 * @prompt 任何缓存失败都不能触发第二次业务调用；请求索引不得保存本对象或用户闭包。
 */
final class CallbackQuery
{
    /** @var 'bypassed'|'loaded'|'hit_context'|'hit_shared' 整次操作成功返回后才登记终态。 */
    public string $outcome = 'bypassed';

    /**
     * 固定一次读取的隔离身份及容量策略。
     * @param string $scope 闭包协议作用域
     * @param string $fingerprint 请求索引中的定位标识
     * @param string $verification 独立身份校验值
     * @param QueryConfig $config 本次查询策略
     * @param CallbackCodec $codec 当前调用的本地类型许可及编解码预算
     * @return void
     * @prompt 指纹包含协议作用域，保持共享适配器要求的固定长度。
     */
    private function __construct(
        public readonly string $scope,
        public readonly string $fingerprint,
        public readonly string $verification,
        public readonly array $config,
        public readonly CallbackCodec $codec,
    ) {
    }

    /**
     * 同一条路径校验读取、刷新和删除，确保维护操作使用同样的业务身份。
     * @param Model $model 发起调用的模型实例
     * @param Closure|null $callback 只读闭包，删除时为空
     * @param string|null $key 显式键，仅组删除时为空
     * @param int|null $ttl 寿命秒数，缺省取配置
     * @param bool $force 允许空结果发布
     * @param list<string> $tags 原始标签列表
     * @param bool $refresh 是否主动替换旧结果
     * @param (Closure():CallbackBuilder)|null $factory 标准路径的延迟工厂，删除时为空
     * @return mixed 最终业务值或删除确认结果
     * @throws QueryCacheInvalidArgumentException 参数不合法
     * @throws QueryCacheConfigurationException 存储能力或配置无效
     * @throws QueryCacheStorageException 维护范围不安全或请求层等待失败
     * @throws LogicException 递归调用或实际路由与预检不符
     * @throws Throwable 原生查询、用户闭包或模型作用域异常
     * @prompt 关闭和普通绕过使用原模型工厂，维护不能在未知范围内猜测目标。
     */
    public static function execute(Model $model, ?Closure $callback, ?string $key, ?int $ttl, bool $force, array $tags, bool $refresh, ?Closure $factory): mixed
    {
        try {
            return self::dispatch($model, $callback, $key, $ttl, $force, $tags, $refresh, $factory);
        } catch (Throwable $error) {
            // 包括参数校验和业务异常，只记录固定名称并保留原异常。
            QueryCacheManager::record('callback_failed');
            throw $error;
        }
    }

    /**
     * 执行一次操作，在协调结束后登记成功终态。
     * @param Model $model 调用实例
     * @param Closure|null $callback 业务读取，删除时为空
     * @param string|null $key 精确键或纯标签删除时的空值
     * @param int|null $ttl 保存秒数
     * @param bool $force 是否保留空值
     * @param list<string> $tags 业务标签
     * @param bool $refresh 是否接管旧加载
     * @param (Closure():CallbackBuilder)|null $factory 未命中时创建只读查询
     * @return mixed 用户结果或删除确认
     * @throws QueryCacheInvalidArgumentException 参数不合法
     * @throws QueryCacheConfigurationException 配置或能力无效
     * @throws QueryCacheStorageException 维护或等待失败
     * @throws LogicException 重入或路由改变
     * @throws Throwable 业务回调或存储协调失败
     * @prompt 嵌套和并发调用使用各自的计划，不能从全局计数器差值推断本次结果。
     */
    private static function dispatch(Model $model, ?Closure $callback, ?string $key, ?int $ttl, bool $force, array $tags, bool $refresh, ?Closure $factory): mixed
    {
        // 原始输入先限量，再去重，防止重复标签绕过资源限制。
        if (
            // 组删除也必须有至少一个实际目标。
            ($key === null
                // 空列表不能表示删除整组。
                && ! $tags)
            // 键按字节计费，绝不截断。
            || strlen($key ?? '') > 1024
            // 重复标签也占输入预算。
            || count($tags) > 256
        ) {
            throw new QueryCacheInvalidArgumentException('Invalid callback query target.');
        }
        QueryPlan::validateOptions($key, $ttl, $tags);
        $bytes = 0;
        $unique = [];
        foreach ($tags as $tag) {
            $bytes += strlen($tag);
            // 单项和累计上限独立执行。
            if (
                // 限制单标签输入。
                strlen($tag) > 256
                // 限制所有原始标签的总大小。
                || $bytes > 8192
            ) {
                throw new QueryCacheInvalidArgumentException('Exceeded callback tag budget.');
            }
            $unique[hash('sha256', $tag)] = true;
        }
        $tags = array_keys($unique);
        sort($tags, SORT_STRING);
        // 无容器时仍允许自定义工厂按原生方式执行。
        $settings = ApplicationContext::hasContainer() ? QuerySettings::resolveCallback(ApplicationContext::getContainer()) : null;
        $native = static function () use ($model, $callback) {
            // 删除没有回源步骤，禁用时返回未执行。
            if (! $callback) {
                QueryCacheManager::record('callback_unavailable');
                return false;
            }
            // 普通绕过保留自定义查询工厂。
            $builder = $model->newQuery();
            QueryCacheManager::record('callback_invoked');
            $result = $callback($builder);
            QueryCacheManager::record('callback_bypassed');
            return $result;
        };
        // 关闭不检查连接，不解析可选存储。
        if ($settings === null) {
            return $native();
        }
        $config = $settings['query'];
        // 去重后的有效分组再受配置上限约束。
        if (count($tags) > $config['max_tags']) {
            throw new QueryCacheInvalidArgumentException('Exceeded max_tags.');
        }
        // basic 即使只命中请求副本也无法承诺共享标签语义。
        if (
            // 没有标签时允许精确键操作。
            $tags
            // 基础后端没有原子分组索引。
            && $config['mode'] === 'basic'
        ) {
            throw new QueryCacheConfigurationException('Callback tags require atomic mode.');
        }
        $route = self::route($model, $config);
        // 未知路由只能绕过普通读取，维护必须明确报告失败。
        if ($route === null) {
            // 刷新和删除都需要确定完整的目标范围。
            if (
                // 刷新不能在未撤销旧结果时回源。
                $refresh
                // 删除不能静默报告成功。
                || ! $callback
            ) {
                // 操作名固定，不包含业务键。
                throw new QueryCacheStorageException($refresh ? 'refresh' : 'forget', 'unsafe_scope');
            }
            return $native();
        }
        [$scope, $connection, $shareable] = $route;
        // 禁用请求缓存时不能透过现有的主键请求范围隐式启用。
        $state = $config['context'] ? RequestScope::current()?->queries() : null;
        // 非空授权范围仅允许请求内复用，不能解析共享后端。
        $store = $shareable ? QuerySettings::callbackStore(ApplicationContext::getContainer(), $config) : null;
        // 没有可用层时只执行一次原生读取。
        if (
            // 当前没有请求副本。
            ! $state
            // 共享层可独立于请求范围运行。
            && ! $store
        ) {
            return $native();
        }
        $manager = new QueryCacheManager($state, $store, $config);
        $identity = serialize([$scope, $key]);
        // 协议已在作用域中隔离，两个存储层使用同一个定长指纹。
        $id = $key === null ? null : md5($identity);
        $stack = Context::get(self::class, []);
        foreach ($stack as [$activeScope, $activeId, $activeTags]) {
            // 递归判断先于等待和删除，容量不足的未发布调用也要保护。
            if (
                // 只比较本模型的同一隔离范围。
                $scope === $activeScope
                // 同键不能重入。
                && ($activeId === $id
                    // 组删除还要检查在途调用的标签。
                    || ($id === null
                        // 任一分组命中都可能撤销自己的发布权。
                        && array_intersect($tags, $activeTags)))
            ) {
                throw new LogicException('Recursive callback query.');
            }
        }
        // 删除复用请求索引的条件匹配与占位撤销。
        if (! $callback) {
            $deleted = $manager->forgetCallback($scope, $id, $tags);
            // 幂等删除也属于确认成功，过滤不匹配单独统计。
            QueryCacheManager::record($deleted ? 'callback_deleted' : 'callback_unmatched');
            return $deleted;
        }
        // 校验摘要独立于请求索引使用的定位摘要。
        $verification = hash('sha256', $identity);
        // 调用实例只在当前操作中参与类型校验，不随快照进入请求索引。
        $codec = new CallbackCodec(['self' => $model] + $settings['model_types'], $verification,
            depth: $settings['max_depth'], nodes: $settings['max_nodes'], limit: $config['max_result_bytes']);
        $plan = new self($scope, $id, $verification, $config, $codec);
        $options = ['key' => null, 'ttl' => $ttl, 'tags' => $tags, 'refresh' => $refresh, 'force' => $force];
        $load = static function (array $effectiveTags) use ($stack, $scope, $id, $factory, $callback, $route, $model, $config, $connection): array {
            // 记录继承后的分组，避免刷新内部通过组删除撤销自身。
            Context::set(self::class, [...$stack, [$scope, $id, $effectiveTags]]);
            $builder = $factory();
            // 作用域初始化可能切换连接或启动事务，调用前重新确认。
            if (
                // 实际底层查询必须仍使用预检连接。
                $builder->getQuery()->getConnection() !== $connection
                // 连接实例不变时库名和租户也可能改变。
                || self::route($model, $config) !== $route
            ) {
                throw new LogicException('Callback query route changed.');
            }
            QueryCacheManager::record('callback_invoked');
            $result = $callback($builder);
            // 捕获拒绝异常也不能恢复资格；回源期间路由漂移只放弃发布。
            $publish = $builder->rejections() === 0
                // 复核事务、库名、连接和租户范围。
                && self::route($model, $config) === $route;
            return [$result, $publish];
        };
        // 共享读取、分页路径解析和提交期间也可能重入当前键。
        Context::set(self::class, [...$stack, [$scope, $id, $tags]]);
        try {
            $result = $manager->executeCallback($plan, $options, $load);
        } finally {
            // 恢复外层调用，异常后同键仍能重新加载。
            Context::set(self::class, $stack);
        }
        QueryCacheManager::record('callback_' . $plan->outcome);
        return $result;
    }

    /**
     * 在创建 Builder 之前核对工厂链、实际连接和作用域。
     * @param Model $model 当前调用实例
     * @param QueryConfig $config 隔离策略
     * @return array{string,Connection,bool}|null 范围摘要、实际连接及共享授权，不能证明安全时为空
     * @throws Throwable 连接解析、配置服务或作用域提供者失败
     * @prompt 不依据实例主键或 SQL 推断身份，未知代理和自定义工厂一律绕过。
     */
    private static function route(Model $model, array $config): ?array
    {
        foreach (['newQuery', 'newModelBuilder', 'newQueryWithoutScopes', 'newModelQuery', 'newBaseQueryBuilder', 'registerGlobalScopes', 'getConnection'] as $method) {
            $reflection = new ReflectionMethod($model, $method);
            // Trait 的声明类随模型变化，比较实际方法来源才能识别覆盖。
            $expected = match ($method) {
                // 两个工厂由本库 Trait 接管。
                'newQuery', 'newModelBuilder' => Cacheable::class,
                // 支持框架的数据库连接解析器。
                'getConnection' => DbModel::class,
                // 其他步骤必须沿用标准 ORM。
                default => Model::class,
            };
            $standard = new ReflectionMethod($expected, $method);
            // 同一文件中的另一段实现也不能冒充原厂入口。
            if (
                // 自定义实现通常位于模型文件中。
                $reflection->getFileName() !== $standard->getFileName()
                // 方法所在行进一步区分同文件声明。
                || $reflection->getStartLine() !== $standard->getStartLine()
            ) {
                return null;
            }
            // Trait 内部会调用父工厂，子类继承 Trait 不能掩盖自定义父类。
            if ($expected === Cacheable::class) {
                // parent 由引入 Trait 的类确定，可能不是调用模型的直接父类。
                $parent = $reflection->getDeclaringClass()->getParentClass();
                // 只允许父工厂最终落在上游 Model。
                if ($parent->getMethod($method)->getDeclaringClass()->getName() !== Model::class) {
                    return null;
                }
            }
        }
        $db = $model->getConnection();
        // 未核实代理、事务和粘性路由均不允许读取请求副本。
        if (
            // 自定义子类可能改写读路由，只接受已验证的直接连接。
            ! in_array($db::class, [Connection::class, MySqlConnection::class], true)
            // 不能共享事务内未提交结果。
            || $db->transactionLevel() !== 0
            // 仅验证过 MySQL 查询路径。
            || $db->getConfig('driver') !== 'mysql'
            // 缺失实际库名时无法隔离。
            || ! $db->getDatabaseName()
            // 写后切换读库的状态不能由固定身份表达。
            || $db->getConfig('sticky')
        ) {
            return null;
        }
        $container = ApplicationContext::getContainer();
        $settings = $container->get(ConfigInterface::class);
        // 授权范围由本地提供者决定。
        $provider = $container->get($settings->get('model_cache.scope_provider', SafeScopeProvider::class));
        // 无法确认授权时拒绝任何复用。
        if (
            // 禁止调用错误服务。
            ! $provider instanceof CacheScopeProvider
            // null 表示禁止复用，空字符串允许复用。
            || ($scope = $provider->scope($model)) === null
        ) {
            return null;
        }
        // 路由数据只参与本地摘要，不输出到日志或后端。
        $identity = ['callback-query:v1', $config['namespace'], $config['mode'], $config['store'], $model::class,
            $model->getTable(), $scope, ModelConnection::name($model), 'mysql', $db->getDatabaseName(),
            $db->getTablePrefix(), $db->getConfig('host'), $db->getConfig('port'), $db->getConfig('read')];
        // 连接实例用于单次执行前后严格比对。
        return [hash('sha256', serialize($identity)), $db, $scope === ''];
    }
}
