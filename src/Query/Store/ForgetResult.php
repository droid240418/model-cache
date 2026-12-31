<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query\Store;

/**
 * 后端已确认的删除结果，用于判断是否撤销本地副本及在途加载。
 * @prompt 本地撤销必须依据后端确认的实际目标，避免误删改绑后的副本。
 */
final readonly class ForgetResult
{
    /**
     * 限制只有精确删除成功才携带实际指纹。
     * @param 'Deleted'|'Absent'|'FilterMismatch'|'TagsInvalidated' $status 已确认的处理结果
     * @param string|null $fingerprint 后端实际删除的查询指纹
     * @return void
     * @prompt 条件删除可能没有匹配；本地清理须区分后端确认删除的指纹与调用者猜测的指纹。
     */
    private function __construct(public string $status, public ?string $fingerprint = null)
    {
    }

    /**
     * 按后端实际归属定位本地撤销范围。
     * @param string $fingerprint 删除时关联的指纹
     * @return self 精确删除成功
     * @prompt 名称在两次请求间可能改绑，只撤销后端返回的实际指纹。
     */
    public static function deleted(string $fingerprint): self
    {
        return new self('Deleted', $fingerprint);
    }

    /**
     * 报告目标缺失，由调用方根据是否带过滤条件判定成功。
     * @return self 没有可删除的有效目标
     * @prompt 无条件删除应可重复执行；附带标签时目标不存在也就无法满足过滤条件。
     */
    public static function absent(): self
    {
        return new self('Absent');
    }

    /**
     * 保留未匹配任何指定标签的目标。
     * @return self 不应清理请求副本的过滤结果
     * @prompt 标签不匹配时目标仍有效，不能顺带清理本地副本。
     */
    public static function mismatch(): self
    {
        return new self('FilterMismatch');
    }

    /**
     * 确认组版本已失效，无需逐条枚举成员。
     * @return self 无法定位单一指纹的组删除结果
     * @prompt 标签可命中多个指纹，不能把这次失效缩减为删除某一个名称。
     */
    public static function tagsInvalidated(): self
    {
        return new self('TagsInvalidated');
    }
}
