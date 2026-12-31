<?php

declare(strict_types=1);

namespace Hyperf\ModelCache;

use Hyperf\Context\Context;
use Hyperf\Database\Model\Model;

/**
 * 按当前上下文、数据库连接和模型归集待提交的主键失效任务。
 * Per-transaction coroutine state; never shared with request child coroutines.
 * @prompt 多连接事务可以交错结束，只消费正在结束的连接。
 */
final class TransactionState
{
    /**
     * 合并本连接下同模型待失效的主键并去重。
     * @param string $connection 配置中的数据库连接名
     * @param class-string<Model> $class 目标模型类名
     * @param array<int|string> $ids 要处理的模型主键集合
     * @return void
     * @prompt 多次写同一主键只需一次失效，不能合并不同模型或连接下的同值主键。
     */
    public static function defer(string $connection, string $class, array $ids): void
    {
        $items = Context::get(self::class, []);
        // 同一主键在不同连接或模型下可能指向不同记录。只合并当前组，首次登记从空列表开始；去重后重排索引，提交时每个主键只清理一次。
        $items[$connection][$class] = array_values(array_unique(array_merge($items[$connection][$class] ?? [], $ids)));
        Context::set(self::class, $items);
    }
    /**
     * 取出并移除指定连接的待失效任务。
     * @param string $connection 配置中的数据库连接名
     * @return array<string,array> 按模型类分组的主键，没有任务时为空
     * @prompt 提交和回滚都要消费该连接的队列；最后一个连接结束时清理上下文。
     */
    public static function take(string $connection): array
    {
        $items = Context::get(self::class, []);
        // 没有待清理记录的连接也会收到事务事件，返回空集合让监听器跳过删除。
        $result = $items[$connection] ?? [];
        unset($items[$connection]);
        // 其他连接的事务可能尚未结束，保留它们的待处理主键，避免提前丢失失效任务。
        if ($items) {
            Context::set(self::class, $items);
        } else {
            // 最后一个连接已处理完，释放协程上下文，避免下次事务继承空队列。
            Context::destroy(self::class);
        }
        return $result;
    }
}
