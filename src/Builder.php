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
use Hyperf\ModelCache\Query\QueryCacheBuilder;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\SimpleCache\InvalidArgumentException as CacheInvalidArgumentException;
use Throwable;
use TypeError;

/**
 * query(true) 的批量写入入口，负责主键失效，查询结果仍需调用方显式清理。
 * @prompt 保留 query(true) 的批量失效语义，探测主键时不能消费查询快照。
 */
class Builder extends QueryCacheBuilder
{
    /**
     * 先定位受影响主键再执行批量删除。
     * @return mixed 无目标时为零，否则沿用原生删除回调的结果
     * @throws Throwable 主键探测、原生写入或后续失效操作失败
     * @throws CacheInvalidArgumentException 处理器拒绝主键缓存键
     * @throws ContainerExceptionInterface 构建主键管理器失败
     * @throws NotFoundExceptionInterface 应用容器缺少依赖项
     * @throws TypeError 应用尚未安装全局容器
     * @throws QueryException 执行主键探测或写入失败
     * @prompt 删除后已不能从表中查回受影响的主键，核对写前探测和空目标短路。
     */
    public function delete()
    {
        return $this->deleteCache(function () {
            return parent::delete();
        });
    }

    /**
     * 先定位受影响主键再执行批量更新。
     * @param array $values 批量写入的字段及新值
     * @return int 数据库影响的行数，无目标时为零
     * @throws Throwable 主键探测、原生写入或后续失效操作失败
     * @throws CacheInvalidArgumentException 处理器拒绝主键缓存键
     * @throws ContainerExceptionInterface 构建主键管理器失败
     * @throws NotFoundExceptionInterface 应用容器缺少依赖项
     * @throws TypeError 应用尚未安装全局容器
     * @throws QueryException 执行主键探测或写入失败
     * @prompt 更新可能改变原筛选条件，失效必须使用写前命中的主键。
     */
    public function update(array $values)
    {
        return $this->deleteCache(function () use ($values) {
            return parent::update($values);
        });
    }

    /**
     * 写入前获取受影响主键，操作完成后交给主键缓存管理器失效。
     * @template TResult
     * @param Closure():TResult $closure 原生更新或删除操作
     * @return TResult|0 没有目标时返回零，否则返回原操作结果
     * @throws Throwable 查询、写入或主键缓存清理异常直接向调用方传播
     * @throws CacheInvalidArgumentException 处理器拒绝主键缓存键
     * @throws ContainerExceptionInterface 构建主键管理器失败
     * @throws NotFoundExceptionInterface 应用容器缺少依赖项
     * @throws TypeError 应用尚未安装全局容器
     * @throws QueryException 执行主键探测或写入失败
     * @prompt 写前探测会克隆构造器。先清掉读取策略，避免用旧查询快照决定需要失效的主键集合。
     */
    protected function deleteCache(Closure $closure)
    {
        // 必须先消费选项再克隆，否则内部主键查询可能读取陈旧快照或误刷新同名查询。
        $this->options = null;
        $queryBuilder = clone $this;
        $primaryKey = $this->model->getKeyName();
        $ids = [];
        $models = $queryBuilder->get([$primaryKey]);
        foreach ($models as $model) {
            $ids[] = $model->{$primaryKey};
        }
        // 没有命中任何主键时直接报告零行，跳过写入回调与空批次失效。
        if (empty($ids)) {
            return 0;
        }

        $result = $closure();

        // 写入完成后才解析缓存管理器，避免探测阶段就触发额外服务构造。
        $manger = ApplicationContext::getContainer()->get(Manager::class);

        // 按写前收集的主键和实际模型类失效，写后原查询条件可能已经不再匹配。
        $manger->destroy($ids, get_class($this->model));

        return $result;
    }
}
