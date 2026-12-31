<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Support;

use Hyperf\Database\Model\Relations\HasOne;
use Hyperf\Database\Query\Builder as QueryBuilder;

/**
 * 同时覆盖普通读取、批量写入与关系加载的链式探针模型。
 * @prompt 用同一张表对比普通与批量路径。
 */
final class ChainEntity extends ProbeEntity
{
    /**
     * 用同一主键触发独立的关联查询。
     * @return HasOne 指向普通测试模型的关系
     * @prompt 用同一张表对比普通与批量路径。
     */
    public function related(): HasOne
    {
        return $this->hasOne(TestEntity::class, 'id', 'id');
    }

    /**
     * 保留生产构造器选择条件，替换存储为可观测的单槽。
     * @param QueryBuilder $query 当前连接的底层查询
     * @return ChainProbe|BatchProbe 按批量写开关选择的探针
     * @prompt 用同一张表对比普通与批量路径。
     */
    public function newModelBuilder($query): ChainProbe|BatchProbe
    {
        // 按模型批量写开关选择对应探针，让同一组读取断言覆盖两种构造器。
        return $this->useCacheBuilder ? new BatchProbe($query) : new ChainProbe($query);
    }
}
