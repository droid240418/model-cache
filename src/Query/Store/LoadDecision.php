<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query\Store;

/**
 * 命中和加载许可互斥；两者都为空时调用方未取得发布权。
 * @prompt 竞争忙不等于取得加载许可，匿名回源不能据此写入。
 */
final readonly class LoadDecision
{
    /**
     * 只允许三个工厂构造协议状态。
     * @param StoredSnapshot|null $hit 可供解码的已发布结果
     * @param LoadPermit|null $permit 允许回源后条件发布的凭据
     * @return void
     * @prompt 只通过命中、加载或忙状态的工厂组合字段，防止同一决策同时包含快照和许可。
     */
    private function __construct(public ?StoredSnapshot $hit, public ?LoadPermit $permit)
    {
    }

    /**
     * 返回后端已确认关联的结果。
     * @param StoredSnapshot $snapshot 当前有效的快照
     * @return self 无需回源的命中状态
     * @prompt 已有结果不授予写权限；直接交由调用方解码，不应触发回源。
     */
    public static function hit(StoredSnapshot $snapshot): self
    {
        return new self($snapshot, null);
    }

    /**
     * 将预留交给回源者，未发布时由其负责释放。
     * @param LoadPermit $permit 当前加载者持有的许可
     * @return self 允许条件发布的加载状态
     * @prompt 冷读或刷新只有取得本次许可后才能发布，不能复用上次命中的关联状态。
     */
    public static function load(LoadPermit $permit): self
    {
        return new self(null, $permit);
    }

    /**
     * 报告加载竞争或候选代次变化。
     * @return self 要求登记关联时需在原截止时间内重试的状态
     * @prompt 其他加载者仍持有租约，调用方可以等待或按策略绕过，但不得抢写。
     */
    public static function busy(): self
    {
        return new self(null, null);
    }
}
