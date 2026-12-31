<?php

declare(strict_types=1);

namespace Hyperf\ModelCache;

use Hyperf\Database\Exception\QueryException;
use Hyperf\Database\Model\Model;
use Hyperf\ModelCache\Contract\CompleteRowMetadataProvider;
use LogicException;

/**
 * 为增强主键缓存按真实列清单加载原始属性，标记缺失主键。
 * @prompt 局部投影不能充当完整实体，检查不可见列、空值和缺失行。
 */
final class CompleteRowLoader
{
    /**
     * 注入独立的物理列元数据来源。
     * @param CompleteRowMetadataProvider $metadata 提供表的完整物理列清单
     * @return void
     * @prompt 注入列提供者是为了覆盖不可见列，不能从模型已有属性反推完整列集合。
     */
    public function __construct(private CompleteRowMetadataProvider $metadata)
    {
    }
    /**
     * 取得完整实体回源所需的物理列名。
     * @param Model $model 提供表名、主键及连接信息的模型
     * @return list<string> 包含主键的列清单
     * @throws LogicException 连接、列清单或属性类型不满足完整行要求
     * @throws QueryException 数据库执行模型查询失败
     * @prompt SELECT * 可能遗漏不可见列。按真实物理列回源，并验证结果包含主键。
     */
    public function columns(Model $model): array
    {
        return $this->metadata->columns($model);
    }
    /**
     * 批量查询完整列并拒绝不完整或非标量的原始属性。
     * @param Model $model 提供表名、主键及连接信息的模型
     * @param array<int|string> $ids 要处理的模型主键集合
     * @return array<array-key,array|null> 按主键索引的快照，缺失行映射到 null
     * @throws LogicException 连接、列清单或属性类型不满足完整行要求
     * @throws QueryException 数据库执行模型查询失败
     * @prompt 批量参数中可能同时存在有效和缺失主键，检查每个 ID 都有对应项且缺列时整批拒绝。
     */
    public function loadMany(Model $model, array $ids): array
    {
        $columns = $this->columns($model);
        // 按模型主键批查，显式限定每个物理列以包含星号投影可能遗漏的不可见列。
        $models = $model->newQuery()->whereIn($model->getKeyName(), $ids)->get(array_map($model->qualifyColumn(...), $columns));
        // 先按规范化主键填入缺行标记，再以实际结果覆盖，保证每个输入都有对应项。
        $result = array_fill_keys(array_map(strval(...), $ids), null);
        foreach ($models as $entity) {
            $attributes = $entity->getRawOriginal();
            // 少一列也不能当作完整快照发布，拒绝整批以免后续命中缺失属性。
            if (array_diff($columns, array_keys($attributes))) {
                throw new \LogicException('Incomplete row returned by model query.');
            }
            foreach ($attributes as $value) {
                // 非标量值可能依赖当前进程或模型转换，不能当作数据库原始值跨请求复放。
                if (
                    // 标量可以直接作为数据库原始属性保存。
                    ! is_scalar($value)
                    // SQL NULL 也是合法字段值，只拒绝其余复合类型。
                    && $value !== null
                ) {
                    throw new \LogicException('Only raw scalar/null attributes can be cached.');
                }
            }
            $result[(string) $entity->getKey()] = $attributes;
        }
        return $result;
    }
}
