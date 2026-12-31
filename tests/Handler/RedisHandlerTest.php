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

namespace HyperfTest\ModelCache\Handler;

use DateInterval;
use HyperfTest\ModelCache\Stub\ContainerStub;
use Hyperf\Context\ApplicationContext;
use Hyperf\ModelCache\Config;
use Hyperf\ModelCache\Handler\DefaultValueInterface;
use Hyperf\ModelCache\Handler\HandlerInterface;
use Hyperf\ModelCache\Handler\RedisHandler;
use Hyperf\Redis\RedisProxy;
use Mockery;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\SimpleCache\InvalidArgumentException as CacheInvalidArgumentException;
use Throwable;

/**
 * 检验主键处理器的读写、到期、批量读取与缺失标记。
 * @internal
 * @coversNothing
 * @prompt 不同实现的缺失标记能力不同，按实际接口核对。
 */
#[CoversNothing]
class RedisHandlerTest extends TestCase
{
    protected $handler = RedisHandler::class;

    /**
     * 建立本例使用的隔离测试环境。
     * @return void
     * @prompt 同一测试进程可能复用容器和模型静态状态，单独运行及整套运行都应得到相同结果。
     */
    protected function setUp(): void
    {
        // 仅在指定隔离服务时执行真实 Redis 读写，避免普通单测触碰外部实例。
        if (getenv('MODEL_CACHE_INTEGRATION') !== '1') {
            $this->markTestSkipped('Isolated integration services required.');
        }
    }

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
     * 验证写入后读回原属性。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable Mockery 创建或校验替身时报告失败
     * @prompt 用同一主键核对完整属性映射，防止打包或缺失标记泄漏到结果。
     */
    public function testSetAndGet()
    {
        $handler = $this->mockHandler();
        $key = 'test:model-cache:' . $this->handler . ':1';
        // 每次写入新的主键值，避免读到上次遗留的数据也能通过断言。
        $handler->set($key, ['id' => $id = uniqid()]);
        $data = $handler->get($key);
        $this->assertSame(['id' => $id], $data);
    }

    /**
     * 验证写入时应用缓存寿命。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable Mockery 创建或校验替身时报告失败
     * @prompt 检查重复写入后 Redis 的实际 TTL，包括跨一天的 DateInterval 换算。
     */
    public function testSetTtl()
    {
        $handler = $this->mockHandler();
        $key = 'test:model-cache:' . $this->handler . ':1';
        // 以整数秒建立基准，后面用时间间隔覆盖同一键。
        $handler->set($key, ['id' => $id = uniqid()], 10);
        $data = $handler->get($key);
        $this->assertSame(['id' => $id], $data);
        // 直接检查处理器所在的默认池，避免通过处理器反推期限。
        $container = ApplicationContext::getContainer();
        self::assertInstanceOf(\Hyperf\Di\Container::class, $container);
        $redis = $container->make(RedisProxy::class, ['pool' => 'default']);
        // 用服务器剩余秒数确认整数没有被当成绝对时间。
        $this->assertSame(10, $redis->ttl($key));

        // 用仅含秒的间隔覆盖旧值，检查过期时间是否随写入更新。
        $handler->set($key, ['id' => $id = uniqid()], new DateInterval('PT12S'));
        // 新期限应取代原来的十秒。
        $this->assertSame(12, $redis->ttl($key));

        // 加入整天分量，检验转换时是否只读取秒字段。
        $handler->set($key, ['id' => $id = uniqid()], new DateInterval('P1DT12S'));
        // 折算后必须同时保留天数与零散秒数。
        $this->assertSame(86400 + 12, $redis->ttl($key));
    }

    /**
     * 验证删除后的读取结果。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable Mockery 创建或校验替身时报告失败
     * @prompt 先确认物理键存在，再检查删除返回值和后续 has，避免空键造成假阳性。
     */
    public function testDelete()
    {
        $handler = $this->mockHandler();
        $key = 'test:model-cache:' . $this->handler . ':1';
        // 用独立标识建立确实存在的记录。
        $handler->set($key, ['id' => $id = uniqid()]);
        // 先证实写入可见，排除一直缺键造成的假通过。
        $this->assertTrue($handler->has($key));
        // 删除已有键时处理器应确认成功。
        $this->assertTrue($handler->delete($key));
        // 再次查存在性，防止处理器只返回成功却保留了键。
        $this->assertFalse($handler->has($key));
    }

    /**
     * 验证批量读取的返回格式。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable Mockery 创建或校验替身时报告失败
     * @prompt 保留批量返回与期望数组的严格比较，检测漏项、顺序及字段类型变化。
     */
    public function testGetMultiple()
    {
        $handler = $this->mockHandler();
        $keys = [
            'test:model-cache:' . $this->handler . ':1',
            'test:model-cache:' . $this->handler . ':2',
        ];
        $result = [];
        foreach ($keys as $key) {
            // 保留写入前的字段映射作为批量读取对照。
            $handler->set($key, $item = ['id' => uniqid()]);
            $result[] = $item;
        }

        $data = $handler->getMultiple($keys);
        // 支持占位字段的处理器先移除内部标记，再与原始业务属性比较。
        if ($handler instanceof DefaultValueInterface) {
            foreach ($data as $i => $value) {
                $data[$i] = $handler->clearDefaultValue($value);
            }
        }
        $this->assertSame($result, $data);
    }

    /**
     * 验证支持缺失标记的处理器能识别负缓存。
     * @return void
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable Mockery 创建或校验替身时报告失败
     * @prompt HF-DATA 单独出现才是负缓存；同时带 id 的记录必须按实体处理。
     */
    public function testDefaultValue()
    {
        $handler = $this->mockHandler();
        // 只有实现占位协议才能验证主键提取，字符串处理器没有这一契约。
        if (! $handler instanceof DefaultValueInterface) {
            $this->markTestSkipped('Don\'t implements DefaultValueInterface');
        }

        $data = $handler->defaultValue(1);
        $this->assertSame(['HF-DATA' => 1], $data);

        // 纯内部占位表示已确认缺行。
        $this->assertTrue($handler->isDefaultValue($data));
        // 同时存在业务列时不能把真实行识别成负缓存。
        $this->assertFalse($handler->isDefaultValue(['HF-DATA' => 1, 'id' => 1]));
        // 从占位值恢复主键，便于批量结果对位。
        $this->assertSame(3, $handler->getPrimaryValue(['HF-DATA' => 3]));
        // 移除内部字段后缺行不能泄漏伪属性。
        $this->assertSame([], $handler->clearDefaultValue(['HF-DATA' => 3]));
    }

    /**
     * 按测试指定的实现创建主键处理器。
     * @return HandlerInterface 当前用例的处理器
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable Mockery 创建或校验替身时报告失败
     * @prompt 不同实现的缺失标记能力不同，按实际接口核对。
     */
    protected function mockHandler(): HandlerInterface
    {
        $config = new Config([
            'handler' => $this->handler,
            'cache_key' => '{mc:%s:m:%s}:%s:%s',
            'prefix' => 'default',
            'pool' => 'default',
            'ttl' => 3600 * 24,
            'empty_model_ttl' => 3600,
            'load_script' => true,
            'use_default_value' => true,
        ], 'default');

        // 按子类指定的处理器实例化，让两种存储格式复用相同契约。
        return ContainerStub::mockContainer()->make($this->handler, ['config' => $config]);
    }
}
