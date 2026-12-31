<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Support;

use Hyperf\Collection\Collection;
use Hyperf\Database\Query\Builder;
use LogicException;

/**
 * 记录底层查询执行并提供可观察的复放入口。
 * P0 only: one explicitly paired capture/replay, no lookup or shared cache.
 * @prompt 分别计算计数与取行次数，不能把分页视为一条 SQL。
 */
final class QueryProbe extends Builder
{
    public ?array $capture = null;
    public ?array $replay = null;
    public array $calls = [];

    /**
     * 在模型水合前保存原始字段，复放时重建底层行对象。
     * @param array|string $columns 原查询投影
     * @return Collection<int,object> 交给模型构造器的行集
     * @throws LogicException 复放时缺失取行记录
     * @prompt 必须在 retrieved 事件改写属性前截取，才能在复放时重新执行事件。
     */
    public function get($columns = ['*']): Collection
    {
        // Observe the native call path only in the fixture, never for routing.
        // 只保留模型构造器栈帧，再提取方法名并反转为入口到取行的顺序，避免把调用参数带入断言。
        $this->calls[] = array_reverse(array_column(array_filter(
            debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12),
            static fn (array $frame): bool => ($frame['class'] ?? '') === \Hyperf\Database\Model\Builder::class
        ), 'function'));
        // 已提供快照时跳过 SQL，从原始行重建数据库层返回的对象集合。
        if ($this->replay !== null) {
            // 空行列表代表合法空结果，缺少行字段则说明捕获不完整，不能默默回源。
            $rows = $this->replay['rows'] ?? throw new LogicException('Missing captured rows');
            // 先恢复连续索引再逐行还原对象，保持底层集合与原生查询的返回形态一致。
            return new Collection(array_map(self::restoreRow(...), array_values($rows)));
        }

        // 必须在 retrieved 事件改写属性前截取，才能在复放时重新执行事件。
        $rows = parent::get($columns);
        // 只有探针启用时才复制原始行，普通读取不应修改捕获状态。
        if ($this->capture !== null) {
            // 将结果集合逐行转为属性数组，避免模型事件稍后修改同一对象。
            $this->capture['rows'] = array_map(static fn (object $row): array => (array) $row, $rows->all());
        }
        return $rows;
    }

    /**
     * 单独记录分页统计，兼容总数为零时不取行的路径。
     * @param array $columns 参与统计的列
     * @return int 匹配行数
     * @throws LogicException 复放缺少总数
     * @prompt 零是合法总数，只有字段缺失或为 null 才表示捕获不完整。
     */
    public function getCountForPagination($columns = ['*'])
    {
        // 零是合法总数，只有字段缺失或为 null 才表示捕获不完整。
        if ($this->replay !== null) {
            // 已确认的总数零必须直接返回，只有缺少统计值时才拒绝复放。
            return $this->replay['total'] ?? throw new LogicException('Missing captured total');
        }
        $total = parent::getCountForPagination($columns);
        // 即使原生分页因空表跳过取行，已启用的探针仍要保存计数结果。
        if ($this->capture !== null) {
            $this->capture['total'] = $total;
        }
        return $total;
    }

    /**
     * 恢复原生连接返回的对象形态。
     * @param array $row 原始列名到字段值的映射
     * @return object 尚未水合的行
     * @prompt 分别计算计数与取行次数，不能把分页视为一条 SQL。
     */
    private static function restoreRow(array $row): object
    {
        return (object) $row;
    }
}
