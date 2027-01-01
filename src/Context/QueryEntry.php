<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Context;

use Hyperf\ModelCache\Query\QuerySnapshot;

/**
 * 请求内一次加载的占位对象。索引中的对象身份代表本地发布权，只有填入快照后才能命中。
 * @internal
 * @prompt 并发删除后旧响应仍可能到达，必须用对象身份复核发布权。
 */
final class QueryEntry
{
    /** 闭包条目仅持有 v1 字节串，合法 null 也会编码为非空载荷。 */
    public QuerySnapshot|string|null $snapshot = null;

    /** 单调时钟的纳秒截止时间，尚未发布时为零。 */
    public int $expires = 0;

    /** 当前快照及关联计入请求预算的字节数。 */
    public int $bytes = 0;

    /** 后端明确拒绝登记时才允许恢复旧副本；提交结果未知时保持 false。 */
    public bool $registrationRejected = false;

    /** 共享关联尚未返回时发生组删除，迟到响应及先前副本均不得进入请求缓存。 */
    public bool $promotionBlocked = false;

    /**
     * 在可能让出协程的回源操作前固定加载身份。
     * @param string $scope 模型及连接的隔离范围摘要
     * @param string $verification 独立于定位指纹的查询校验摘要
     * @param Flight $flight 当前加载者及等待队列
     * @param list<string> $names 当前持有的名称摘要
     * @param list<string> $tags 当前关联的标签摘要
     * @return void
     * @prompt 同一指纹可被反复预留；每次加载创建独立对象，供异步返回时比对所有权。
     */
    public function __construct(
        public readonly string $scope,
        public readonly string $verification,
        public readonly Flight $flight,
        public array $names,
        public array $tags,
    ) {
    }
}
