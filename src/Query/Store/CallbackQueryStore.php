<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query\Store;

/**
 * 声明后端能原样存取闭包快照，补登记前调用目标校验器并原子复核代次。
 * @prompt 旧原子适配器不自动取得此能力，不能用探测性写入判断兼容性。
 */
interface CallbackQueryStore extends AtomicQueryCacheStore
{
}
