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

use Closure;
use Hyperf\Context\ApplicationContext;
use Hyperf\Database\Exception\QueryException;
use Hyperf\Database\Model\Builder;
use Hyperf\Database\Model\Collection;
use Hyperf\Database\Model\Model;
use Hyperf\Database\Model\ModelNotFoundException;
use Hyperf\Database\Query\Builder as QueryBuilder;
use Hyperf\ModelCache\Builder as ModelCacheBuilder;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Exception\CacheException;
use Hyperf\ModelCache\Exception\OperatorNotFoundException;
use Hyperf\ModelCache\Exception\QueryCacheException;
use Hyperf\ModelCache\Exception\QueryCacheInvalidArgumentException;
use Hyperf\ModelCache\Query\CallbackBuilder;
use Hyperf\ModelCache\Query\CallbackQuery;
use Hyperf\ModelCache\Query\QueryCacheBuilder;
use Hyperf\ModelCache\Query\QueryPlan;
use LogicException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\SimpleCache\InvalidArgumentException as CacheInvalidArgumentException;
use RedisException;
use ReflectionMethod;
use RuntimeException;
use Throwable;
use TypeError;

/**
 * 为模型接入主键缓存，并在标准构造器上提供显式查询快照入口。
 * @prompt 已有模型可能自定义工厂和删除策略；升级后即使禁用查询缓存也必须保留回调。
 */
trait Cacheable
{
    /**
     * 按显式业务键复用只读闭包的最终结果，命中不创建查询。
     * @template TResult
     * @param Closure(Builder<static>): TResult $callback 只读且可重复执行的组装逻辑
     * @param string $key 包含业务参数和权限版本的身份
     * @param int|null $ttl 寿命秒数，缺省使用配置
     * @param bool $force 是否允许发布顶层空结果
     * @param list<string> $tags 本次新增的失效分组
     * @return TResult 本次原生结果或独立快照
     * @throws QueryCacheInvalidArgumentException 参数无效或标签超限
     * @throws QueryCacheException 配置或缓存协调失败
     * @throws LogicException 递归加载、写入或路由漂移
     * @throws Throwable 模型工厂、作用域或用户闭包失败
     * @prompt 相同键必须始终对应同一返回契约，不从 SQL 或捕获变量推断身份。
     */
    public function cacheQuery(Closure $callback, string $key, ?int $ttl = null, bool $force = false, array $tags = []): mixed
    {
        // 只传递工厂，命中时不初始化 ORM。
        return CallbackQuery::execute($this, $callback, $key, $ttl, $force, $tags, false, $this->callbackBuilder(...));
    }

    /**
     * 撤销原有快照和在途加载权后执行一次只读闭包。
     * @template TResult
     * @param Closure(Builder<static>): TResult $callback 生成新结果的只读逻辑
     * @param string $key 需要精确刷新的业务键
     * @param int|null $ttl 新快照寿命秒数，缺省使用配置
     * @param bool $force 是否允许发布顶层空结果
     * @param list<string> $tags 非空时替换，空列表继承原分组
     * @return TResult 本次闭包返回值
     * @throws QueryCacheInvalidArgumentException 参数无效或标签超限
     * @throws QueryCacheException 配置、路由或缓存协调失败
     * @throws LogicException 递归刷新、写入或路由漂移
     * @throws Throwable 模型工厂、作用域或用户闭包失败
     * @prompt 刷新失败或返回不可缓存值时不得恢复旧结果。
     */
    public function clearQueryCache(Closure $callback, string $key, ?int $ttl = null, bool $force = false, array $tags = []): mixed
    {
        // 预检与接管成功后才允许执行工厂。
        return CallbackQuery::execute($this, $callback, $key, $ttl, $force, $tags, true, $this->callbackBuilder(...));
    }

    /**
     * 仅在本模型闭包作用域中按键或分组失效。
     * @param string|null $key 精确键，缺省按标签并集删除
     * @param list<string> $tags 有键时作为任一匹配条件
     * @return bool 已确认删除或幂等成功为真，不可用或条件不匹配为假
     * @throws QueryCacheInvalidArgumentException 缺少目标或参数无效
     * @throws QueryCacheException 配置、路由或删除失败
     * @throws LogicException 删除当前执行链持有的目标
     * @throws Throwable 自定义作用域或连接解析失败
     * @prompt 不构造查询，不删除 ORM 别名或主键缓存。
     */
    public function forgetQueryCache(?string $key = null, array $tags = []): bool
    {
        return CallbackQuery::execute($this, null, $key, null, false, $tags, false, null);
    }

    /**
     * 仅对预检通过的标准工厂复现上游默认加载和作用域注册顺序。
     * @return CallbackBuilder<$this> 绑定当前实例的只读构造器
     * @throws Throwable 底层查询或作用域初始化失败
     * @prompt 不临时改变模型的批量写标记，防止协程交错污染其他查询。
     */
    private function callbackBuilder(): CallbackBuilder
    {
        // 标准 newModelQuery 在创建底层查询后绑定调用实例。
        $builder = new CallbackBuilder($this->newBaseQueryBuilder(), $this);
        $builder->with($this->with);
        $builder->withCount($this->withCount);
        $this->registerGlobalScopes($builder);
        return $builder;
    }

    /**
     * 先失效主键缓存再从数据库刷新当前实例。
     * Force a database refresh and invalidate both cache layers.
     * @return static 刷新后的同一模型
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws QueryException 数据库执行模型查询失败
     * @throws ModelNotFoundException 已持久化模型对应的记录已不存在
     * @throws TypeError 应用尚未安装全局容器
     * @prompt 现有对象可能被其他代码引用；核对在同一实例上重新装载属性的行为。
     */
    public function refresh()
    {
        $this->deleteCache();
        return parent::refresh();
    }

    /**
     * 先失效主键缓存再读取独立模型及指定关联。
     * @param array|string $with 需要一并读取的关联
     * @return static|null 新实例，未持久化或行已删除时为空
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws QueryException 数据库执行模型查询失败
     * @throws TypeError 应用尚未安装全局容器
     * @prompt 调用方需要独立实例；原对象、关联参数和记录消失时的空值语义都应保留。
     */
    public function fresh($with = [])
    {
        $this->deleteCache();
        // 原样转发实际传入的关联参数，让父类保留多参数和省略参数的差异。
        return parent::fresh(...func_get_args());
    }
    protected bool $useCacheBuilder = false;

    /**
     * 通过主键缓存读取并水合一条模型。
     * Fetch a model from cache.
     * @param int|string $id 主键值
     * @return static|null 命中的独立模型，记录缺失时为 null
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws CacheException 主键缓存处理器不接受本次操作或数据格式
     * @throws QueryException 数据库执行模型查询失败
     * @throws LogicException 连接、列清单或属性类型不满足完整行要求
     * @throws RuntimeException 请求任务取消、等待超时或快照写入失败
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws TypeError 应用尚未安装全局容器
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @phpstan-impure
     * @prompt 相同主键在事务写入或切换租户后可能返回不同结果。用连续两次查询的 SQL 次数区分未命中与已确认缺失。
     */
    public static function findFromCache($id): ?Model
    {
        $container = ApplicationContext::getContainer();
        $manager = $container->get(Manager::class);

        return $manager->findFromCache($id, static::class);
    }

    /**
     * 按主键批量读取模型并跳过缺失行。
     * Fetch models from cache.
     * @param array<int|string> $ids 要处理的模型主键集合
     * @return Collection<int, static> 实际存在的模型，无匹配时为空集合
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws CacheException 主键缓存处理器不接受本次操作或数据格式
     * @throws QueryException 数据库执行模型查询失败
     * @throws LogicException 连接、列清单或属性类型不满足完整行要求
     * @throws RuntimeException 请求任务取消、等待超时或快照写入失败
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws TypeError 应用尚未安装全局容器
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @throws OperatorNotFoundException 批量读取或增量操作未注册对应的 Lua 操作器
     * @prompt 批量请求可能混有重复 ID 和缺失行。核对去重、返回顺序与负缓存，容器解析失败时不能返回空集合。
     */
    public static function findManyFromCache(array $ids): Collection
    {
        $container = ApplicationContext::getContainer();
        $manager = $container->get(Manager::class);

        $ids = array_unique($ids);
        return $manager->findManyFromCache($ids, static::class);
    }

    /**
     * 使当前模型的主键缓存失效。
     * Delete model from cache.
     * @return bool 处理器确认删除或已登记延迟处理时为真，未处理时为假
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws TypeError 应用尚未安装全局容器
     * @prompt 只清理当前主键，表级失效与显式查询分组由各自入口维护。
     */
    public function deleteCache(): bool
    {
        // 从模型容器取回已按连接配置的管理器，避免绕开当前应用的处理器注册。
        $manager = $this->getContainer()->get(Manager::class);

        // 单条删除也复用批量失效入口，以实际模型类和当前主键限定目标。
        return $manager->destroy([$this->getKey()], static::class);
    }

    /**
     * 取得模型指定的主键缓存寿命。
     * Get the expired time for cache.
     * @return int|null 秒数，null 表示沿用连接配置
     * @prompt 模型可单独控制正常记录的寿命；只有 null 才回退至连接配置，缺失记录另有期限。
     */
    public function getCacheTTL(): ?int
    {
        return null;
    }

    /**
     * Increment a column's value by a given amount.
     * @param string $column 递增字段
     * @param float|int $amount 增加的数值
     * @param array $extra 同步更新的其他属性，非空时整条主键缓存失效
     * @return int 本次更新影响的行数
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws QueryException 数据库执行模型查询失败
     * @throws TypeError 应用尚未安装全局容器
     * @throws OperatorNotFoundException 批量读取或增量操作未注册对应的 Lua 操作器
     * @prompt 同时更新额外字段时只改数值会残留旧属性。分别检查事务、单列和复合更新。
     */
    public function increment($column, $amount = 1, array $extra = [])
    {
        RequestScope::invalidate();
        $res = parent::increment($column, $amount, $extra);
        // 数据库未更新任何行时，不能单独推进共享缓存中的数值。
        if ($res > 0) {
            // 此时仍可能回滚。支持延迟失效的模型等外层提交后再清理，避免暴露未提交值。
            if (
                // 未提交的递增仍可能回滚，先判断是否需要延迟处理。
                $this->getConnection()->transactionLevel()
                // 只有支持缓存契约的模型才能加入提交后的失效队列。
                && $this instanceof CacheableInterface
            ) {
                // 登记当前模型供提交时统一删除，避免事务尚未生效就更新共享数值。
                InvalidCacheManager::instance()->push($this);
            } elseif (empty($extra)) {
                // 只有数值列改变，处理器可按存储格式选择原地递增或删除整条记录。
                // Only increment a column's value.
                // 由当前容器选择数值更新策略，模型无需了解处理器的存储格式。
                /** @var Manager $manager */
                $manager = $this->getContainer()->get(Manager::class);
                // 使用实际子类及主键定位记录，增量保持与已执行的数据库更新同向。
                $manager->increment($this->getKey(), $column, $amount, static::class);
            } else {
                // 单独累加会留下其他列的旧值，失效后由下次读取重建完整记录。
                // Update other columns, when increment a column's value.
                $this->deleteCache();
            }
        }
        return $res;
    }

    /**
     * Decrement a column's value by a given amount.
     * @param string $column 递减字段
     * @param float|int $amount 减少的数值
     * @param array $extra 同步更新的其他属性，非空时整条主键缓存失效
     * @return int 本次更新影响的行数
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws QueryException 数据库执行模型查询失败
     * @throws TypeError 应用尚未安装全局容器
     * @throws OperatorNotFoundException 批量读取或增量操作未注册对应的 Lua 操作器
     * @prompt 同时更新额外字段时只改数值会残留旧属性。分别检查事务、单列和复合更新。
     */
    public function decrement($column, $amount = 1, array $extra = [])
    {
        RequestScope::invalidate();
        $res = parent::decrement($column, $amount, $extra);
        // 零行受影响时没有可同步的扣减，保留共享值以免重复扣除。
        if ($res > 0) {
            // 回滚不会抵消 Redis 中的扣减，事务内先登记并等待外层提交。
            if (
                // 事务中的扣减不能立即对其他连接可见。
                $this->getConnection()->transactionLevel()
                // 延迟清理依赖模型的失效入口，先确认它实现了缓存契约。
                && $this instanceof CacheableInterface
            ) {
                // 复用事务失效队列，回滚时无需对缓存执行反向补偿。
                InvalidCacheManager::instance()->push($this);
            } elseif (empty($extra)) {
                // 处理器只有增量入口；单列扣减传负数，避免与数据库变化方向相反。
                // Only decrement a column's value.
                // 取回当前模型对应的管理器，让完整快照也能选择整行失效。
                /** @var Manager $manager */
                $manager = $this->getContainer()->get(Manager::class);
                // 统一走增量接口，传入负数使缓存变化与数据库扣减一致。
                $manager->increment($this->getKey(), $column, -$amount, static::class);
            } else {
                // 同一条 SQL 还改了其他属性，负增量不足以重现整行变化。
                // Update other columns, when decrement a column's value.
                $this->deleteCache();
            }
        }
        return $res;
    }

    /**
     * Create a new Model query builder for the model.
     * @param QueryBuilder $query 模型当前连接创建的底层查询
     * @return Builder 批量写、查询缓存或模型自定义构造器，模型由上层 newModelQuery 再绑定
     * @throws Throwable 应用父类的构造器工厂初始化失败
     * @prompt 应用父类可能在标准 Builder 上安装 onDelete。按工厂来源选择路径，用真实匹配行验证回调未丢失。
     */
    public function newModelBuilder($query): Builder
    {
        // query(true) 依赖批量写入前的主键探测，普通读取构造器无法代替该失效流程。
        if ($this->useCacheBuilder) {
            return new ModelCacheBuilder($query);
        }

        // 自定义工厂也可能给标准 Builder 实例安装删除回调。只接管框架原厂方法，不能按返回类型替换实例。
        static $usesDefaultFactory;
        // 首次通过声明类判断工厂来源并复用结论，避免每次构造查询都执行反射。
        $usesDefaultFactory ??= (new ReflectionMethod(parent::class, __FUNCTION__))
            ->getDeclaringClass()->getName() === Model::class;
        // 保留父工厂返回的原实例，重新构造会丢失已绑定的软删除或业务回调。
        if (! $usesDefaultFactory) {
            return parent::newModelBuilder($query);
        }
        return new QueryCacheBuilder($query);
    }

    /**
     * 删除当前模型隔离范围内的命名快照或标签分组，不回源、不影响主键缓存。
     * @param string|null $key 仅删除该名称指向的快照及其所有别名，省略时按标签并集删除
     * @param list<string> $tags 指定名称时作为任一匹配条件，省略名称时不能为空
     * @return bool 已确认失效或无条件目标已不存在时为真；绕过或条件未满足时为假
     * @throws QueryCacheInvalidArgumentException 缺少目标或名称、标签无效
     * @throws QueryCacheException 配置不兼容或无法确认删除
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws Throwable 模型初始化、连接解析或自定义作用域失败
     * @prompt 禁止空目标演变为整个隔离范围的删除。
     */
    public static function forgetCache(?string $key = null, array $tags = []): bool
    {
        QueryPlan::validateOptions($key, null, $tags);
        // 两个参数均省略时没有可限定的目标，必须在接触后端前拒绝，避免整组误删。
        if (
            // 未指定名称时只能通过标签限定删除范围。
            $key === null
            // 标签也为空就没有目标，禁止将空调用扩大为全部删除。
            && ! $tags
        ) {
            throw new QueryCacheInvalidArgumentException('A cache key or tags are required.');
        }
        // 从当前模型取得删除范围，不能仅凭名称跨连接或作用域查找目标。
        $context = QueryPlan::context(static::query());
        // 无法确认查询隔离范围时返回 false，禁止退回默认范围尝试删除。
        return $context !== null
            // 由已解析的管理器在该范围内处理名称或标签，保留其条件删除结果。
            && $context[0]->forget($context[1], null, $key, $tags);
    }

    /**
     * 按批量写入标志建立模型查询。
     * @param bool $cache 为真时启用批量写入主键失效逻辑
     * @return Builder<static> 已绑定模型及其全局作用域的构造器
     * @throws Throwable 连接解析、父类工厂或全局作用域注册失败
     * @prompt 调用者沿用 query(true) 选择批量写入失效；普通查询不能继承上次写入标志。
     */
    public function newQuery(bool $cache = false): Builder
    {
        $this->useCacheBuilder = $cache;
        return parent::newQuery();
    }

    /**
     * 按批量写入标志建立模型查询。
     * @param bool $cache 为真时启用批量写入主键失效逻辑
     * @return Builder<static> 已绑定模型及其全局作用域的构造器
     * @throws Throwable 模型启动或实例查询构造失败
     * @prompt 调用者沿用 query(true) 选择批量写入失效；普通查询不能继承上次写入标志。
     */
    public static function query(bool $cache = false): Builder
    {
        // 用实际子类创建查询，保证模型的连接和批量写入模式传递到实例工厂。
        return (new static())->newQuery($cache);
    }
}
