<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace HyperfTest\ModelCache\Stub;

use DateInterval;
use Hyperf\Database\Model\Model;
use Hyperf\ModelCache\Handler\HandlerInterface;
use Hyperf\ModelCache\Manager;

/**
 * 向测试暴露主键管理器的寿命选择逻辑。
 * @prompt 调用父实现以验证真实优先级。
 */
class ManagerStub extends Manager
{
    /**
     * 优先使用模型指定的寿命，省略时读取处理器配置。
     * @param Model $instance 用于解析寿命覆盖值的模型实例
     * @param HandlerInterface $handler 当前连接的缓存处理器
     * @return DateInterval|int 正常实体的缓存时间间隔或秒数
     * @prompt 模型可单独控制正常记录的寿命；只有 null 才回退至连接配置，缺失记录另有期限。
     */
    public function getCacheTTL(Model $instance, HandlerInterface $handler): DateInterval|int
    {
        return parent::getCacheTTL($instance, $handler);
    }
}
