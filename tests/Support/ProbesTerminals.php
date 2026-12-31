<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Support;

use Hyperf\ModelCache\Query\QueryCacheManager;
use Throwable;

/**
 * 在测试构造器上记录原生终结调用。
 * P0 single-slot backing for the production terminal dispatch.
 * @phpstan-import-type QueryOptions from QueryCacheManager
 * @prompt 保持父类执行顺序和返回类型，避免探针改变被测行为。
 */
trait ProbesTerminals
{
    /**
     * 观察策略而不提前消费。
     * @return QueryOptions|null 未设置或已消费时为 null
     * @prompt 保持父类执行顺序和返回类型，避免探针改变被测行为。
     */
    public function pendingOptions(): ?array
    {
        return $this->options;
    }

    public ?array $slot = null;
    public int $loads = 0;
    public int $clears = 0;

    /**
     * 检查克隆或延迟读取后保留的名称。
     * @return string|null 匿名和未设置策略均返回 null
     * @prompt 保持父类执行顺序和返回类型，避免探针改变被测行为。
     */
    public function pendingKey(): ?string
    {
        // 选项已消费或匿名时都没有待用名称，探针不能为观察状态创建新选项。
        return $this->options['key'] ?? null;
    }

    /**
     * 替换生产存储，只统计通过原型检查的清理和加载。
     * @param string $method 外层终结方法
     * @param array $args 原生调用参数
     * @return mixed 由模型构造器完成水合的原生结果
     * @throws Throwable 被测读取或事件失败
     * @prompt 主键或页大小占用首位时投影后移；表达式投影直接交还原生方法。
     */
    protected function readQuery(string $method, array $args): mixed
    {
        $refresh = $this->options['refresh'];
        $this->options = null;
        // 主键或页大小占用首位时投影后移；表达式投影直接交还原生方法。
        $columns = $args[in_array($method, ['find', 'findMany', 'findOrFail', 'paginate', 'simplePaginate'], true) ? 1 : 0] ?? ['*'];
        // 单列临时包装成列表供逐项检查，调用原方法时仍传原始形态。
        foreach (is_array($columns) ? $columns : [$columns] as $column) {
            // 表达式可能改变最终投影，绕过捕获并保留原生查询行为。
            if (! is_string($column)) {
                return $this->{$method}(...$args);
            }
        }
        $probe = new TerminalProbe($this);
        // 刷新禁止复放，但要等探针确认未绕过后才能清空原槽。
        $probe->arm($refresh ? null : $this->slot);
        $result = $probe->run($method, $args, function () use ($refresh): void {
            // 只有进入实际加载后才清空旧槽，绕过的刷新不应影响上次结果。
            if ($refresh) {
                ++$this->clears;
                $this->slot = null;
            }
            // 空槽才代表需要回源，复放命中不能增加加载次数。
            if ($this->slot === null) {
                ++$this->loads;
            }
        });
        // 只有真正捕获的结果才能替换旧槽，普通绕过不能清掉已有快照。
        if ($probe->snapshot !== null) {
            $this->slot = $probe->snapshot;
        }
        return $result;
    }
}
