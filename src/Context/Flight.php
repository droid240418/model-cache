<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Context;

use Hyperf\Engine\Channel;
use RuntimeException;

/**
 * 为同一次主键或查询加载维护等待队列，唤醒仅表示应重新检查缓存状态。
 * @prompt 收到通知只代表状态改变，等待者必须重新检查索引。
 */
final class Flight
{
    public array $waiters = [];
    /**
     * 保存本次加载的所有者及开始版本。
     * @param int $owner 发起加载的协程编号
     * @param int $revision 开始加载时的失效版本
     * @return void
     * @prompt 等待期间主键版本可能改变，创建占位时固定版本和协程身份。
     */
    public function __construct(public readonly int $owner, public readonly int $revision)
    {
    }
    /**
     * 通知本次加载的所有等待者重新检查缓存状态。
     * @return void
     * @prompt 通道推送可能立即切换协程；调用方须先更新索引再通知等待者。
     */
    public function finish(): void
    {
        foreach ($this->waiters as $waiter) {
            $waiter->push(true, 0.01);
        }
        $this->waiters = [];
    }

    /**
     * 为当前等待者独立登记通知通道，超时退出时不撤销其他协程的加载权。
     * @param float $timeout 本次允许等待的剩余秒数
     * @return void
     * @throws RuntimeException 在期限内未收到加载结束通知
     * @prompt 以通道对象身份精确移除等待者，避免取消和超时后仍被后续 finish 通知。
     */
    public function wait(float $timeout): void
    {
        // 以通道对象身份精确移除等待者，避免取消和超时后仍被后续 finish 通知。
        $channel = new Channel(1);
        $id = spl_object_id($channel);
        $this->waiters[$id] = $channel;
        try {
            // 等待超时或通道关闭时无法确认发布完成，不能继续按命中读取。
            if ($channel->pop($timeout) === false) {
                throw new \RuntimeException('Timed out waiting for a cache load.');
            }
        } finally {
            unset($this->waiters[$id]);
        }
    }
}
