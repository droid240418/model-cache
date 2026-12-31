<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Support;

use HyperfTest\ModelCache\Stub\StdoutLogger;
use Hyperf\Config\Config;
use Hyperf\Context\ApplicationContext;
use Hyperf\Context\Context;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Database\ConnectionInterface;
use Hyperf\Database\ConnectionResolverInterface;
use Hyperf\Database\Events\QueryExecuted;
use Hyperf\Database\Model\Model;
use Hyperf\Database\MySqlConnection;
use Hyperf\DbConnection\Collector\TableCollector;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSource;
use Hyperf\Event\EventDispatcher;
use Hyperf\Event\ListenerProvider;
use Hyperf\ModelCache\ConfigProvider;
use Hyperf\ModelCache\Handler\SnapshotRedisHandler;
use Hyperf\ModelCache\Manager;
use PDO;
use PDOException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Redis;
use RedisClusterException;
use RedisException;

/**
 * 为测试准备独立 MySQL 表、Redis 连接与 Hyperf 容器。
 * @prompt 只操作隔离测试库，协程之间不共享事务连接。
 */
final class Fixture
{
    public static int $selects = 0;
    /**
     * 读取独立测试数据库配置。
     * @return array 用于创建测试连接的参数
     * @prompt 只操作隔离测试库，协程之间不共享事务连接。
     */
    public static function db(): array
    {
        // 优先使用显式测试地址，缺省连接回环地址的隔离端口，固定使用专用测试库。
        return ['driver' => 'mysql', 'host' => getenv('MC_TEST_MYSQL_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('MC_TEST_MYSQL_PORT') ?: 13306),
            'database' => 'model_cache_test', 'username' => 'root', 'password' => getenv('MC_TEST_MYSQL_PASSWORD') ?: '',
            'charset' => 'utf8mb4', 'collation' => 'utf8mb4_0900_ai_ci', 'prefix' => '', 'name' => 'default'];
    }
    /**
     * 连接专用模型缓存测试库。
     * @return PDO 启用异常模式的连接
     * @throws PDOException 测试连接或初始化 SQL 执行失败
     * @prompt 只操作隔离测试库，协程之间不共享事务连接。
     */
    public static function pdo(): \PDO
    {
        $db = self::db();
        return new \PDO("mysql:host={$db['host']};port={$db['port']};dbname=model_cache_test;charset=utf8mb4", 'root', $db['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }
    /**
     * 创建测试表并写入固定的对照数据。
     * @return void
     * @throws PDOException 测试连接或初始化 SQL 执行失败
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 只操作隔离测试库，协程之间不共享事务连接。
     */
    public static function seed(): void
    {
        $pdo = self::pdo();
        $targets = [];
        foreach (['user', 'book', 'images', 'user_ext'] as $table) {
            $targets[] = ['pool' => 'default', 'template' => '{mc:%s:m:%s}:%s:%s', 'prefix' => 'default', 'table' => $table, 'primary_key' => 'id'];
        }
        // 仅按测试清单清理指定表，保留同实例的无关键。
        (new \Hyperf\ModelCache\Invalidation\RedisTableCacheInvalidator())->invalidate(['version' => 1, 'tables' => $targets], ['default' => self::redis()], true);
        $schema = [
            'user' => 'id BIGINT PRIMARY KEY AUTO_INCREMENT,name VARCHAR(100) NOT NULL,gender INT NOT NULL DEFAULT 0,created_at DATETIME NULL,updated_at DATETIME NULL',
            'book' => 'id BIGINT PRIMARY KEY AUTO_INCREMENT,user_id BIGINT,title VARCHAR(200),created_at DATETIME NULL,updated_at DATETIME NULL',
            'images' => 'id BIGINT PRIMARY KEY AUTO_INCREMENT,url VARCHAR(255),imageable_id BIGINT,imageable_type VARCHAR(255),created_at DATETIME NULL,updated_at DATETIME NULL',
            'user_ext' => 'id BIGINT PRIMARY KEY AUTO_INCREMENT,count INT DEFAULT 0,float_num DOUBLE DEFAULT 0,str VARCHAR(255) DEFAULT \'\',json JSON NULL,created_at DATETIME NULL,updated_at DATETIME NULL',
            'mc_entities' => 'id BIGINT PRIMARY KEY,name VARCHAR(100) NOT NULL,amount INT DEFAULT 0,secret VARCHAR(100) INVISIBLE,payload VARBINARY(100) NULL,updated_at DATETIME NULL',
        ];
        foreach ($schema as $table => $columns) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `$table` ($columns)");
        }
        $pdo->exec("INSERT INTO user(id,name,gender,created_at,updated_at) VALUES(1,'one',1,'2020-01-01','2020-01-01'),(2,'two',0,'2020-01-01','2020-01-01'),(3,'three',1,'2020-01-01','2020-01-01') ON DUPLICATE KEY UPDATE created_at='2020-01-01',updated_at='2020-01-01'");
        $pdo->exec("INSERT INTO user_ext(id,count,float_num,str,json,created_at,updated_at) VALUES(1,1,1.1,'x','{\"id\":1}','2020-01-01','2020-01-01') ON DUPLICATE KEY UPDATE json='{\"id\":1}',created_at='2020-01-01',updated_at='2020-01-01'");
        $pdo->exec("INSERT IGNORE INTO book(id,user_id,title) VALUES(1,1,'one'),(2,2,'two')");
        $user = addslashes(\HyperfTest\ModelCache\Stub\UserModel::class);
        $book = addslashes(\HyperfTest\ModelCache\Stub\BookModel::class);
        $pdo->exec("INSERT IGNORE INTO images(id,url,imageable_id,imageable_type) VALUES(1,'one',1,'$user'),(2,'two',2,'$user'),(3,'book',1,'$book')");
    }
    /**
     * 安装测试容器并注册独立连接解析器。
     * @param array $options 覆盖测试默认值的模型缓存配置
     * @param string $handler 要实例化的主键处理器类名
     * @return Container 当前测试使用的容器
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 只操作隔离测试库，协程之间不共享事务连接。
     */
    public static function container(array $options = [], string $handler = SnapshotRedisHandler::class): Container
    {
        Context::destroy(self::class);
        // 从空定义启动独立容器，避免继承上轮服务实例。
        $container = new Container(new DefinitionSource([]));
        ApplicationContext::setContainer($container);
        // 逐层覆盖测试默认选项，保留未指定的请求和 Redis 设置，并将处理器与测试连接绑定。
        $config = new Config([
            'model_cache' => array_replace_recursive(['models' => [TestEntity::class], 'context' => ['enabled' => true], 'redis' => ['enabled' => true]], $options),
            'databases' => ['default' => self::db() + ['cache' => ['handler' => $handler, 'cache_key' => '{mc:%s:m:%s}:%s:%s', 'prefix' => 'mc_integration', 'ttl' => 60, 'empty_model_ttl' => 15]]],
            'redis' => ['default' => ['host' => '127.0.0.1', 'port' => (int) (getenv('MC_TEST_REDIS_PORT') ?: 16379), 'db' => 0, 'pool' => ['min_connections' => 0, 'max_connections' => 20]]],
        ]);
        $container->set(ConfigInterface::class, $config);
        // 安装测试日志出口满足框架依赖。
        $container->set(StdoutLoggerInterface::class, new StdoutLogger());
        // 每轮重新收集列，防止旧表定义干扰完整性验证。
        $container->set(TableCollector::class, new TableCollector());
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);
        $container->set(EventDispatcherInterface::class, $dispatcher);
        // 使用库实际注册的监听器清单，防止夹具遗漏新增事件。
        foreach ((new ConfigProvider())()['listeners'] as $listenerClass) {
            $listener = $container->get($listenerClass);
            foreach ($listener->listen() as $event) {
                $provider->on($event, [$listener, 'process']);
            }
        }
        $provider->on(QueryExecuted::class, static function (QueryExecuted $event): void {
            // 只统计目标实体表的读取，排除元数据查询与准备阶段的写入，避免干扰命中次数断言。
            if (
                // 统一 SQL 大小写后只统计读取，排除准备阶段写入。
                str_starts_with(strtolower($event->sql), 'select')
                // 只观察目标模型表，避免元数据读取干扰回源计数。
                && str_contains($event->sql, '`mc_entities`')
            ) {
                ++self::$selects;
            }
        });
        $resolver = new /**
             * 在协程上下文中按需创建带事件分派器的测试连接。
             * @prompt 只操作隔离测试库，协程之间不共享事务连接。
             */
            class ($dispatcher) implements ConnectionResolverInterface {
            /**
             * 绑定测试连接需要的事件分派器。
             * @param EventDispatcherInterface $dispatcher 测试连接使用的事件分派器
             * @return void
             * @prompt 在协程上下文中按需创建带事件分派器的测试连接。
             */
            public function __construct(private EventDispatcherInterface $dispatcher)
            {
            }
            /**
             * 在当前协程首次使用时建立数据库连接。
             * @param ?string $name 当前数据库连接名
             * @return ConnectionInterface 当前上下文复用的连接
             * @throws PDOException 测试连接或初始化 SQL 执行失败
             * @prompt 在协程上下文中按需创建带事件分派器的测试连接。
             */
            public function connection(?string $name = null): ConnectionInterface
            {
                return Context::getOrSet(Fixture::class, function (): MySqlConnection {
                    $db = Fixture::db();
                    // 用隔离 PDO 与同一数据库配置构造框架连接。
                    $connection = new MySqlConnection(Fixture::pdo(), $db['database'], '', $db);
                    $connection->setEventDispatcher($this->dispatcher);
                    return $connection;
                });
            }
            /**
             * 返回夹具的固定默认连接名。
             * @return string 固定的 default
             * @prompt 在协程上下文中按需创建带事件分派器的测试连接。
             */
            public function getDefaultConnection(): string
            {
                return 'default';
            }
            /**
             * 保持夹具使用固定默认连接，忽略外部切换。
             * @param string $name 当前数据库连接名
             * @return void
             * @prompt 在协程上下文中按需创建带事件分派器的测试连接。
             */
            public function setDefaultConnection(string $name): void
            {
            }
        };
        $container->set(ConnectionResolverInterface::class, $resolver);
        self::$selects = 0;
        return $container;
    }
    /**
     * 连接独立 Redis 测试实例。
     * @return Redis 已连接的原生客户端
     * @throws RedisException Redis 命令执行失败或连接中断
     * @prompt 只操作隔离测试库，协程之间不共享事务连接。
     */
    public static function redis(): \Redis
    {
        $redis = new \Redis();
        // 与容器使用相同的隔离端口，确保直接检查的键来自本次测试实例。
        $redis->connect('127.0.0.1', (int) (getenv('MC_TEST_REDIS_PORT') ?: 16379));
        return $redis;
    }
}
