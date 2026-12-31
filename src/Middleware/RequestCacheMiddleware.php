<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Middleware;

use Hyperf\Contract\ConfigInterface;
use Hyperf\ModelCache\Context\RequestScope;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * 将启用请求缓存的 HTTP 处理过程包在独立请求范围内。
 * @prompt Worker 会处理多个请求，异常响应也必须释放已建立的范围。
 */
final class RequestCacheMiddleware implements MiddlewareInterface
{
    /**
     * 注入请求层开关所在的配置服务。
     * @param ConfigInterface $config 决定是否启用请求范围的应用配置
     * @return void
     * @prompt 由应用配置选择是否建立范围，不要在中间件实例上长期持有某个请求的状态。
     */
    public function __construct(private ConfigInterface $config)
    {
    }
    /**
     * 按配置为下游请求建立独立缓存范围。
     * @param ServerRequestInterface $request 当前 HTTP 请求
     * @param RequestHandlerInterface $handler 处理当前请求的下游服务
     * @return ResponseInterface 下游处理器返回的响应
     * @throws Throwable 下游处理器或请求子任务失败
     * @prompt 由应用配置选择是否建立范围，不要在中间件实例上长期持有某个请求的状态。
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // 请求缓存默认关闭，直接交给下游处理，避免为旧应用建立额外状态。
        if (! $this->config->get('model_cache.context.enabled', false)) {
            return $handler->handle($request);
        }
        // 将下游处理与本次容量、等待限制绑定到同一范围，响应或异常退出后统一释放。
        return RequestScope::run(
            static fn () => $handler->handle($request),
            $this->config->get('model_cache.context.max_entries', 1000),
            $this->config->get('model_cache.context.wait_timeout', 5.0),
        );
    }
}
