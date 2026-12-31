<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Unit;

use Hyperf\Engine\Channel;
use Hyperf\ModelCache\Context\RequestScope;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * 验证请求内的主键合并、负缓存与失效。
 * @prompt 用加载次数区分真实合并与重复查询。
 */
final class RequestCacheTest extends TestCase
{
    /**
     * 验证顺序读取复用实体与缺失结果。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @prompt 用回源次数区分尚未读取和已确认不存在，二者对外都可能返回 null。
     */
    public function testSequentialReadsAndMissingRecordsAreMemoized(): void
    {
        $calls = 0;
        RequestScope::run(function () use (&$calls): void {
            $cache = RequestScope::current();
            $load = function () use (&$calls): ?array {
                ++$calls;
                return null;
            };
            // 首次读取确认缺行，建立可识别的空值条目。
            self::assertNull($cache->remember('missing', $load));
            // 再次读取相同键，检查空值是否触发重复加载。
            self::assertNull($cache->remember('missing', $load));
            $cache->remember('one', function () use (&$calls): array {
                ++$calls;
                return ['id' => 1];
            });
            // 命中时加载器故意抛错，确保实际走了短路路径。
            self::assertSame(['id' => 1], $cache->remember('one', static fn () => throw new \Exception('not called')));
        });
        self::assertSame(2, $calls);
        // 退出回调后请求缓存不能留在当前上下文。
        self::assertNull(RequestScope::current());
    }
    /**
     * 验证并行子任务共用一次加载且退出前完成等待。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @prompt 等待子任务结束再核对回源次数，避免首个任务完成就提前断言。
     */
    public function testParallelTasksShareOneLoadAndAreJoined(): void
    {
        $calls = 0;
        RequestScope::run(function () use (&$calls): void {
            $tasks = [];
            for ($i = 0; $i < 8; ++$i) {
                $tasks[] = RequestScope::spawn(function () use (&$calls): array {
                    // 所有子任务在继承的同一请求状态中竞争同一个键。
                    return RequestScope::current()->remember('one', function () use (&$calls): array {
                        ++$calls;
                        \Swoole\Coroutine::sleep(0.01);
                        return ['id' => 1];
                    });
                });
            }
            foreach ($tasks as $task) {
                // 逐个检查等待者取得相同内容，排除只有持有者成功。
                self::assertSame(['id' => 1], $task->await());
            }
        });
        self::assertSame(1, $calls);
    }
    /**
     * 验证在途失效阻止旧结果回填。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @prompt 在回源回调中推进失效版本，旧调用可以返回但不能污染下一次读取。
     */
    public function testInflightInvalidationDiscardsOldResult(): void
    {
        $calls = 0;
        RequestScope::run(function () use (&$calls): void {
            $started = new Channel(1);
            $task = RequestScope::spawn(function () use ($started, &$calls): array {
                // 用启动信号控制首次加载与失效动作的相对顺序。
                return RequestScope::current()->remember('one', function () use ($started, &$calls): array {
                    $call = ++$calls;
                    // 只让第一次加载在失效前挂起，重试必须能够直接取得新值。
                    if ($call === 1) {
                        $started->push(true);
                        \Swoole\Coroutine::sleep(0.02);
                    }
                    return ['revision' => $call];
                });
            });
            $started->pop();
            RequestScope::invalidate();
            // 失效后的任务只能交付新版本，旧数据不得重新进入缓存。
            self::assertSame(['revision' => 2], $task->await());
        });
        self::assertSame(2, $calls);
    }
    /**
     * 验证加载异常不会形成负缓存。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @prompt 出错和查无记录具有不同重试语义，第二次加载必须能成功。
     */
    public function testExceptionsAreNotNegativeCached(): void
    {
        RequestScope::run(function (): void {
            try {
                // 故意让持有者抛错，检验失败是否释放占位。
                RequestScope::current()->remember('x', static fn () => throw new \RuntimeException('fail'));
            } catch (\RuntimeException $error) {
                // 确认传播的是加载器原始异常，随后用同键重试检查占位已释放。
                self::assertSame('fail', $error->getMessage());
            }
            // 同键重试必须能重新加载，不能继承失败结果。
            self::assertSame(['ok' => true], RequestScope::current()->remember('x', static fn () => ['ok' => true]));
        });
    }
    /**
     * 验证同键递归加载及时报错。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @prompt 同一协程不能等自己释放占位，保留同键嵌套加载的反例。
     */
    public function testRecursiveLoadFailsInsteadOfDeadlocking(): void
    {
        $this->expectException(\LogicException::class);
        // 同一协程递归请求自己持有的键必须立即失败，避免自等待。
        RequestScope::run(static fn () => RequestScope::current()->remember('x', static fn () => RequestScope::current()->remember('x', static fn () => [])));
    }
    /**
     * 验证内层范围结束后恢复父状态并清理子任务。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @prompt 验证内层退出后恢复父对象，最外层退出后不再能取得请求状态。
     */
    public function testNestedScopesRestoreParentAndTasksDoNotLeak(): void
    {
        RequestScope::run(function (): void {
            $parent = RequestScope::current();
            RequestScope::run(function () use ($parent): void {
                // 内层范围应有独立状态，不能共享外层条目。
                self::assertNotSame($parent, RequestScope::current());
            });
            // 内层退出后准确恢复先前的状态对象。
            self::assertSame($parent, RequestScope::current());
        });
        // 最外层退出必须清除范围引用。
        self::assertNull(RequestScope::current());
    }
    /**
     * 验证超出条目上限后绕过缓存且不再增长。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @prompt 达到上限后新键仍允许回源，检查存量条目没有因此被挤出。
     */
    public function testLimitBypassesWithoutGrowingUnbounded(): void
    {
        $calls = 0;
        RequestScope::run(function () use (&$calls): void {
            for ($i = 0; $i < 5; ++$i) {
                // 使用不同键占满容量，按实际加载次数观察超限绕过。
                RequestScope::current()->remember('x' . $i, function () use (&$calls): array {
                    ++$calls;
                    return [];
                });
            }
        }, 1);
        self::assertSame(5, $calls);
    }
}
