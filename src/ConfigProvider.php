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

use Hyperf\ModelCache\Listener\DeleteCacheInTransactionListener;
use Hyperf\ModelCache\Listener\DeleteCacheListener;

/**
 * 向 Hyperf 注册缓存生命周期监听器及可发布的配置文件。
 * @prompt 监听器决定启动校验和事务边界，检查关闭可选后端时的容器启动。
 */
class ConfigProvider
{
    /**
     * 声明启动校验、请求生命周期和主键失效入口。
     * @return array{listeners:list<class-string>,publish:list<array{id:string,description:string,source:string,destination:string}>} 框架自动发现配置
     * @prompt 查询校验和主键删除独立注册，是否启用查询缓存由启动监听器读取应用配置决定。
     */
    public function __invoke(): array
    {
        // 查询校验和主键删除独立注册，是否启用查询缓存由启动监听器读取应用配置决定。
        return [
            'listeners' => [
                \Hyperf\ModelCache\Listener\QueryCacheBootListener::class,
                \Hyperf\ModelCache\Listener\RequestCacheListener::class,
                DeleteCacheListener::class,
                DeleteCacheInTransactionListener::class,
            ],
            'publish' => [
                [
                    'id' => 'model-cache-runtime',
                    'description' => 'Request entity cache and complete row loading.',
                    'source' => __DIR__ . '/../publish/model_cache.php',
                    'destination' => BASE_PATH . '/config/autoload/model_cache.php',
                ],
                [
                    'id' => 'config',
                    'description' => 'The config for database with model-cache.',
                    'source' => __DIR__ . '/../publish/databases.php',
                    'destination' => BASE_PATH . '/config/autoload/databases.php',
                ],
            ],
        ];
    }
}
