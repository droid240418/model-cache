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

use Closure;
use Hyperf\Collection\Arr;
use Hyperf\Database\Exception\QueryException;
use Hyperf\Database\Model\Builder;
use Hyperf\Database\Model\Collection;
use Hyperf\Database\Model\Relations\Relation;
use Hyperf\ModelCache\CacheableInterface;
use Hyperf\ModelCache\Exception\OperatorNotFoundException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\SimpleCache\InvalidArgumentException as CacheInvalidArgumentException;
use RedisException;
use Throwable;

/**
 * 识别可按主键批量读取的关联，其他关联交给原生 ORM。
 * @phpstan-consistent-constructor
 * @prompt 额外筛选可能改变可见行，无法证明等价时使用原生关联查询。
 */
class EagerLoaderBuilder extends Builder
{
    /**
     * 应用关联约束并将预加载结果匹配到父模型。
     * @param array $models 参与本次处理的模型集合
     * @param string $name 待匹配的关联名
     * @param Closure $constraints 对关联查询施加的限制
     * @return array 填入关联后的模型数组
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws QueryException 数据库执行模型查询失败
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws OperatorNotFoundException 批量读取或增量操作未注册对应的 Lua 操作器
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 关联约束可能增加筛选，应用后才能决定能否复用主键行。
     */
    protected function eagerLoadRelation(array $models, $name, Closure $constraints)
    {
        // First we will "back up" the existing where conditions on the query so we can
        // add our eager constraints. Then we will merge the wheres that were on the
        // query back to it in order that any where conditions might be specified.
        $relation = $this->getRelation($name);

        $relation->addEagerConstraints($models);

        $constraints($relation);

        // Once we have the results, we just match those back up to their parent models
        // using the relationship instance. Then we just return the finished arrays
        // of models which have been eagerly hydrated and are readied for return.
        // 先建立父模型的空关联再匹配查到的子项，未命中的父模型仍保留正确的关联形态。
        return $relation->match(
            $relation->initRelation($models, $name),
            $this->getEagerModels($relation),
            $name
        );
    }

    /**
     * 对符合主键条件的关联使用缓存，否则执行原生预加载。
     * @param Relation $relation 已应用预加载约束的关联实例
     * @return Collection 关联目标集合
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws QueryException 数据库执行模型查询失败
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws OperatorNotFoundException 批量读取或增量操作未注册对应的 Lua 操作器
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 有嵌套预加载时仍须装配子关联，额外过滤不能被主键读取绕过。
     */
    protected function getEagerModels(Relation $relation)
    {
        // 取出关系构造器最终的底层约束，避免只依据关联类型就绕过额外筛选条件。
        $wheres = $relation->getQuery()->getQuery()->wheres;
        $model = $relation->getModel();
        // 使用带表名的主键对照条件列，不能将同名外键当作目标模型主键。
        $column = sprintf('%s.%s', $model->getTable(), $model->getKeyName());

        // 模型支持缓存且条件可完整表达为主键集合时才替换原生预加载，否则保留关联查询。
        if (
            // 关联模型必须提供批量主键缓存入口。
            $model instanceof CacheableInterface
            // 额外过滤条件无法由主键缓存重现，必须通过查询形态检查。
            && $this->couldUseEagerLoad($wheres, $column)
        ) {
            // 只读取已验证条件中的主键，缺少值列表时按空集合处理，不能扩大到整表。
            $models = $model::findManyFromCache($wheres[0]['values'] ?? []);
            // If we actually found models we will also eager load any relationships that
            // have been specified as needing to be eager loaded, which will solve the
            // n+1 query issue for the developers to avoid running a lot of queries.
            // 先确认存在子模型再解析嵌套关联，空集合无法提供下一层的模型和作用域。
            if (
                // 空集合没有首个子模型，跳过下一级预加载。
                $models->count() > 0
                // 只有配置了嵌套关联才需要构建下一层查询，并保留取出的关联清单。
                && $with = $relation->getEagerLoads()
            ) {
                $first = $models->first();
                // 为子关系单独创建查询，避免父级约束泄漏到下一层加载。
                $self = (new static($this->query->newQuery()));
                // 先绑定子模型并注册其全局作用域，再应用嵌套关联，保持与原生查询一致的可见性。
                $builder = $first->registerGlobalScopes($self->setModel($first))->setEagerLoads($with);
                // 一次为整个子集合预加载关联，避免逐个模型访问关系时触发额外查询。
                $models = new Collection($builder->eagerLoadRelations($models->all()));
            }

            return $models;
        }

        return $relation->getEager();
    }

    /**
     * 检查关联查询是否只有受支持的主键集合条件。
     * @param array $wheres 关联查询的筛选条件
     * @param string $column 目标字段名
     * @return bool 可安全使用主键缓存时为真
     * @prompt 缓存只有主键信息，检查额外条件、非主键列与不支持的 ID 均回退至 ORM。
     */
    protected function couldUseEagerLoad(array $wheres, string $column): bool
    {
        // 先限定为唯一的主键 IN 条件，再校验值列表；任一步失败都走原生关联，不能忽略附加过滤。
        return count($wheres) === 1
            // 批量入口只支持正向集合匹配，不能把排除条件当成包含条件。
            && in_array(Arr::get($wheres[0], 'type'), ['In', 'InRaw'], true)
            // 只有关联模型的主键可直接定位缓存，普通外键仍需查库。
            && Arr::get($wheres[0], 'column') === $column
            // 逐个核对标识类型，不能只复放列表中可转换的部分。
            && $this->isValidValues($wheres[0]['values'] ?? []);
    }

    /**
     * 校验关联主键列表中的各项。
     * @param array $values 关联查询中的主键候选值
     * @return bool 全部符合主键匹配条件时为真
     * @prompt 缓存只有主键信息，检查额外条件、非主键列与不支持的 ID 均回退至 ORM。
     */
    protected function isValidValues(array $values): bool
    {
        foreach ($values as $value) {
            // 对象或复合值无法按普通主键安全展开，任一非法项都使整组回退。
            if (
                // 整数主键可直接参与批量匹配。
                ! is_int($value)
                // 字符串主键同样受支持，其他类型无法安全生成缓存键。
                && ! is_string($value)
            ) {
                return false;
            }
        }
        return true;
    }
}
