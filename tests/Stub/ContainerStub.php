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
use Hyperf\Codec\Packer\PhpSerializerPacker;
use Hyperf\Config\Config;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Coroutine\Waiter;
use Hyperf\Database\ConnectionResolverInterface;
use Hyperf\Database\Connectors\ConnectionFactory;
use Hyperf\Database\Connectors\MySqlConnector;
use Hyperf\Database\Events\QueryExecuted;
use Hyperf\Database\Events\TransactionCommitted;
use Hyperf\Database\Model\Events\Deleted;
use Hyperf\Database\Model\Events\Saved;
use Hyperf\DbConnection\Collector\TableCollector;
use Hyperf\DbConnection\ConnectionResolver;
use Hyperf\DbConnection\Db;
use Hyperf\DbConnection\Frequency;
use Hyperf\DbConnection\Pool\DbPool;
use Hyperf\DbConnection\Pool\PoolFactory;
use Hyperf\Di\Container;
use Hyperf\Event\EventDispatcher;
use Hyperf\Event\ListenerProvider;
use Hyperf\Framework\Logger\StdoutLogger;
use Hyperf\ModelCache\EagerLoad\EagerLoader;
use Hyperf\ModelCache\Handler\RedisHandler;
use Hyperf\ModelCache\Handler\RedisStringHandler;
use Hyperf\ModelCache\Listener\DeleteCacheInTransactionListener;
use Hyperf\ModelCache\Listener\DeleteCacheListener;
use Hyperf\ModelCache\Manager;
use Hyperf\ModelCache\Redis\LuaManager;
use Hyperf\Pool\Channel;
use Hyperf\Pool\PoolOption;
use Hyperf\Redis\Pool\RedisPool;
use Hyperf\Redis\RedisProxy;
use LogicException;
use Mockery;
use Mockery\MockInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LogLevel;
use Throwable;

/**
 * 为上游集成用例组装隔离的数据库、Redis 和事件服务。
 * @prompt 测试只允许访问显式启用的可丢弃实例。
 */
class ContainerStub
{
    /**
     * 组装隔离集成测试依赖及可选查询监听器。
     * @param int|DateInterval|null $ttl 测试连接的主键缓存寿命
     * @param ?callable $listenQueryExecuted 可选的 SQL 执行观察回调
     * @return Container&MockInterface 具备 get 和 make 预设响应的 Hyperf 容器替身
     * @throws LogicException 未显式启用隔离集成服务
     * @throws Throwable Mockery 创建或校验替身时报告失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 上游用例会直接修改表和 Redis 键。先检查集成开关，再创建连接池和事件分派器。
     */
    public static function mockContainer($ttl = 86400, ?callable $listenQueryExecuted = null)
    {
        // 仅在显式启用隔离集成服务时允许创建连接相关替身。
        if (getenv('MODEL_CACHE_INTEGRATION') !== '1') {
            throw new \LogicException('Upstream fixtures require isolated integration services.');
        }
        $container = Mockery::mock(Container::class);
        // 池工厂依赖真实容器契约，替身还须提供框架扩展的 make 方法。
        \PHPUnit\Framework\Assert::assertInstanceOf(Container::class, $container);
        // 单独创建列收集器，避免其他模型的元数据混入。
        $container->shouldReceive('get')->with(TableCollector::class)->andReturn(new TableCollector());

        $factory = new PoolFactory($container);
        // 所有连接请求复用同一池工厂，保持池名映射一致。
        $container->shouldReceive('get')->with(PoolFactory::class)->andReturn($factory);

        $resolver = new ConnectionResolver($container);
        // 模型与数据库门面共享连接解析器，事务层级才能同步。
        $container->shouldReceive('get')->with(ConnectionResolverInterface::class)->andReturn($resolver);

        // 将测试连接和缓存选项放进同一份配置，保证管理器与连接池使用相同环境。
        $config = new Config([
            StdoutLoggerInterface::class => [
                'log_level' => [
                    LogLevel::ALERT,
                    LogLevel::CRITICAL,
                    LogLevel::EMERGENCY,
                    LogLevel::ERROR,
                    LogLevel::INFO,
                    LogLevel::NOTICE,
                    LogLevel::WARNING,
                ],
            ],
            'databases' => [
                'default' => [
                    'driver' => 'mysql',
                    'host' => '127.0.0.1',
                    'database' => 'model_cache_test',
                    'port' => (int) (getenv('MC_TEST_MYSQL_PORT') ?: 13306),
                    'username' => 'root',
                    'password' => getenv('MC_TEST_MYSQL_PASSWORD') ?: '',
                    'charset' => 'utf8',
                    'collation' => 'utf8_unicode_ci',
                    'prefix' => '',
                    'cache' => [
                        'handler' => RedisHandler::class,
                        'cache_key' => '{mc:%s:m:%s}:%s:%s',
                        'prefix' => 'default',
                        'pool' => 'default',
                        'ttl' => $ttl, // new \DateInterval('P1D'),
                        'empty_model_ttl' => 3600,
                        'load_script' => true,
                        'use_default_value' => true,
                    ],
                    'pool' => [
                        'min_connections' => 1,
                        'max_connections' => 10,
                        'connect_timeout' => 10.0,
                        'wait_timeout' => 3.0,
                        'heartbeat' => -1,
                        'max_idle_time' => 60.0,
                    ],
                ],
            ],
            'redis' => [
                'default' => [
                    'host' => '127.0.0.1',
                    'auth' => null,
                    'port' => (int) (getenv('MC_TEST_REDIS_PORT') ?: 16379),
                    'db' => 0,
                    'pool' => [
                        'min_connections' => 1,
                        'max_connections' => 30,
                        'connect_timeout' => 10.0,
                        'wait_timeout' => 3.0,
                        'heartbeat' => -1,
                        'max_idle_time' => 60,
                    ],
                ],
            ],
        ]);
        // 让连接与缓存读取同一份测试配置。
        $container->shouldReceive('get')->with(ConfigInterface::class)->andReturn($config);

        $logger = new StdoutLogger($config);
        // 将框架日志输出限制在测试提供的实现内。
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn($logger);

        $connectionFactory = new ConnectionFactory($container);
        // 通过测试工厂创建真实连接，保留驱动初始化路径。
        $container->shouldReceive('get')->with(ConnectionFactory::class)->andReturn($connectionFactory);

        $provider = new ListenerProvider();
        $listener = new DeleteCacheListener();
        // 绑定提交事件，验证延迟删除在事务生效后触发。
        $provider->on(TransactionCommitted::class, [new DeleteCacheInTransactionListener(), 'process']);
        $provider->on(Saved::class, [$listener, 'process']);
        $provider->on(Deleted::class, [$listener, 'process']);
        // 只为需要观察 SQL 的场景挂载回调，避免其他测试共享计数副作用。
        if ($listenQueryExecuted) {
            $provider->on(QueryExecuted::class, $listenQueryExecuted);
        }
        $eventDispatcher = new EventDispatcher($provider, $logger);
        // 注入已配置监听器的分派器，使写入事件可被观察。
        $container->shouldReceive('get')->with(EventDispatcherInterface::class)->andReturn($eventDispatcher);

        // 保留 MySQL 真实握手和类型处理，避免内存替身掩盖差异。
        $container->shouldReceive('get')->with('db.connector.mysql')->andReturn(new MySqlConnector());
        // 为框架探测可用服务提供默认响应。
        $container->shouldReceive('has')->andReturn(true);
        // 明确向日志使用方声明测试日志服务可用。
        $container->shouldReceive('has')->with(StdoutLoggerInterface::class)->andReturnTrue();
        // 记录事件服务探测的特殊预期，与直接获取分派器区分。
        $container->shouldReceive('has')->with(EventDispatcherInterface::class)->andReturnFalse();
        // 为连接池提供独立的访问频率状态。
        $container->shouldReceive('make')->with(Frequency::class, Mockery::any())->andReturn(new Frequency());
        // 按实际构造参数创建数据库池，保留连接名隔离。
        $container->shouldReceive('make')->with(DbPool::class, Mockery::any())->andReturnUsing(function ($_, $args) use ($container) {
            return new DbPool($container, $args['name']);
        });

        ApplicationContext::setContainer($container);
        // 让脚本管理器沿用处理器传入的连接配置。
        $container->shouldReceive('make')->with(LuaManager::class, Mockery::any())->andReturnUsing(function ($_, $args) {
            return new LuaManager(...$args);
        });
        // 通道容量由连接池配置决定，不能固定为单连接。
        $container->shouldReceive('make')->with(Channel::class, Mockery::any())->andReturnUsing(function ($_, $args) {
            return new Channel($args['size']);
        });
        // 按调用方提供的参数模拟容器创建池选项。
        $container->shouldReceive('make')->with(PoolOption::class, Mockery::any())->andReturnUsing(function ($_, $args) {
            // 去掉容器参数名，按构造器位置顺序传入。
            return new PoolOption(...array_values($args));
        });
        // Redis 池和数据库池不能共用频率统计。
        $container->shouldReceive('make')->with(\Hyperf\Redis\Frequency::class, Mockery::any())->andReturn(new \Hyperf\Redis\Frequency());
        // 使用同一容器创建 Redis 池，使选项与代理路由一致。
        $container->shouldReceive('make')->with(RedisPool::class, Mockery::any())->andReturnUsing(function ($_, $args) use ($container) {
            return new RedisPool($container, $args['name']);
        });
        $poolFactory = new \Hyperf\Redis\Pool\PoolFactory($container);
        // 按调用方池名建立代理，避免固定路由掩盖配置错误。
        $container->shouldReceive('make')->with(RedisProxy::class, Mockery::any())->andReturnUsing(function ($_, $args) use ($poolFactory) {
            return new RedisProxy($poolFactory, $args['pool']);
        });
        // 为字段级处理器注入测试容器与实际模型配置。
        $container->shouldReceive('make')->with(RedisHandler::class, Mockery::any())->andReturnUsing(function ($_, $args) use ($container) {
            return new RedisHandler($container, $args['config']);
        });
        // 字符串处理器共享相同容器，便于对比不同编码策略。
        $container->shouldReceive('make')->with(RedisStringHandler::class, Mockery::any())->andReturnUsing(function ($_, $args) use ($container) {
            return new RedisStringHandler($container, $args['config']);
        });
        // 复用管理器状态，检验同一容器内的处理器选择。
        $container->shouldReceive('get')->with(Manager::class)->andReturn(new Manager($container));
        // 保留 PHP 原生打包路径以核对类型往返。
        $container->shouldReceive('get')->with(PhpSerializerPacker::class)->andReturn(new PhpSerializerPacker());
        // 让关联宏解析到真实预加载实现。
        $container->shouldReceive('get')->with(EagerLoader::class)->andReturn(new EagerLoader());
        // 协程测试通过框架等待器收集任务结果。
        $container->shouldReceive('get')->with(Waiter::class)->andReturn(new Waiter());
        // 数据库门面必须与模型共享本轮容器。
        $container->shouldReceive('get')->with(Db::class)->andReturn(new Db($container));
        return $container;
    }
}
