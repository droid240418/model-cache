<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Support;

/**
 * 保留真实模型事件，只在底层查询安装行捕获探针。
 * @prompt 重复读取不能复用上次被事件修改的模型实例。
 */
class ProbeEntity extends TestEntity
{
    /**
     * 复用当前连接，避免改变被测数据库和事务状态。
     * @return QueryProbe 可配对捕获与复放的底层查询
     * @prompt 自定义连接可能替换语法或结果处理器，不能从默认连接借用这些组件。
     */
    protected function newBaseQueryBuilder(): QueryProbe
    {
        // 替换底层取行入口但保留模型实际连接。
        return new QueryProbe($this->getConnection());
    }
}
