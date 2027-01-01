<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query\Store;

use Hyperf\ModelCache\Exception\QueryCacheSerializationException;

/**
 * 由查询发起方指定候选协议，禁止存储端根据载荷自行切换解码器。
 * @internal
 * @prompt 仅验证身份与可恢复性，不构造结果对象、修改绑定或触发回源。
 */
interface RegistrationValidator
{
    /**
     * 在提交任何新关联前核对完整候选。
     * @param string $payload 已通过目标字节上限的候选载荷
     * @param string $verification 当前目标的独立身份摘要
     * @return void
     * @throws QueryCacheSerializationException 身份、协议或数据不可接受
     * @prompt 返回仅表示该候选可读，后端提交前仍须复核代次。
     */
    public function validate(string $payload, string $verification): void;
}
