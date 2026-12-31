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

use Hyperf\Support\Traits\StaticInstance;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\SimpleCache\InvalidArgumentException as CacheInvalidArgumentException;
use RedisException;

/**
 * 暂存事务中需要清除主键缓存的模型，供提交监听器消费。
 * @prompt 事务尚未提交时提前删除会让并发读取回填旧值。
 */
class InvalidCacheManager
{
    use StaticInstance;

    /**
     * @var CacheableInterface[]
     */
    protected array $models = [];

    /**
     * 登记事务提交后需要删除缓存的模型。
     * @param CacheableInterface $model 提供表名、主键及连接信息的模型
     * @return void
     * @prompt 同一事务可能连续修改多个模型，保留所有待处理对象直到外层提交。
     */
    public function push(CacheableInterface $model): void
    {
        $this->models[] = $model;
    }

    /**
     * 依次取出待失效模型并删除主键缓存。
     * @return void
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws RedisException Redis 命令执行失败或连接中断
     * @prompt 清理时逐个消费队列，核对已处理对象不会在下次提交时重复删除。
     */
    public function delete(): void
    {
        while ($model = array_pop($this->models)) {
            $model->deleteCache();
        }
    }
}
