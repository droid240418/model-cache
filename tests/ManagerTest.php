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

namespace HyperfTest\ModelCache;

use HyperfTest\ModelCache\Stub\ManagerStub;
use HyperfTest\ModelCache\Stub\ModelStub;
use HyperfTest\ModelCache\Stub\NonHandler;
use HyperfTest\ModelCache\Stub\StdoutLogger;
use Hyperf\Config\Config;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Database\Schema\Column;
use Hyperf\DbConnection\Collector\TableCollector;
use Hyperf\ModelCache;
use Hyperf\ModelCache\Handler\HandlerInterface;
use Hyperf\Support\Reflection\ClassInvoker;
use Mockery;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionException;
use Throwable;

use function Hyperf\Coroutine\parallel;

/**
 * 验证主键管理器的属性、寿命和事务失效分派。
 * @internal
 * @coversNothing
 * @prompt 用替身隔离连接配置，保留模型覆盖默认值的场景。
 */
#[CoversNothing]
class ManagerTest extends TestCase
{
    /**
     * 释放本例的模拟对象与测试状态。
     * @return void
     * @throws Throwable Mockery 创建或校验替身时报告失败
     * @prompt 同一测试进程可能复用容器和模型静态状态，单独运行及整套运行都应得到相同结果。
     */
    protected function tearDown(): void
    {
        Mockery::close();
    }

    /**
     * 验证原始属性格式化保留实际字段。
     * @return void
     * @throws Throwable Mockery 创建或校验替身时报告失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 比较底层属性与对外序列化的差异，避免隐藏字段被缓存格式化过程丢弃。
     */
    public function testFormatModel()
    {
        $container = Mockery::mock(ContainerInterface::class);
        self::assertInstanceOf(ContainerInterface::class, $container);
        // 限定日志依赖只解析一次，避免每次水合都重新初始化。
        $container->shouldReceive('get')->once()->with(StdoutLoggerInterface::class)->andReturn(new StdoutLogger());
        // 以固定配置构造管理器，隔离宿主环境。
        $container->shouldReceive('get')->once()->with(ConfigInterface::class)->andReturn(new Config($this->getConfig()));
        // 让嵌套依赖继续使用本次测试容器。
        $container->shouldReceive('make')->with(ContainerInterface::class)->andReturn($container);
        // 关闭事件分派，单独观察属性转换。
        $container->shouldReceive('get')->with(EventDispatcherInterface::class)->andReturn(null);
        // 使用空表元数据，避免真实数据库列干预。
        $container->shouldReceive('get')->with(TableCollector::class)->andReturn(new TableCollector());

        ApplicationContext::setContainer($container);

        $manager = new ManagerStub($container);

        $model = new ModelStub();
        $json = ['id' => 1, 'name' => 'Hyperf'];
        $model->fill(['id' => 1, 'json_data' => $json, 'str' => null, 'float_num' => 0.1]);

        // 原始属性应保留 JSON 文本、空值和浮点数。
        $this->assertSame(['id' => 1, 'json_data' => json_encode($json), 'str' => null, 'float_num' => 0.1], $model->getAttributes());
        // 对外序列化时才按模型转换规则展开 JSON。
        $this->assertSame(['id' => 1, 'json_data' => ['id' => 1, 'name' => 'Hyperf'], 'str' => null, 'float_num' => 0.1], $model->toArray());
        $res = $manager->formatModel($model);

        // 缓存载荷应与数据库属性一致，避免重复编码。
        $this->assertSame(['id' => 1, 'json_data' => json_encode($json), 'str' => null, 'float_num' => 0.1], $res);
    }

    /**
     * 验证模型寿命优先于处理器默认寿命。
     * @return void
     * @throws Throwable Mockery 创建或校验替身时报告失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 分别使用默认模型和覆盖寿命的匿名模型，确认处理器的 1000 秒配置只在前者生效。
     */
    public function testGetCacheTTL()
    {
        $container = Mockery::mock(ContainerInterface::class);
        self::assertInstanceOf(ContainerInterface::class, $container);
        // 寿命判断共用同一管理器日志实例。
        $container->shouldReceive('get')->once()->with(StdoutLoggerInterface::class)->andReturn(new StdoutLogger());
        // 固定连接默认配置，便于比较模型覆盖值。
        $container->shouldReceive('get')->once()->with(ConfigInterface::class)->andReturn(new Config($this->getConfig()));
        // 处理器构造期间仍从同一替身解析服务。
        $container->shouldReceive('make')->with(ContainerInterface::class)->andReturn($container);
        // 不让模型事件影响寿命优先级测试。
        $container->shouldReceive('get')->with(EventDispatcherInterface::class)->andReturn(null);
        // 寿命计算不依赖真实表结构。
        $container->shouldReceive('get')->with(TableCollector::class)->andReturn(new TableCollector());

        ApplicationContext::setContainer($container);
        $handler = Mockery::mock(HandlerInterface::class);
        self::assertInstanceOf(HandlerInterface::class, $handler);
        // 每次返回同样的连接默认寿命，隔离模型级覆盖。
        $handler->shouldReceive('getConfig')->andReturnUsing(function () {
            return new ModelCache\Config([
                'ttl' => 1000,
            ], 'default');
        });
        $manager = new ManagerStub($container);

        $model = new ModelStub();
        // 模型未覆盖时使用处理器配置的秒数。
        $this->assertSame(1000, $manager->getCacheTTL($model, $handler));
        $model = new /**
             * 覆盖主键缓存寿命，验证模型优先于连接配置。
             * @prompt 用替身隔离连接配置，保留模型覆盖默认值的场景。
             */
            class () extends ModelStub implements ModelCache\CacheableInterface {
            use ModelCache\Cacheable;

            /**
             * 取得模型指定的主键缓存寿命。
             * @return int 固定为 100 秒
             * @prompt 连接默认寿命是 1000 秒，保留不同的模型值才能检验覆盖顺序。
             */
            public function getCacheTTL(): int
            {
                return 100;
            }
        };
        // 模型显式寿命优先于连接默认值。
        $this->assertSame(100, $manager->getCacheTTL($model, $handler));
    }

    /**
     * 验证事务待删除队列按执行上下文隔离。
     * @return void
     * @throws Throwable Mockery 创建或校验替身时报告失败
     * @prompt 并行协程各自持有待删除队列，互相可见会造成提前失效。
     */
    public function testInvalidCacheManager()
    {
        parallel([static function () {
            $manager = ModelCache\InvalidCacheManager::instance();
            $model = Mockery::mock(ModelCache\CacheableInterface::class);
            self::assertInstanceOf(ModelCache\CacheableInterface::class, $model);
            // 同一待清理模型只允许在所属上下文执行一次删除。
            $model->shouldReceive('deleteCache')->once()->andReturn(true);
            $manager->push($model);
            $manager->delete();
            $manager->delete();
        }]);

        // 另一协程也应能取得自己的有效队列。
        $this->assertInstanceOf(ModelCache\InvalidCacheManager::class, ModelCache\InvalidCacheManager::instance());
    }

    /**
     * 验证已缓存属性覆盖表默认值。
     * @return void
     * @throws ReflectionException 无法访问测试所需的框架成员
     * @throws Throwable Mockery 创建或校验替身时报告失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 新列可能不在既有缓存里；同时检查默认值补齐与已缓存值优先。
     */
    public function testGetAttributes()
    {
        $container = Mockery::mock(ContainerInterface::class);
        self::assertInstanceOf(ContainerInterface::class, $container);
        // 为默认值合成提供独立日志出口。
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn(new StdoutLogger());
        // 限定本轮数据库与缓存配置，避免复用前一个容器。
        $container->shouldReceive('get')->with(ConfigInterface::class)->andReturn(new Config([
            'databases' => [
                'default' => [
                    'prefix' => 'tb_',
                    'cache' => [
                        'handler' => NonHandler::class,
                        'cache_key' => 'mc:%s:m:%s:%s:%s',
                        'prefix' => 'default',
                        'pool' => 'default',
                        'ttl' => 3600 * 24,
                        'empty_model_ttl' => 3600,
                        'load_script' => true,
                        'use_default_value' => true,
                    ],
                ],
            ],
        ]));
        // 嵌套解析仍指向包含测试列定义的容器。
        $container->shouldReceive('make')->with(ContainerInterface::class)->andReturn($container);
        // 禁用外部事件，排除监听器补写属性。
        $container->shouldReceive('get')->with(EventDispatcherInterface::class)->andReturn(null);
        // 保留容器返回的收集器引用，供下方注入列定义。
        $container->shouldReceive('get')->with(TableCollector::class)->andReturn($collector = new TableCollector());

        // 用可空字符串列区分列默认值和未提供的属性。
        $collector->add('default', new Column('', 'tb_model', 'str', 1, 'empty', true, 'varchar', ''));
        ApplicationContext::setContainer($container);

        // 通过测试代理检查内部补列行为，无需真实缓存后端。
        $manager = new ClassInvoker(new ManagerStub($container));
        // 取构造时已注册的默认处理器，避免另建配置掩盖注册错误。
        $handler = $manager->__get('handlers')['default'];
        $model = new /**
             * 提供属性默认值合并测试的模型映射。
             * @prompt 用替身隔离连接配置，保留模型覆盖默认值的场景。
             */
            class () extends ModelStub {
            protected ?string $table = 'model';
        };
        // 只输入主键，确保新增属性来自列元数据。
        $data = $manager->__call('getAttributes', [$handler->getConfig(), $model, ['id' => 1]]);

        $this->assertSame(['str' => 'empty', 'id' => 1], $data);
    }

    /**
     * 构造管理器测试使用的连接配置。
     * @return array 测试连接及缓存参数
     * @prompt 键模板、过期时间与连接池来自同一配置对象，调用方可能按模型覆盖正常记录的寿命。
     */
    protected function getConfig(): array
    {
        return [
            'databases' => [
                'default' => [
                    'cache' => [
                        'handler' => NonHandler::class,
                        'cache_key' => 'mc:%s:m:%s:%s:%s',
                        'prefix' => 'default',
                        'pool' => 'default',
                        'ttl' => 3600 * 24,
                        'empty_model_ttl' => 3600,
                        'load_script' => true,
                    ],
                ],
            ],
        ];
    }
}
