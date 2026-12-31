<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Contract;

use Hyperf\Database\Exception\QueryException;
use Hyperf\Database\Model\Model;
use LogicException;

/**
 * 向完整行加载器提供模型对应物理表的列清单。
 * @prompt 模型可见属性不能反映全部物理列，清单必须包含主键。
 */
interface CompleteRowMetadataProvider
{
    /**
     * 取得完整实体回源所需的物理列名。
     * @param Model $model 提供表名、主键及连接信息的模型
     * @return list<string> 包含主键的列清单
     * @throws LogicException 连接、列清单或属性类型不满足完整行要求
     * @throws QueryException 数据库执行模型查询失败
     * @prompt SELECT * 可能遗漏不可见列。按真实物理列回源，并验证结果包含主键。
     */
    public function columns(Model $model): array;
}
