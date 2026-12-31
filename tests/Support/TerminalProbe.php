<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Support;

use Closure;
use Hyperf\Database\Model\Builder;
use Hyperf\Database\Query\Builder as QueryBuilder;
use Hyperf\ModelCache\Context\RequestScope;
use ReflectionException;
use ReflectionProperty;
use Throwable;

/**
 * Test the top-level boundary separately from the native Builder's nested calls.
 * P0 探针仅配对一次捕获和复放，不模拟查询指纹、共享缓存或失效。
 * @phpstan-type Capture array{rows?:list<array<string,mixed>>,total?:int}
 * @prompt 原型只用于验证假设，生产白名单以 QueryPlan 为准。
 */
final class TerminalProbe
{
    private const READS = ['first', 'firstOrFail', 'find', 'findOrFail', 'findMany', 'get', 'paginate', 'simplePaginate'];

    public ?array $snapshot = null;
    public ?string $bypass = null;
    public bool $pending = false;
    private ?array $replay = null;

    /**
     * 包装被测构造器，保留原生调用链。
     * @param Builder $builder 模型读取入口
     * @return void
     * @prompt 原型只用于验证假设，生产白名单以 QueryPlan 为准。
     */
    public function __construct(public Builder $builder)
    {
    }

    /**
     * 连同构造器一起复制，隔离查询条件和捕获状态。
     * @return void
     * @prompt 原型只用于验证假设，生产白名单以 QueryPlan 为准。
     */
    public function __clone()
    {
        $this->builder = clone $this->builder;
    }

    /**
     * 为下一次外层调用安排捕获或复放。
     * @param Capture|null $replay null 表示冷读，空数组用于检测意外复放
     * @return self 当前探针
     * @prompt 原型只用于验证假设，生产白名单以 QueryPlan 为准。
     */
    public function arm(?array $replay = null): self
    {
        $this->pending = true;
        $this->replay = $replay;
        return $this;
    }

    /**
     * 消费待用策略，通过安全检查后才在底层查询上安装捕获状态。
     * @param string $method 被测终结方法
     * @param array $arguments 原样转发的参数
     * @param (Closure():void)|null $beforeLoad 仅通过检查时执行的计数或清理回调
     * @return mixed 原生调用结果
     * @throws Throwable 请求失效、回调或原生查询失败
     * @throws ReflectionException 无法访问测试所需的框架成员
     * @prompt 在绕过判断前消费选项，防止未支持的操作把策略留给下一次调用。
     */
    public function run(string $method, array $arguments = [], ?\Closure $beforeLoad = null): mixed
    {
        // 在绕过判断前消费选项，防止未支持的操作把策略留给下一次调用。
        $armed = $this->pending;
        $replay = $this->replay;
        $this->pending = false;
        $this->replay = $this->snapshot = null;
        $builder = $this->builder;
        $query = $builder->getQuery();
        $this->bypass = null;
        // 未知构造器可能重写终结方法，绕过探针以保留其自定义分派。
        if (! in_array($builder::class, [Builder::class, \Hyperf\ModelCache\Query\QueryCacheBuilder::class, \Hyperf\ModelCache\Builder::class, ChainProbe::class, BatchProbe::class], true)) {
            $this->bypass = 'custom_builder';
            return $builder->{$method}(...$arguments);
        }
        // 仅已启用且可完整观测的简单读取才允许复放，事务、关联或作用域都会改变原生语义。
        if (
            // 未激活探针时保留原生分派。
            ! $armed
            // 只捕获有行快照契约的读取入口。
            || ! in_array($method, self::READS, true)
            // 底层必须能观测真实取行与计数。
            || ! $query instanceof QueryProbe
            // 全局作用域可能改变最终可见行。
            || (new ReflectionProperty(Builder::class, 'scopes'))->getValue($builder)
            // 关联还会执行额外查询，超出本探针的捕获范围。
            || $builder->getEagerLoads()
            // 事务中需要保留连接自己的可见性。
            || $query->getConnection()->transactionLevel() > 0
            // 替换表或使用别名时不能假定模型字段仍然对应。
            || $query->from !== $builder->getModel()->getTable()
            // 复杂语句交给原生路径，避免探针改变被测行为。
            || ! self::simple($query)
        ) {
            return $builder->{$method}(...$arguments);
        }

        $state = RequestScope::current();
        $state?->assertActive();
        $beforeLoad?->__invoke();
        $query->capture = [];
        $query->replay = $replay;
        try {
            $result = $builder->{$method}(...$arguments);
            $state?->assertActive();
            // 热读沿用传入快照，冷读才采用刚捕获的行，避免用空捕获覆盖有效结果。
            $this->snapshot = $replay ?? $query->capture;
            return $result;
        } finally {
            $query->capture = $query->replay = null;
        }
    }

    /**
     * 递归检查原型能够复放的查询结构。
     * @param QueryBuilder $query 底层查询或嵌套条件
     * @return bool 所有层都在原型白名单内时为真
     * @prompt 这里只判断复放是否会跳过锁、连接选择或改变结果结构，不代替生产编译器。
     */
    private static function simple(QueryBuilder $query): bool
    {
        // 这里只判断复放是否会跳过锁、连接选择或改变结果结构，不代替生产编译器。
        if (
            // 探针复放无法取得数据库锁。
            $query->lock !== null
            // 指定写库时必须实际读取。
            || $query->useWritePdo
            // 分组可能改变分页计数。
            || $query->groups
            // 连接表可能出现同名列。
            || $query->joins
            // 联合分支可能带有独立绑定。
            || $query->unions
            // 分组后筛选无法按普通行约束处理。
            || $query->havings
            // 统计结果不能作为模型行水合。
            || $query->aggregate
            // 去重可能改变探针观察到的行数。
            || $query->distinct
        ) {
            return false;
        }
        foreach ((array) $query->columns as $column) {
            // 表达式投影的结果不能仅根据列名还原，整次读取回退到原生路径。
            if (! is_string($column)) {
                return false;
            }
        }
        foreach ((array) $query->orders as $order) {
            // 原始排序片段可能含额外绑定，只有确定的列名排序适合该探针。
            if (
                // 缺少普通排序列时不能推导排序语义。
                ! is_string($order['column'] ?? null)
                // 原始排序可能包含额外绑定，需要实际执行。
                || isset($order['sql'])
            ) {
                return false;
            }
        }
        foreach ($query->wheres as $where) {
            // 条件分组必须递归检查，避免在嵌套层中漏掉不支持的查询形态。
            if ($where['type'] === 'Nested') {
                // 子条件不符合复放限制时连同外层一起绕过，不能只忽略其中一项。
                if (! self::simple($where['query'])) {
                    return false;
                }
                continue;
            }
            // 原型的 Between 不匹配 Hyperf 实际的 between，范围缓存由 QueryStoreTest 走生产路径验证。
            if (
                // 只观察探针已覆盖的条件类型。
                ! in_array($where['type'], ['Basic', 'In', 'NotIn', 'Null', 'NotNull', 'Between'], true)
                // 表达式列可能有额外参数，不能按普通列处理。
                || ! is_string($where['column'] ?? null)
            ) {
                return false;
            }
            // 统一检查多值、单值和无值条件，空判断使用 null 占位。
            foreach ($where['values']
                // 单值条件与列表采用相同的逐项检查。
                ?? [$where['value']
                    // IS NULL 等条件无需绑定，不能因缺少值槽而误判。
                    ?? null] as $value) {
                // 该探针只覆盖标量绑定，遇到对象或嵌套列表时保留数据库处理。
                if (
                    // 空值可以直接参与数据库条件。
                    $value !== null
                    // 其他绑定只接受标量，避免探针代替驱动转换对象。
                    && ! is_scalar($value)
                ) {
                    return false;
                }
            }
        }
        return true;
    }
}
