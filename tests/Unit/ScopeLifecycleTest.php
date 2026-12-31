<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Unit;

use Hyperf\Config\Config;
use Hyperf\Engine\Channel;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Middleware\RequestCacheMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * 检验协程取消、超时和请求退出后的缓存所有权。
 * @prompt 等待者失败不能使成功加载者失去发布权。
 */
final class ScopeLifecycleTest extends TestCase
{
    /**
     * 验证取消加载者后等待者可重试且旧结果不发布。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @prompt 取消发生在旧回调返回前，等待者必须能重新竞争而非复用失效结果。
     */
    public function testCancelledLoaderDoesNotPublishAndItsWaiterCanRetry(): void
    {
        RequestScope::run(function (): void {
            $ready = new Channel(1);
            // 让首个加载者持有占位并等待父任务取消。
            $owner = RequestScope::spawn(fn () => RequestScope::current()->remember('cancel', function () use ($ready): array {
                $ready->push(true);
                \Swoole\Coroutine::sleep(1);
                return ['value' => 'cancelled'];
            }));
            $ready->pop();
            // 第二个任务等待同键，接管后提供可辨识的新值。
            $waiter = RequestScope::spawn(fn () => RequestScope::current()->remember('cancel', static fn () => ['value' => 'fresh']));
            $owner->cancel();
            try {
                $owner->await();
                self::fail('Cancelled load must fail.');
            } catch (\RuntimeException $error) {
                // 取消必须传给原持有者，等待者仍能接手并读到新值。
                self::assertStringContainsString('cancelled', $error->getMessage());
            }
            // 取消应唤醒等待者并允许其成为新的加载者。
            self::assertSame(['value' => 'fresh'], $waiter->await());
            // 再次读取确认后继结果确实已发布到请求范围。
            self::assertSame(['value' => 'fresh'], RequestScope::current()->remember('cancel', static fn () => []));
        });
    }
    /**
     * 验证加载失败会唤醒等待者重新竞争。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @prompt 失败路径也要发出完成通知，唤醒后重新检查当前占位。
     */
    public function testFailedOwnerWakesWaitersWhichCanRetry(): void
    {
        $calls = 0;
        RequestScope::run(function () use (&$calls): void {
            $ready = new Channel(1);
            $owner = RequestScope::spawn(function () use ($ready, &$calls): bool {
                try {
                    // 持有者在发送就绪信号后失败，确保等待者能观察到在途状态。
                    RequestScope::current()->remember('x', function () use ($ready, &$calls): array {
                        ++$calls;
                        $ready->push(true);
                        \Swoole\Coroutine::sleep(0.01);
                        throw new \RuntimeException('owner failed');
                    });
                } catch (\RuntimeException) {
                    // 将预期的加载失败报告给父任务，以便继续验证等待者被唤醒后重试。
                    return true;
                }
                return false;
            });
            $ready->pop();
            $waiter = RequestScope::spawn(function () use (&$calls): ?array {
                // 唤醒后重新申请同键，使用独立加载器完成恢复。
                return RequestScope::current()->remember('x', function () use (&$calls): array {
                    ++$calls;
                    return ['ok' => true];
                });
            });
            // 确认持有者确实经历预期异常，排除正常返回。
            self::assertTrue($owner->await());
            // 等待者应获得重试值，不能继承旧任务异常。
            self::assertSame(['ok' => true], $waiter->await());
        });
        self::assertSame(2, $calls);
    }
    /**
     * 验证等待超时不影响原加载者发布。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @prompt 超时属于等待者，保留原加载者随后完成并成功发布的时序。
     */
    public function testWaitingTimeoutDoesNotPoisonSuccessfulLoad(): void
    {
        RequestScope::run(function (): void {
            $started = new Channel(1);
            // 让持有者持续加载到等待期限之后。
            $owner = RequestScope::spawn(fn () => RequestScope::current()->remember('x', function () use ($started): array {
                $started->push(true);
                \Swoole\Coroutine::sleep(0.03);
                return ['ok' => 1];
            }));
            $started->pop();
            try {
                // 同键竞争必须触发等待超时，不能直接执行备用加载器。
                RequestScope::current()->remember('x', static fn () => []);
                self::fail('Expected timeout');
            } catch (\RuntimeException $error) {
                // 等待者超时不应取消持有者，随后仍要取得原加载结果。
                self::assertStringContainsString('Timed out', $error->getMessage());
            }
            // 等待者离开后持有者仍可正常完成。
            self::assertSame(['ok' => 1], $owner->await());
            // 后续调用应复用原持有者最终发布的结果。
            self::assertSame(['ok' => 1], RequestScope::current()->remember('x', static fn () => []));
        }, 100, 0.005);
    }
    /**
     * 验证子任务超时后取消并清理作用域。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @prompt 任务超时后同时核对取消和请求解绑，防止后续请求继承旧状态。
     */
    public function testTaskTimeoutCancelsChildAndCleansScope(): void
    {
        try {
            // 父范围退出时仍有未结束任务，触发受控的等待超时。
            RequestScope::run(static fn () => RequestScope::spawn(static function (): void {
                \Swoole\Coroutine::sleep(1);
            }, 0.005)->await());
            self::fail('Expected task timeout');
        } catch (\RuntimeException $error) {
            // 父请求等待子任务超时仍需清理范围，先核对异常再检查上下文。
            self::assertStringContainsString('timed out', $error->getMessage());
        }
        // 超时退出也必须解除当前请求绑定。
        self::assertNull(RequestScope::current());
    }
    /**
     * 验证重叠批次无死锁且复用已完成条目。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @prompt 两批各自持有部分键，等待其他加载者之前先完成自己持有的部分。
     */
    public function testOverlappingBatchesCannotDeadlockAndKeepReadyEntries(): void
    {
        RequestScope::run(function (): void {
            // 首批先持有两个键，其中一个供下一批重叠读取。
            $first = RequestScope::spawn(fn () => RequestScope::current()->rememberMany(['a', 'b'], static function (array $keys): array {
                \Swoole\Coroutine::sleep(0.01);
                return array_fill_keys($keys, ['source' => 'first']);
            }));
            // 第二批只应为未占用的键生产新值，重叠键等待首批。
            $second = RequestScope::spawn(fn () => RequestScope::current()->rememberMany(['b', 'c'], static fn (array $keys): array => array_fill_keys($keys, ['source' => 'second'])));
            // 确认重叠键确实由第一批负责。
            self::assertSame(['source' => 'first'], $first->await()['b']);
            // 第二批不得用自己的加载值覆盖重叠键。
            self::assertSame(['source' => 'first'], $second->await()['b']);
            // 非重叠键仍应由第二批独立加载。
            self::assertSame(['source' => 'second'], $second->await()['c']);
        });
    }
    /**
     * 验证满容量时已有项仍可命中且统计不泄露实体。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @prompt 满容量时仍检查已有键，同时确保统计中没有可识别的实体内容。
     */
    public function testEntryAtLimitStillHitsAndStatisticsContainNoEntityData(): void
    {
        RequestScope::run(function (): void {
            // 在载荷中放入可追踪的敏感标记，供后续检查统计泄漏。
            RequestScope::current()->remember('x', static fn () => ['secret' => 'hidden']);
            // 用会抛错的备用加载器确认本次实际命中。
            self::assertSame(['secret' => 'hidden'], RequestScope::current()->remember('x', static fn () => throw new \Exception('cache miss')));
            // 指标只应记录预热后的那一次命中。
            self::assertSame(1, RequestScope::current()->stats()['hits']);
            // 检查序列化后的全部统计字段都未暴露载荷。
            self::assertStringNotContainsString('hidden', json_encode(RequestScope::current()->stats()));
        }, 1);
    }
    /**
     * 验证HTTP 处理异常后仍释放请求范围。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @prompt 下游抛出异常也要恢复请求上下文，否则同一 Worker 的下一次请求可能读到旧数据。
     */
    public function testHttpMiddlewareReleasesScopeOnException(): void
    {
        // 显式开启请求缓存，使异常路径确实需要回收范围。
        $middleware = new RequestCacheMiddleware(new Config(['model_cache' => ['context' => ['enabled' => true]]]));
        $handler = $this->createMock(RequestHandlerInterface::class);
        // 让下游在中间件创建的范围内执行并抛出业务错误。
        $handler->method('handle')->willReturnCallback(function (): ResponseInterface {
            // 先证实范围存在，避免未启用缓存也通过释放断言。
            self::assertNotNull(RequestScope::current());
            throw new \RuntimeException('http failure');
        });
        try {
            // 经过真实中间件入口触发异常，覆盖退出清理分支。
            $middleware->process($this->createMock(ServerRequestInterface::class), $handler);
        } catch (\RuntimeException $error) {
            // HTTP 处理失败必须保留原异常，不能被请求退出时的清理错误覆盖。
            self::assertSame('http failure', $error->getMessage());
        }
        // 业务异常传播到外层后不能再取得请求状态。
        self::assertNull(RequestScope::current());
    }
}
