<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Context;

use Hyperf\Engine\Channel;
use Hyperf\Engine\Coroutine;
use RuntimeException;
use Throwable;

/**
 * 管理共享请求缓存的子协程，向等待者交付结果或异常。
 * @prompt 超时要撤销加载权，已处理的子任务异常不能在请求结束时重复抛出。
 */
final class RequestTask
{
    private Channel $completion;
    private bool $done = false;
    private bool $observed = false;
    private mixed $result = null;
    private ?\Throwable $error = null;
    private int $id;

    /**
     * 启动子协程并在结束时恢复先前的上下文。
     * @param RequestCacheState $state 当前请求状态
     * @param callable $callback 在请求范围内执行的回调
     * @param float $timeout 等待超时秒数
     * @return void
     * @prompt 子协程需要显式继承请求缓存范围，回调失败后仍需通知等待方并恢复原绑定。
     */
    public function __construct(private readonly RequestCacheState $state, callable $callback, private readonly float $timeout)
    {
        $this->completion = new Channel(1);
        // 记录子协程 ID 供取消时定位，同时显式绑定父请求状态以共享缓存。
        $this->id = Coroutine::create(function () use ($state, $callback): void {
            $previous = RequestScope::current();
            RequestScope::attach($state);
            try {
                $this->result = $callback();
            } catch (\Throwable $error) {
                // 保存原始异常交由等待方处理，仍需执行清理并通知父请求。
                $this->error = $error;
            } finally {
                RequestScope::attach($previous);
                $this->done = true;
                $this->completion->push(true, 0.01);
            }
        })->getId();
    }
    /**
     * 等待任务结束并标记结果已被调用方观察。
     * @return mixed 子任务回调的原始返回值
     * @throws RuntimeException 子任务超过等待时限
     * @throws Throwable 子任务失败时传播其原始异常
     * @prompt 等待超时后撤销加载权；主动等待已经处理的异常不能在范围退出时再次抛出。
     */
    public function await(): mixed
    {
        // 已结束的任务可直接取结果，避免重复等待时再次消费完成信号。
        if (
            // 已完成任务无需再次消费通道通知。
            ! $this->done
            // 仅未完成时才阻塞取信号，失败表示未能在期限内确认完成。
            && $this->completion->pop($this->timeout) === false
        ) {
            $this->observed = true;
            $this->cancel();
            throw new \RuntimeException('Request child coroutine timed out.');
        }
        $this->observed = true;
        // 完成通知只表示任务已退出，失败时必须把原异常传回等待方。
        if ($this->error) {
            throw $this->error;
        }
        return $this->result;
    }
    /**
     * 撤销仍在运行的子协程的加载权并请求取消。
     * @return void
     * @prompt 任务可能已自然结束，先检查存活状态，取消前撤销仍在使用的加载权。
     */
    public function cancel(): void
    {
        // 仅中止仍存活的未完成协程，避免对已经退出的任务重复发出取消请求。
        if (
            // 已完成任务保留原结果，不再发送取消。
            ! $this->done
            // 协程可能已自行退出，只有调度器仍持有该 ID 才能取消。
            && \Swoole\Coroutine::exists($this->id)
        ) {
            $this->state->cancelOwner($this->id);
            \Swoole\Coroutine::cancel($this->id);
        }
    }
    /**
     * 在范围退出时等待尚未被调用者观察的子任务。
     * Scope teardown propagates unobserved failures, not failures already handled by the caller.
     * @return void
     * @throws RuntimeException 子任务超过等待时限
     * @throws Throwable 子任务失败时传播其原始异常
     * @prompt 父范围负责传递未观察的子任务异常，不能重复传递已由 await 处理的失败。
     */
    public function join(): void
    {
        // 父请求只接管未观察的失败，调用方已处理的异常不能在退出时再次抛出。
        if (! $this->observed) {
            $this->await();
        }
    }
}
