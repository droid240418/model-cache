<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query\Store;

/**
 * 仅 Published 可提升至请求层。提交结果未知必须抛出存储异常，不能推断为许可过期。
 * @prompt 只有后端原子确认名称冲突才能报告改绑，不要事后重查推断。
 */
enum PublishResult
{
    case Published;
    case LeaseExpired;
    // 令牌已被替换或消失，无法断言是租期结束还是主动撤销。
    case Superseded;
    case TagInvalidated;
    // 名称已归属另一指纹。即使原令牌失效也要优先报告冲突。
    case KeyConflict;
    // 仍指向同一查询也可能发生解绑再绑定，旧许可不得越过代次变化。
    case BindingChanged;
    case CapacityExceeded;
}
