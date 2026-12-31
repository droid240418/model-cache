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

namespace Hyperf\ModelCache\EagerLoad;

use Hyperf\Database\Connection;
use Hyperf\Database\Exception\QueryException;
use Hyperf\Database\Model\Builder;
use Hyperf\Database\Model\Collection;
use Hyperf\Database\Model\Model;
use Hyperf\Database\Query\Builder as QueryBuilder;
use Hyperf\ModelCache\Exception\OperatorNotFoundException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\SimpleCache\InvalidArgumentException as CacheInvalidArgumentException;
use RedisException;
use Throwable;

/**
 * 为已有模型集合装配可使用主键缓存的关联预加载查询。
 * @prompt 关联读取沿用原模型连接，空集合不能触发无意义的回源。
 */
class EagerLoader
{
    /**
     * 为模型集合加载指定关联并回写到原实例。
     * @template TModel of Model
     * @param Collection<int, TModel> $collection 需要补齐关联的模型集合
     * @param array $relations 要加载的关联与约束
     * @return void
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws QueryException 数据库执行模型查询失败
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws OperatorNotFoundException 批量读取或增量操作未注册对应的 Lua 操作器
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 空集合没有可供解析的模型连接，验证跳过空集合且关联写回原有模型。
     */
    public function load(Collection $collection, array $relations): void
    {
        // 空集合没有首个模型可供推导关联，直接保留原集合并跳过查询。
        if ($collection->isNotEmpty()) {
            $first = $collection->first();
            // 以首个模型注册作用域后再附加关联，避免缓存来源的模型绕过原有过滤。
            $query = $first->registerGlobalScopes($this->newBuilder($first))->with($relations);
            // 将加载好的关联填回原集合，保留调用方持有的集合引用。
            $collection->fill($query->eagerLoadRelations($collection->all()));
        }
    }

    /**
     * 创建绑定首个模型的关联预加载构造器。
     * @param Model $model 提供表名、主键及连接信息的模型
     * @return Builder 可按主键批量取关联的构造器
     * @prompt 模型提供关联元数据，绑定原模型后才能正确解析关联名与外键。
     */
    protected function newBuilder(Model $model): Builder
    {
        // 使用模型所在连接构建专用预加载器，避免关联读取落到默认连接。
        $builder = new EagerLoaderBuilder($this->newBaseQueryBuilder($model));

        return $builder->setModel($model);
    }

    /**
     * 使用模型的连接、语法和结果处理器建立查询。
     * Get a new query builder instance for the connection.
     * @param Model $model 提供表名、主键及连接信息的模型
     * @return QueryBuilder 对应模型连接的底层查询
     * @prompt 自定义连接可能替换语法或结果处理器，不能从默认连接借用这些组件。
     */
    protected function newBaseQueryBuilder(Model $model): QueryBuilder
    {
        /** @var Connection $connection */
        $connection = $model->getConnection();

        // 查询语法和结果处理器都取自同一连接，防止驱动间编译或解析规则混用。
        return new QueryBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor());
    }
}
