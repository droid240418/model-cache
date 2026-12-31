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

namespace Hyperf\ModelCache\Handler;

/**
 * 定义传统处理器对缺失主键的占位编码、识别和移除操作。
 * @prompt 批量读取要跳过已确认缺失的主键，不能把占位字段交给模型。
 */
interface DefaultValueInterface
{
    /**
     * 用主键值构造负缓存占位。
     * @param mixed $primaryValue 记录缺失的主键值
     * @return array 可与正常属性区分的缺失标记
     * @prompt 缺失标记要携带主键，避免批量读取将已确认缺失项重新加入回源列表。
     */
    public function defaultValue(mixed $primaryValue): array;

    /**
     * 检测读取结果是否仅含缺失标记。
     * @param array $data 处理器返回的原始字段或标记
     * @return bool 是负缓存时为真
     * @prompt 缺失标记要携带主键，避免批量读取将已确认缺失项重新加入回源列表。
     */
    public function isDefaultValue(array $data): bool;

    /**
     * 从负缓存标记提取原主键。
     * @param array $data 处理器返回的原始字段或标记
     * @return mixed 标记携带的主键值
     * @prompt 批量响应可能省略未命中的位置，必须从占位本身恢复主键。
     */
    public function getPrimaryValue(array $data): mixed;

    /**
     * 移除内部标记后再交给模型水合。
     * @param array $data 处理器返回的原始字段或标记
     * @return array 去除标记后的属性
     * @prompt 内部字段只用于区分负缓存，水合前移除且不得修改真实属性。
     */
    public function clearDefaultValue(array $data): array;
}
