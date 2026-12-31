<?php

declare(strict_types=1);

require dirname(__DIR__) . '/tests/bootstrap.php';

use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\HttpMessage\Server\Request;
use Hyperf\HttpMessage\Server\Response;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Middleware\RequestCacheMiddleware;
use HyperfTest\ModelCache\Support\Fixture;
use HyperfTest\ModelCache\Support\TestEntity;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

// 启动会重置测试行，必须显式确认使用隔离环境。
if (getenv('MODEL_CACHE_INTEGRATION') !== '1') {
    throw new RuntimeException('Isolated test services required.');
}
// 只有显式指定 process 才切换进程模式，默认沿用 BASE 供两种 Worker 行为对照。
$mode = ($argv[1] ?? '') === 'process' ? SWOOLE_PROCESS : SWOOLE_BASE;
// 测试器可指定独立端口，手工运行时沿用本地约定端口。
$port = (int) ($argv[2] ?? 19501);
(static function (): void {
    $pdo = Fixture::pdo();
    $pdo->exec("DELETE FROM mc_entities");
    $pdo->exec("INSERT INTO mc_entities(id,name,secret) VALUES(1,'smoke','invisible')");
})();
$server = new Swoole\Http\Server('127.0.0.1', $port, $mode);
$server->set(['worker_num' => 2, 'log_level' => SWOOLE_LOG_WARNING, 'hook_flags' => SWOOLE_HOOK_ALL]);
// 每个 Worker 单独初始化容器并关闭 Redis，避免跨请求共享命中掩盖请求层缺陷。
$server->on('workerStart', static fn () => Fixture::container(['redis' => ['enabled' => false]]));
$server->on('request', static function ($request, $response): void {
    try {
        $before = Fixture::$selects;
        $handler = new /**
             * 在真实 HTTP 请求中并发读取同一主键并返回请求统计。
             * @prompt 六次并发主键读取应只触发一次 SQL，响应结束后检查范围释放。
             */
            class () implements RequestHandlerInterface {
            /**
             * 在 HTTP 请求内并发读取同一主键，返回请求统计。
             * @param ServerRequestInterface $request 当前 HTTP 请求
             * @return ResponseInterface 包含查询计数的响应
             * @throws JsonException 结果无法编码为 JSON
             * @throws LogicException 请求范围未建立，无法启动受管协程
             * @throws RuntimeException 子任务超时或读取的普通列、不可见列与预置值不符
             * @throws Throwable 子任务失败时传播其原始异常
             * @prompt 先启动六个任务再逐个等待，避免串行执行掩盖并发合并失效。不可见列用于检查完整行回源。
             */
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $tasks = [];
                for ($i = 0; $i < 6; ++$i) {
                    // 同一请求的子任务读取同一主键，要求合并底层 SQL 而各自获得可用模型。
                    $tasks[] = RequestScope::spawn(static fn () => TestEntity::findFromCache(1));
                }
                foreach ($tasks as $task) {
                    $entity = $task->await();
                    // 普通列和不可见列必须同时存在，避免把残缺行误当成合并成功。
                    if (
                        // 普通列用于确认读到正确的测试记录。
                        $entity->name !== 'smoke'
                        // 不可见列用于发现以星号投影代替完整列加载的回归。
                        || $entity->secret !== 'invisible'
                    ) {
                        throw new RuntimeException('Bad cached snapshot.');
                    }
                }
                // 在范围关闭前提取统计，编码失败直接中断，不能返回不可解析的成功响应。
                return (new Response())->withContent(json_encode(RequestScope::current()->stats(), JSON_THROW_ON_ERROR));
            }
        };
        // 从当前 Worker 的容器读取真实中间件配置，避免测试绕过请求开关。
        $middleware = new RequestCacheMiddleware(ApplicationContext::getContainer()->get(ConfigInterface::class));
        // 通过中间件运行整个处理器，才能在返回后检查请求范围释放。
        $result = $middleware->process(new Request('GET', '/'), $handler);
        // 解码处理器返回的范围内统计，再补充退出后才能取得的查询增量与释放状态。
        $data = json_decode((string) $result->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $data['queries'] = Fixture::$selects - $before;
        $data['released'] = RequestScope::current() === null;
        $response->header('Content-Type', 'application/json');
        // 统一编码内外两阶段的观测值，供外部测试器核对每次请求的独立性。
        $response->end(json_encode($data, JSON_THROW_ON_ERROR));
    } catch (Throwable $error) {
        // 子任务或编码失败时返回失败状态，让验收端能区分测试异常与统计不符。
        $response->status(500);
        // 将失败原因交给隔离环境的测试器，防止其继续按正常统计结构解析。
        $response->end($error->getMessage());
    }
});
$server->start();
