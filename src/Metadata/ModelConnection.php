<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Metadata;

use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Database\ConnectionResolverInterface;
use Hyperf\Database\Model\Model;
use LogicException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use TypeError;

/**
 * 通过框架解析器和配置服务取得模型的有效连接身份。
 * ConnectionInterface deliberately omits config/getName; use the configured resolver contract.
 * @prompt 连接接口未承诺提供配置读取方法，默认连接应由解析器决定。
 */
final class ModelConnection
{
    /**
     * 优先使用模型指定连接，否则解析默认连接名。
     * @param Model $model 提供表名、主键及连接信息的模型
     * @return string 本次实际使用的数据库连接名
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws TypeError 应用尚未安装全局容器
     * @prompt 未显式指定连接的模型依赖解析器默认值，不能写死 default。
     */
    public static function name(Model $model): string
    {
        $name = $model->getConnectionName();
        // 模型显式连接优先，仅当未指定时才解析默认连接，确保元数据和主键查询使用相同数据库。
        return $name ?: ApplicationContext::getContainer()->get(ConnectionResolverInterface::class)->getDefaultConnection();
    }
    /**
     * 按有效连接名查找数据库配置。
     * @param Model $model 提供表名、主键及连接信息的模型
     * @return array 该连接的配置项
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws TypeError 应用尚未安装全局容器
     * @throws LogicException 连接、列清单或属性类型不满足完整行要求
     * @prompt 连接配置是隔离身份的一部分；缺失时拒绝复用其他数据源的缓存。
     */
    public static function config(Model $model): array
    {
        // 按实际连接名取配置作为隔离依据，不能仅凭表名跨连接复用列清单。
        $config = ApplicationContext::getContainer()->get(ConfigInterface::class)->get('databases.' . self::name($model));
        // 连接配置缺失时无法确认物理表身份，拒绝回填以免跨库命中。
        if (! is_array($config)) {
            throw new \LogicException('Model connection configuration is missing.');
        }
        return $config;
    }
}
