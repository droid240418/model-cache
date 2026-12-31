<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query\Store;

use InvalidArgumentException;

/**
 * 精确删除时标签只过滤当前目标；仅给标签时按并集失效。
 * @prompt 单独传标签按并集删除，精确目标附带标签时只过滤该条。
 */
final readonly class ForgetTarget
{
    /**
     * 拒绝空目标及两种精确定位方式混用。
     * @param string $scope 当前隔离范围摘要
     * @param string|null $fingerprint 构造器编译得到的查询指纹
     * @param string|null $name 模型静态接口传入的名称摘要
     * @param list<string> $tags 任一匹配即可的标签摘要
     * @return void
     * @throws InvalidArgumentException 缺少目标或同时指定名称和指纹
     * @prompt 没有精确目标时标签表示并集；传入指纹或名称后标签只作为匹配条件。
     */
    public function __construct(public string $scope, public ?string $fingerprint, public ?string $name, public array $tags)
    {
        // 名称与指纹只能择一定位，二者缺省时必须提供标签，避免无条件清空整个范围。
        if (
            // 指纹已能独立确定目标。
            ($fingerprint !== null
                // 同时提供名称会造成两种定位依据冲突。
                && $name !== null)
            // 没有指纹时才需要检查其他定位方式。
            || ($fingerprint === null
                // 名称也缺失时只剩按组删除。
                && $name === null
                // 至少提供一个标签才能限定失效范围。
                && ! $tags)
        ) {
            throw new \InvalidArgumentException('Invalid query deletion target.');
        }
    }
}
