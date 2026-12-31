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

use Hyperf\Database\Model\Events\Deleted;
use Hyperf\Database\Model\Events\Event;
use Hyperf\Database\Model\Events\Saved;
use Hyperf\Event\Contract\ListenerInterface;
use Hyperf\ModelCache\CacheableInterface;
use Hyperf\ModelCache\InvalidCacheManager;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\SimpleCache\InvalidArgumentException as CacheInvalidArgumentException;
use RedisException;

/**
 * 监听模型保存和删除，决定立即失效或登记提交后清理。
 * @prompt 写入只负责主键缓存，查询标签由业务显式失效。
 */
class DeleteCacheListener implements ListenerInterface
{
    /**
     * 列出当前监听器需要订阅的框架事件。
     * @return list<class-string> 交给事件分派器注册的类型
     * @prompt 事件类型决定回调执行时机，对照 process 的分支检查订阅范围。
     */
    public function listen(): array
    {
        return [
            Deleted::class,
            Saved::class,
        ];
    }

    /**
     * 根据模型和事务状态删除或登记主键缓存失效。
     * @param object $event 框架派发的事件实例
     * @return void
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws RedisException Redis 命令执行失败或连接中断
     * @prompt 事务内保存的模型可能回滚，分别核对提交前与提交后共享主键的可见性。
     */
    public function process(object $event): void
    {
        // 仅模型事件提供目标实体，其他事件不能据此决定需要失效的主键。
        if (! $event instanceof Event) {
            return;
        }

        $model = $event->getModel();
        // 未接入缓存接口的模型没有约定的删除入口，保留其原有写入行为。
        if (! $model instanceof CacheableInterface) {
            return;
        }

        // 事务提交前删除会使其他请求回填旧行，先登记到延迟失效队列。
        if ($model->getConnection()->transactionLevel() > 0) {
            // 复用当前上下文的失效管理器，保证提交监听器能取到这次写入的模型。
            InvalidCacheManager::instance()->push($model);
            return;
        }

        $model->deleteCache();
    }
}
