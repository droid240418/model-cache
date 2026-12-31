<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Listener;

use Hyperf\Database\Events\TransactionBeginning;
use Hyperf\Database\Events\TransactionCommitted;
use Hyperf\Database\Events\TransactionRolledBack;
use Hyperf\Database\Model\Events\Deleted;
use Hyperf\Database\Model\Events\Deleting;
use Hyperf\Database\Model\Events\Saved;
use Hyperf\Database\Model\Events\Saving;
use Hyperf\Event\Contract\ListenerInterface;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Manager;
use Hyperf\ModelCache\TransactionState;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\SimpleCache\InvalidArgumentException as CacheInvalidArgumentException;
use RedisException;

/**
 * 在模型写入和事务边界清理请求主键副本并处理延迟失效。
 * @prompt 提交和回滚的共享失效不同，分别验证嵌套事务与多连接场景。
 */
final class RequestCacheListener implements ListenerInterface
{
    /**
     * 保留事件处理时解析依赖所需的容器。
     * @param ContainerInterface $container 解析主键管理器的应用容器
     * @return void
     * @prompt 监听器实例可能跨请求复用，通过容器解析服务，待失效主键放在当前上下文。
     */
    public function __construct(private ContainerInterface $container)
    {
    }
    /**
     * 列出当前监听器需要订阅的框架事件。
     * @return list<class-string> 交给事件分派器注册的类型
     * @prompt 事件类型决定回调执行时机，对照 process 的分支检查订阅范围。
     */
    public function listen(): array
    {
        return [Saving::class, Saved::class, Deleting::class, Deleted::class,
            TransactionBeginning::class, TransactionCommitted::class, TransactionRolledBack::class];
    }
    /**
     * 根据写入与事务事件撤销请求副本并处理延迟失效队列。
     * @param object $event 框架派发的事件实例
     * @return void
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws RedisException Redis 命令执行失败或连接中断
     * @prompt 回滚也要清掉事务期间的请求副本，但不能将回滚的主键作为已提交写入处理。
     */
    public function process(object $event): void
    {
        RequestScope::invalidate();
        // 保存和删除都可能改变主键对应的行，事务生命周期事件本身没有单个目标模型。
        if (
            // 保存后可能需要撤销旧实体或此前的缺行标记。
            $event instanceof Saved
            // 删除后必须撤销仍指向旧记录的副本。
            || $event instanceof Deleted
        ) {
            $model = $event->getModel();
            // 只有接入主键缓存且写入尚未提交时需要登记，避免提前清理共享值。
            if (
                // 只有缓存模型提供提交后失效所需的主键协议。
                $model instanceof \Hyperf\ModelCache\CacheableInterface
                // 未提交写入需要排队，普通写入不进入事务队列。
                && $model->getConnection()->transactionLevel() > 0
            ) {
                // 使用解析后的连接名隔离队列，同值主键在不同模型下要分别失效。
                TransactionState::defer(\Hyperf\ModelCache\Metadata\ModelConnection::name($model), $model::class, [$model->getKey()]);
            }
        }
        // 嵌套提交仍有外层事务可以回滚，只在最外层提交完成后消费本连接的队列。
        if (
            // 仅提交事件意味着写入可能已对其他连接可见。
            $event instanceof TransactionCommitted
            // 释放内层保存点仍可能回滚，最外层结束才清理共享键。
            && $event->connection->transactionLevel() === 0
        ) {
            $pending = TransactionState::take((string) $event->connectionName);
            $manager = $this->container->get(Manager::class);
            foreach ($pending as $class => $ids) {
                $manager->destroy($ids, $class);
            }
        }
        // 新外层事务开始时丢弃残留任务，进入保存点则继续保留外层已有的登记。
        if (
            // 新事务开始时需要检查是否残留上次任务。
            $event instanceof TransactionBeginning
            // 只在最外层初始化，不能丢弃进入保存点前的登记。
            && $event->connection->transactionLevel() === 1
        ) {
            TransactionState::take((string) $event->connectionName);
        }
        // 完整回滚后没有新值需要发布，丢弃本连接队列；局部回滚不能清掉外层任务。
        if (
            // 回滚意味着本轮写入可能已经撤销。
            $event instanceof TransactionRolledBack
            // 仅完整回滚才丢弃整条连接队列，局部回滚保留外层任务。
            && $event->connection->transactionLevel() === 0
        ) {
            TransactionState::take((string) $event->connectionName);
        }
    }
}
