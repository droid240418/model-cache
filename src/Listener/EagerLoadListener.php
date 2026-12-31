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

use Hyperf\Database\Model\Collection;
use Hyperf\Event\Contract\ListenerInterface;
use Hyperf\Framework\Event\BootApplication;
use Hyperf\ModelCache\EagerLoad\EagerLoader;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * 在框架启动期间为模型集合注册 loadCache 宏。
 * @prompt 宏调用时必须使用实际集合及调用方的关联约束。
 */
class EagerLoadListener implements ListenerInterface
{
    /**
     * 保留事件处理时解析依赖所需的容器。
     * @param ContainerInterface $container 提供应用服务的依赖容器
     * @return void
     * @prompt 集合宏由框架绑定到实际集合；保留调用时传入的关联约束。
     */
    public function __construct(protected ContainerInterface $container)
    {
    }

    /**
     * 列出当前监听器需要订阅的框架事件。
     * @return list<class-string> 交给事件分派器注册的类型
     * @prompt 事件类型决定回调执行时机，对照 process 的分支检查订阅范围。
     */
    public function listen(): array
    {
        return [
            BootApplication::class,
        ];
    }

    /**
     * 为模型集合注册通过缓存加载关联的宏。
     * @param object $event 框架派发的事件实例
     * @return void
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @prompt 集合宏由框架绑定到实际集合；保留调用时传入的关联约束。
     */
    public function process(object $event): void
    {
        $eagerLoader = $this->container->get(EagerLoader::class);
        Collection::macro('loadCache', function ($parameters) use ($eagerLoader) {
            $eagerLoader->load($this, $parameters);
        });
    }
}
