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

namespace Hyperf\ModelCache\Listener;

use Hyperf\Database\Events\TransactionCommitted;
use Hyperf\Event\Contract\ListenerInterface;
use Hyperf\ModelCache\InvalidCacheManager;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\SimpleCache\InvalidArgumentException as CacheInvalidArgumentException;
use RedisException;

/**
 * 在最外层事务提交后清理积压的模型主键缓存。
 * @prompt 内层提交仍可能回滚，检查事务深度后才能清理。
 */
class DeleteCacheInTransactionListener implements ListenerInterface
{
    /**
     * 列出当前监听器需要订阅的框架事件。
     * @return list<class-string> 交给事件分派器注册的类型
     * @prompt 事件类型决定回调执行时机，对照 process 的分支检查订阅范围。
     */
    public function listen(): array
    {
        return [
            TransactionCommitted::class,
        ];
    }

    /**
     * 仅在最外层提交时消费待删除的模型。
     * @param object $event 框架派发的事件实例
     * @return void
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws RedisException Redis 命令执行失败或连接中断
     * @prompt 保存点提交并不意味着事务成功，只有深度归零后才能消费失效队列。
     */
    public function process(object $event): void
    {
        // 只由提交事件触发延迟删除，不能将回滚或事务开始误作写入生效。
        if (! $event instanceof TransactionCommitted) {
            return;
        }

        // 保存点释放后仍可能整体回滚，等连接事务层级归零才处理缓存。
        if ($event->connection->transactionLevel() === 0) {
            // 使用写入时登记的同一队列，集中清理本次事务涉及的记录。
            InvalidCacheManager::instance()->delete();
        }
    }
}
