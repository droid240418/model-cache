<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Context;

use Hyperf\Context\Context;
use Hyperf\Engine\Coroutine;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * 为 HTTP、队列和 CLI 建立并释放请求缓存范围，允许子协程显式共享。
 * @prompt 长驻 Worker 会复用进程，异常退出及嵌套调用都要恢复上层上下文。
 */
final class RequestScope
{
    /**
     * 查找当前执行上下文绑定的请求状态。
     * @return RequestCacheState|null 范围未建立时为 null
     * @prompt 普通 CLI 可能没有请求范围，取值时不要隐式创建长寿命状态。
     */
    public static function current(): ?RequestCacheState
    {
        return Context::get(self::class);
    }
    /**
     * 绑定或移除当前上下文的请求状态，供范围切换时使用。
     * Internal attachment; callers should use run()/spawn().
     * @param ?RequestCacheState $state 要绑定的请求状态，null 表示解除绑定
     * @return void
     * @prompt 嵌套请求退出时应恢复原绑定；没有父范围时直接移除上下文条目。
     */
    public static function attach(?RequestCacheState $state): void
    {
        // 无父范围可恢复时移除绑定，避免复用协程读到上个请求的状态。
        if ($state === null) {
            Context::destroy(self::class);
        } else {
            // 嵌套请求结束后恢复原对象，让外层继续使用自己的缓存和在途任务。
            Context::set(self::class, $state);
        }
    }
    /**
     * 建立独立请求范围，等待子任务并在退出时恢复上层状态。
     * @param callable $callback 在请求范围内执行的回调
     * @param int $limit 可保留的最大条目数
     * @param float $timeout 等待超时秒数
     * @return mixed 请求回调的返回值
     * @throws InvalidArgumentException 请求容量或等待时限不为正数
     * @throws RuntimeException 子任务超过等待时限
     * @throws Throwable 请求回调或未观察的子任务异常原样传播
     * @prompt 嵌套范围与协程异常都可能提前退出。检查 finally 恢复父范围并清理未完成任务。
     */
    public static function run(callable $callback, int $limit = 1000, float $timeout = 5.0): mixed
    {
        $previous = self::current();
        $state = new RequestCacheState($limit, $timeout);
        self::attach($state);
        try {
            $result = $callback();
            foreach ($state->children as $child) {
                $child->join();
            }
            return $result;
        } finally {
            $state->close();
            foreach ($state->children as $child) {
                $child->cancel();
            }
            self::attach($previous);
        }
    }
    /**
     * 启动共享当前请求状态的受管子协程。
     * @param callable $callback 在请求范围内执行的回调
     * @param float $timeout 等待超时秒数
     * @return RequestTask 可等待或取消的任务
     * @throws LogicException 当前不在已绑定请求范围的协程内
     * @prompt 并发读取需要共享同一状态。没有协程或未建立请求范围时不能启动受管任务。
     */
    public static function spawn(callable $callback, float $timeout = 5.0): RequestTask
    {
        $state = self::current();
        // 缺少绑定或当前不在协程内都无法管理子任务的生命周期，启动前直接拒绝。
        if (
            // 未建立请求范围时无法托管子任务。
            ! $state
            // 非协程环境没有可继承的调度上下文。
            || Coroutine::id() <= 0
        ) {
            throw new \LogicException('spawn requires a coroutine request scope.');
        }
        return $state->children[] = new RequestTask($state, $callback, $timeout);
    }
    /**
     * 推进当前请求的主键失效版本并释放旧条目。
     * @return void
     * @prompt 主键写入不掌握查询依赖，不能据此清除显式查询快照或标签。
     */
    public static function invalidate(): void
    {
        // 请求外的写入没有本地副本需要撤销，不应为失效操作创建新范围。
        self::current()?->invalidate();
    }
}
