<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Listener;

use Hyperf\Event\Contract\ListenerInterface;
use Hyperf\Framework\Event\BootApplication;
use Hyperf\ModelCache\Exception\QueryCacheConfigurationException;
use Hyperf\ModelCache\Query\QuerySettings;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * 启动时检查已启用的查询缓存，避免首个请求才发现存储能力不足。
 * @prompt 未启用共享存储时应用也应能在无 Redis 扩展的环境启动。
 */
final class QueryCacheBootListener implements ListenerInterface
{
    /**
     * 延迟到应用启动事件再解析可选服务。
     * @param ContainerInterface $container 当前应用的配置和适配器容器
     * @return void
     * @prompt 延后解析可选存储到启动校验阶段，关闭共享层时不应建立 Redis 连接。
     */
    public function __construct(private readonly ContainerInterface $container)
    {
    }

    /**
     * 只监听启动事件，模型写入不触发查询缓存失效。
     * @return list<class-string<BootApplication>> 需要注册的事件类型
     * @prompt 事件类型决定回调执行时机，对照 process 的分支检查订阅范围。
     */
    public function listen(): array
    {
        return [BootApplication::class];
    }

    /**
     * 校验配置，功能关闭时不解析共享客户端。
     * @param object $event 框架派发的应用启动事件
     * @return void
     * @throws QueryCacheConfigurationException 配置或存储能力不满足要求
     * @throws ContainerExceptionInterface 无法取得配置服务
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @prompt 配置错误应在启动阶段暴露，禁用时不应解析可选适配器。
     */
    public function process(object $event): void
    {
        $callback = QuerySettings::resolveCallback($this->container);
        // 两种查询共用同一后端，闭包能力包含原 ORM 要求，只需解析一次。
        if ($callback !== null) {
            QuerySettings::callbackStore($this->container, $callback['query']);
            return;
        }
        $config = QuerySettings::resolve($this->container);
        // 只有显式启用才校验后端能力，禁用状态不能因缺少可选存储而阻止启动。
        if ($config !== null) {
            QuerySettings::store($this->container, $config);
        }
    }
}
