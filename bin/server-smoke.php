<?php

declare(strict_types=1);

require dirname(__DIR__) . '/tests/bootstrap.php';

use Hyperf\Context\ApplicationContext;
use Hyperf\Context\Context;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Database\Model\Builder;
use Hyperf\Database\Model\Collection;
use Hyperf\HttpMessage\Server\Request;
use Hyperf\HttpMessage\Server\Response;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Middleware\RequestCacheMiddleware;
use Hyperf\ModelCache\Query\CallbackQuery;
use Hyperf\ModelCache\Query\QueryCacheManager;
use Hyperf\ModelCache\Query\Store\RedisQueryCacheStore;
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
$options = ['worker_num' => 2, 'log_level' => SWOOLE_LOG_WARNING, 'hook_flags' => SWOOLE_HOOK_ALL];
// PROCESS 默认按连接分发，串行短连接可能反复使用同一文件描述符。
if (
    // BASE 的连接由各 Worker 自行接收。
    $mode === SWOOLE_PROCESS
    // 仅闭包长测要求轮询两个进程。
    && getenv('MC_CALLBACK_REQUESTS')
) {
    $options['dispatch_mode'] = 1;
}
$server->set($options);
// 同轮两个 Worker 共享随机范围，重复运行不会命中上轮结果。
$namespace = bin2hex(random_bytes(16));
$server->on('workerStart', static function () use ($namespace): void {
    // 默认主键冒烟保持关闭 Redis，避免跨请求命中掩盖请求层缺陷。
    if (! getenv('MC_CALLBACK_REQUESTS')) {
        Fixture::container(['redis' => ['enabled' => false]]);
        return;
    }
    $container = Fixture::container(['callback_query' => ['enabled' => true], 'query' => ['namespace' => $namespace, 'store' => 'smoke']]);
    // 复用夹具创建的实际连接，避免每个请求耗费一个本地 TCP 端口。
    $database = new Swoole\Coroutine\Channel(1);
    // 交接前移除启动协程的引用，后续仅借用者绑定该连接。
    $database->push((new TestEntity())->getConnection());
    Context::destroy(Fixture::class);
    $container->set('smoke.db', $database);
    // 每个 Worker 独占一个连接，借用期间其他请求必须等待归还。
    $pool = new Swoole\Coroutine\Channel(1);
    // Redis 客户端在 Worker 启动后创建，避免跨进程共享套接字。
    $pool->push(Fixture::redis());
    // 使用真实的脚本适配器及借还边界。
    $container->set('smoke', new RedisQueryCacheStore(static function (Closure $operation) use ($pool) {
        $client = $pool->pop(2);
        // 借用超时直接暴露连接泄漏。
        if (! $client instanceof Redis) {
            throw new RuntimeException('Redis borrow timed out.');
        }
        $counts = Context::get('smoke.counts');
        ++$counts->borrowed;
        try {
            return $operation($client);
        } finally {
            // 即使脚本失败也要归还测试连接。
            $pool->push($client);
            ++$counts->returned;
        }
    }));
});
$server->on('request', static function ($request, $response): void {
    try {
        $before = Fixture::$selects;
        $counts = (object) ['borrowed' => 0, 'returned' => 0];
        Context::set('smoke.counts', $counts);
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
                // 独立长测使用相同的中间件入口，首读共享、次读请求副本。
                if (getenv('MC_CALLBACK_REQUESTS')) {
                    $model = new TestEntity();
                    $capture = new stdClass();
                    $load = static function (Builder $query) use ($capture): Collection {
                        $capture->loaded = true;
                        // 只有首次请求能执行这条业务 SQL。
                        return $query->where('id', 1)->get();
                    };
                    // 仅保留弱引用，避免测试本身延长被观察对象寿命。
                    Context::set('smoke.refs', array_map(WeakReference::create(...), [$capture, $load, RequestScope::current(), RequestScope::current()->queries()]));
                    $first = $model->cacheQuery($load, 'worker', tags: ['group']);
                    $first->pop();
                    $second = $model->cacheQuery($load, 'worker', tags: ['group']);
                    // 第二次读取必须恢复完整模型集合。
                    if ($second->first()?->getAttribute('name') !== 'smoke') {
                        throw new RuntimeException('Bad callback snapshot.');
                    }
                    // 返回当前进程编号，便于分别跟踪两个 Worker 的内存。
                    return (new Response())->withContent(json_encode(['pid' => getmypid()], JSON_THROW_ON_ERROR));
                }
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
        // 主键并发测试仍由每个子协程独立解析连接。
        if (getenv('MC_CALLBACK_REQUESTS')) {
            // 仅长测容器提供独占数据库连接池。
            $database = ApplicationContext::getContainer()->get('smoke.db');
            $connection = $database->pop(2);
            // 连接丢失时不得回退到按请求新建连接。
            if (! $connection) {
                throw new RuntimeException('Database borrow timed out.');
            }
            Context::set(Fixture::class, $connection);
            try {
                // 让一次请求内的模型和复放模板看到同一条连接。
                $result = $middleware->process(new Request('GET', '/'), $handler);
            } finally {
                // 请求结束后撤销绑定，再把连接交给下一个请求。
                Context::destroy(Fixture::class);
                $database->push($connection);
            }
        } else {
            // 默认冒烟不介入夹具的连接生命周期。
            $result = $middleware->process(new Request('GET', '/'), $handler);
        }
        // 解码处理器返回的范围内统计，再补充退出后才能取得的查询增量与释放状态。
        $data = json_decode((string) $result->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $data['queries'] = Fixture::$selects - $before;
        $data['released'] = RequestScope::current() === null;
        // 统计完成时中间件已关闭请求，不能继续持有快照或业务闭包。
        if (isset($database)) {
            // 串行验收中每次响应前连接池都应恢复到初始容量。
            $data['db_idle'] = $database->length();
            $data['borrowed'] = $counts->borrowed;
            $data['returned'] = $counts->returned;
            // 同键后续请求不能继承已经结束的执行链。
            $data['stack'] = count(Context::get(CallbackQuery::class, []));
            $data['before_gc'] = memory_get_usage();
            gc_collect_cycles();
            $data['after_gc'] = memory_get_usage();
            // 模型连接由 HTTP 协程上下文管理，这里仅检查缓存拥有的对象。
            $data['retained'] = count(array_filter(Context::get('smoke.refs'), static fn (WeakReference $ref) => $ref->get() !== null));
            $data['metrics'] = QueryCacheManager::counters();
        }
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
