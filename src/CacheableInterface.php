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

namespace Hyperf\ModelCache;

use Hyperf\Database\Exception\QueryException;
use Hyperf\Database\Model\Collection;
use Hyperf\Database\Model\Model;
use Hyperf\ModelCache\Exception\CacheException;
use Hyperf\ModelCache\Exception\OperatorNotFoundException;
use LogicException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\SimpleCache\InvalidArgumentException as CacheInvalidArgumentException;
use RedisException;
use RuntimeException;
use Throwable;

/**
 * 定义模型对外提供的单条、批量主键读取以及失效和寿命策略。
 * @prompt 旧模型只实现主键协议，新增查询能力不能强迫它们实现新方法。
 */
interface CacheableInterface
{
    /**
     * 通过主键缓存读取并水合一条模型。
     * @param int|string $id 主键值
     * @return Model|null 命中的独立模型，记录缺失时为 null
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws CacheException 主键缓存处理器不接受本次操作或数据格式
     * @throws QueryException 数据库执行模型查询失败
     * @throws LogicException 连接、列清单或属性类型不满足完整行要求
     * @throws RuntimeException 请求任务取消、等待超时或快照写入失败
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 首次未命中与已确认缺失都会得到空值。用连续两次查询的 SQL 次数区分这两条路径。
     */
    public static function findFromCache($id): ?Model;

    /**
     * 按主键批量读取模型并跳过缺失行。
     * @param array<int|string> $ids 要处理的模型主键集合
     * @return Collection<int, Model> 实际存在的模型，无匹配时为空集合
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws CacheException 主键缓存处理器不接受本次操作或数据格式
     * @throws QueryException 数据库执行模型查询失败
     * @throws LogicException 连接、列清单或属性类型不满足完整行要求
     * @throws RuntimeException 请求任务取消、等待超时或快照写入失败
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @throws OperatorNotFoundException 批量读取或增量操作未注册对应的 Lua 操作器
     * @prompt 批量请求可能混有重复 ID 和缺失行。核对去重、返回顺序与负缓存，容器解析失败时不能返回空集合。
     */
    public static function findManyFromCache(array $ids): Collection;

    /**
     * 使当前模型的主键缓存失效。
     * @return bool 处理器确认删除或已登记延迟处理时为真，未处理时为假
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws RedisException Redis 命令执行失败或连接中断
     * @prompt 只清理当前主键，表级失效与显式查询分组由各自入口维护。
     */
    public function deleteCache(): bool;

    /**
     * 取得模型指定的主键缓存寿命。
     * @return int|null 秒数，null 表示沿用连接配置
     * @prompt 模型可单独控制正常记录的寿命；只有 null 才回退至连接配置，缺失记录另有期限。
     */
    public function getCacheTTL(): ?int;
}
