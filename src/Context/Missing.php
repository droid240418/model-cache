<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Context;

/**
 * 表示请求内已确认的主键缺失，供读取方区分未加载和负缓存。
 * @prompt 保留缺失与空属性数组之间的区别，避免重复回源。
 */
enum Missing
{
    case Record;
}
