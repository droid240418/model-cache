<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Integration;

use Closure;
use Hyperf\ModelCache\Query\CallbackCodec;
use HyperfTest\ModelCache\Support\Fixture;
use HyperfTest\ModelCache\Support\TestEntity;
use Hyperf\Database\Exception\QueryException;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Exception\QueryCacheException;
use Hyperf\ModelCache\Exception\QueryCacheInvalidArgumentException;
use Hyperf\ModelCache\Exception\QueryCacheKeyConflictException;
use Hyperf\ModelCache\Exception\QueryCacheSerializationException;
use Hyperf\ModelCache\Exception\QueryCacheStorageException;
use Hyperf\ModelCache\Query\QueryCacheBuilder;
use Hyperf\ModelCache\Query\QueryCacheManager;
use Hyperf\ModelCache\Query\QueryPlan;
use Hyperf\ModelCache\Query\QuerySnapshot;
use Hyperf\ModelCache\Query\Store\ForgetTarget;
use Hyperf\ModelCache\Query\Store\PublishResult;
use Hyperf\ModelCache\Query\Store\QueryTarget;
use Hyperf\ModelCache\Query\Store\RedisQueryCacheStore;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\SimpleCache\InvalidArgumentException as CacheInvalidArgumentException;
use Random\RandomException;
use Redis;
use RedisCluster;
use RedisClusterException;
use RedisException;
use Throwable;

/**
 * 用独立 Redis 和 MySQL 验证跨请求、跨连接及跨进程的实际提交顺序。
 * @prompt 使用屏障控制提交次序，核对令牌、名称和标签的最终归属。
 */
final class RedisQueryStoreTest extends TestCase
{
    private string $scope;
    private int $calls = 0;

    /**
     * 为每个用例分配独立的范围，防止前一个用例的别名与租期影响结果。
     * @return void
     * @throws RandomException 无法生成隔离标识或加载令牌
     * @prompt 同一测试进程可能复用容器和模型静态状态，单独运行及整套运行都应得到相同结果。
     */
    protected function setUp(): void
    {
        // 用例会改写数据库行与共享键，必须先确认使用隔离测试服务。
        if (getenv('MODEL_CACHE_INTEGRATION') !== '1') {
            self::markTestSkipped('Isolated Redis required.');
        }
        // 随机范围隔离并行用例，保证同名别名不会跨轮争用。
        $this->scope = bin2hex(random_bytes(32));
    }

    /**
     * 同一协议分别在单机和集群下运行。
     * @return array<string,array{bool}> 场景名及是否使用集群
     * @prompt 使用屏障控制提交次序，核对令牌、名称和标签的最终归属。
     */
    public static function servers(): array
    {
        return ['standalone' => [false], 'cluster' => [true]];
    }

    /**
     * 按测试场景取得原生连接，未配置集群时明确跳过对应数据集。
     * @param bool $cluster 是否使用三主集群
     * @return Redis|RedisCluster 本次模拟的客户端
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 缺少种子时不能退回单机，否则会把重复的单机结果算作集群覆盖。
     */
    private function client(bool $cluster): Redis|RedisCluster
    {
        // 缺少种子时不能退回单机，否则会把重复的单机结果算作集群覆盖。
        if (! $cluster) {
            return Fixture::redis();
        }
        // 未指定集群种子时跳过集群路径，单机结果不能证明跨节点路由正确。
        if (! $seeds = getenv('MC_TEST_CLUSTER_SEEDS')) {
            self::markTestSkipped('Isolated Redis Cluster required.');
        }
        // 集群路径按传入种子发现节点，限制连接及读超时。
        return new RedisCluster(null, explode(',', $seeds), 2, 2);
    }

    /**
     * 记录借用次数，便于区分请求命中、启动检查与实际脚本调用。
     * @param Redis|RedisCluster $client 固定借出的隔离连接
     * @return RedisQueryCacheStore 使用真实 Lua 协议的适配器
     * @prompt 使用屏障控制提交次序，核对令牌、名称和标签的最终归属。
     */
    private function store(Redis|RedisCluster $client): RedisQueryCacheStore
    {
        return new RedisQueryCacheStore(function (Closure $operation) use ($client) {
            ++$this->calls;
            return $operation($client);
        });
    }

    /**
     * 同一请求按组删除时，共享命中的关联可能还在返回途中。
     * @param bool $cluster 是否使用三主集群
     * @return void
     * @throws Throwable 共享操作或协程屏障失败
     * @prompt 读取者没有显式传标签，只有后端响应能说明旧值属于哪个组。
     */
    #[DataProvider('servers')]
    public function testCallbackGroupDeletionDuringHit(bool $cluster): void
    {
        $container = Fixture::container(['callback_query' => ['enabled' => true], 'query' => ['namespace' => $this->scope, 'store' => 'query.redis']]);
        $client = $this->client($cluster);
        $ready = new \Hyperf\Engine\Channel(1);
        $resume = new \Hyperf\Engine\Channel(1);
        $state = (object) ['pause' => false, 'calls' => 0];
        // 仅暂停 Lua 已执行完毕的第一次命中，删除可以继续使用空闲连接。
        $store = new RedisQueryCacheStore(static function (Closure $operation) use ($client, $ready, $resume, $state) {
            ++$state->calls;
            $reply = $operation($client);
            // 先解除屏障开关，避免同请求删除也被挂起。
            if ($state->pause) {
                $state->pause = false;
                $ready->push(true);
                // 确认删除方已经放行响应。
                self::assertTrue($resume->pop(3));
            }
            return $reply;
        });
        $container->set('query.redis', $store);
        $model = new TestEntity();
        $model->cacheQuery(static fn () => 1, 'late', tags: ['group']);
        RequestScope::run(static function () use ($model, $ready, $resume, $state): void {
            $model->cacheQuery(static fn () => 3, 'other', tags: ['unrelated']);
            $state->pause = true;
            // 子协程和删除方共用请求索引，旧结果只能交给原调用者。
            $task = RequestScope::spawn(static fn () => $model->cacheQuery(static fn () => 0, 'late'));
            try {
                // 删除必须在共享响应返回之前完成。
                self::assertTrue($ready->pop(3));
                // 仅按组失效，不提供可用于定位占位的指纹。
                self::assertTrue($model->forgetQueryCache(tags: ['group']));
            } finally {
                $resume->push(true);
            }
            // 已经完成的读取仍返回原结果。
            self::assertSame(1, $task->await());
            $calls = $state->calls;
            // 无关的已确认副本不能因同模型组删除被连带清空。
            self::assertSame(3, $model->cacheQuery(static fn () => 0, 'other'));
            self::assertSame($calls, $state->calls);
            // 后续读取不能复用迟到的旧响应。
            self::assertSame(2, $model->cacheQuery(static fn () => 2, 'late'));
        });
    }

    /**
     * 独立进程删除共享值后，本地副本只能在原关联内复用。
     * @param bool $cluster 是否使用三主集群
     * @return void
     * @throws Throwable 进程启动或共享存储失败
     * @prompt 新请求先加载不同值，再对持有旧值的请求补标签，检验实际登记的代次。
     */
    #[DataProvider('servers')]
    public function testCallbackExternalDeletion(bool $cluster): void
    {
        $container = Fixture::container(['callback_query' => ['enabled' => true], 'query' => ['namespace' => $this->scope, 'store' => 'query.redis']]);
        // 每个进程独立连接同一部署。
        $container->set('query.redis', $this->store($this->client($cluster)));
        $model = new TestEntity();
        RequestScope::run(function () use ($model, $cluster): void {
            $model->cacheQuery(static fn () => 1, 'old', tags: ['original']);
            // 子进程必须明确选中同一拓扑。
            $server = $cluster ? 'cluster' : 'single';
            $worker = proc_open([PHP_BINARY, __DIR__ . '/../Support/query-worker.php', $this->scope, $server, 'callback-delete'], [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
            self::assertIsResource($worker);
            fclose($pipes[0]);
            // 等待删除确认后再读取旧请求。
            self::assertSame(0, proc_close($worker));
            // 已有标签可继续复用原期限内的本地副本。
            self::assertSame(1, $model->cacheQuery(static fn () => 0, 'old', tags: ['original']));
            // 新请求看不到已删除的结果。
            self::assertSame(2, RequestScope::run(static fn () => $model->cacheQuery(static fn () => 2, 'old')));
            // 原请求补登记必须转向共享层的新一代。
            self::assertSame(2, $model->cacheQuery(static fn () => 0, 'old', tags: ['added']));
            // 已删除的旧标签不能随本地副本复活。
            self::assertFalse($model->forgetQueryCache('old', ['original']));
            // 补登记只绑定当前代次。
            self::assertTrue($model->forgetQueryCache('old', ['added']));
        });
    }

    /**
     * 通过公开入口跨请求复放集合并验证补登记及条件删除。
     * @param bool $cluster 是否使用三主集群
     * @return void
     * @throws Throwable 真实数据库或共享存储失败
     * @prompt 热读闭包返回不同的哨兵，避免因数据库数据相同而误判命中。
     */
    #[DataProvider('servers')]
    public function testSharedCallbackCollection(bool $cluster): void
    {
        $container = Fixture::container(['callback_query' => ['enabled' => true], 'query' => ['namespace' => $this->scope, 'store' => 'query.redis']]);
        // 复用正式 Lua 适配器。
        $container->set('query.redis', $this->store($this->client($cluster)));
        // 固定到已有隔离表。
        $model = (new TestEntity())->setTable('user');
        $miss = static fn () => new \Hyperf\Database\Model\Collection();
        // 请求结束后只允许共享层提供结果。
        $cold = RequestScope::run(static fn () => $model->cacheQuery(static fn ($q) => $q->where('id', 1)->get(), 'rows', tags: ['a']));
        $cold->pop();
        RequestScope::run(function () use ($model, $miss): void {
            $hot = $model->cacheQuery($miss, 'rows', tags: ['b']);
            self::assertInstanceOf(\Hyperf\Database\Model\Collection::class, $hot);
            // 保留模型类型及原始主键。
            self::assertInstanceOf(TestEntity::class, $hot->first());
            $calls = $this->calls;
            $hot->pop();
            // 已登记的标签从请求副本直接复放。
            self::assertCount(1, $model->cacheQuery($miss, 'rows', tags: ['a', 'b']));
            self::assertSame($calls, $this->calls);
        });
        // 无请求范围时刷新仍应继承两份标签。
        $model->clearQueryCache(static fn () => null, 'rows', force: true);
        // 合法空值应直接命中。
        self::assertNull($model->cacheQuery($miss, 'rows'));
        // 标签不匹配不能删除。
        self::assertFalse($model->forgetQueryCache('rows', ['c']));
        // 补登记的分组仍然有效。
        self::assertTrue($model->forgetQueryCache('rows', ['b']));
        // 删除后可重新占用同一个键。
        self::assertSame(2, $model->cacheQuery(static fn () => 2, 'rows', tags: ['a']));
        // 按组删除使该键失效。
        self::assertTrue($model->forgetQueryCache(tags: ['a']));
        // 旧载荷不可再命中。
        self::assertSame(3, $model->cacheQuery(static fn () => 3, 'rows'));
    }

    /**
     * 三个独立请求依次接管同一指纹，再逆序发布。
     * @param bool $cluster 是否使用三主集群
     * @return void
     * @throws Throwable 共享协调或屏障失败
     * @prompt 分别验证最新发布、精确删除和标签删除，避免请求层掩盖 Redis 竞争。
     */
    #[DataProvider('servers')]
    public function testCallbackReversePublication(bool $cluster): void
    {
        $container = Fixture::container(['callback_query' => ['enabled' => true], 'query' => ['namespace' => $this->scope, 'store' => 'query.redis', 'metadata_wait_ms' => 10]]);
        // 各次操作仅在回源阶段暂停，不占用 Redis 连接。
        $container->set('query.redis', $this->store($this->client($cluster)));
        $model = new TestEntity();
        foreach (['publish', 'key', 'tag'] as $key) {
            RequestScope::run(static function () use ($model, $key): void {
                $ready = new \Hyperf\Engine\Channel(1);
                $tasks = $gates = [];
                foreach ([1, 2, 3] as $value) {
                    $gate = $gates[$value] = new \Hyperf\Engine\Channel(1);
                    $load = static function () use ($ready, $gate, $value): int {
                        $ready->push($value);
                        // 确认后继已经完成接管。
                        self::assertTrue($gate->pop(3));
                        return $value;
                    };
                    // 子任务使用独立请求账本，只有 Redis 能撤销前任许可。
                    $tasks[$value] = RequestScope::spawn(static fn () => RequestScope::run(static fn () => $value === 1
                        ? $model->cacheQuery($load, $key, tags: ['group'])
                        : $model->clearQueryCache($load, $key)));
                    // 确认已取得许可再启动下一次刷新。
                    self::assertSame($value, $ready->pop(2));
                }
                // 同一轮中无标签降级和带标签拒绝各计一次超时。
                $timeouts = QueryCacheManager::counters()['callback_wait_timeout'] ?? 0;
                // 等待超时后无标签读可独立回源，不能发布。
                self::assertSame(4, $model->cacheQuery(static fn () => 4, $key));
                $invoked = false;
                try {
                    // 调用既不能执行闭包，也不能返回独立回源的 4。
                    $model->cacheQuery(static function () use (&$invoked): int {
                        $invoked = true;
                        return 4;
                    }, $key, tags: ['wait']);
                    self::fail('Expected metadata timeout.');
                } catch (QueryCacheStorageException $error) {
                    // 带标签调用必须保留原持有者。
                    self::assertSame('metadata_wait', $error->stage);
                    self::assertFalse($invoked);
                }
                // 只统计终止等待，不能把每次退避也算作超时。
                self::assertSame($timeouts + 2, QueryCacheManager::counters()['callback_wait_timeout']);
                // 精确删除使所有在途令牌失效。
                if ($key === 'key') {
                    // 三个加载者均在回源中。
                    self::assertTrue($model->forgetQueryCache($key));
                } elseif ($key === 'tag') {
                    // 刷新继承的标签也能撤销当前许可。
                    self::assertTrue($model->forgetQueryCache(tags: ['group']));
                }
                foreach ([3, 2, 1] as $value) {
                    $gates[$value]->push(true);
                    // 迟到结果只对自己的调用方可见。
                    self::assertSame($value, $tasks[$value]->await());
                }
                // 同一请求还需证明超时返回的 4 没有被提升。
                self::assertSame($key === 'publish' ? 3 : 5, $model->cacheQuery(static fn () => 5, $key));
            });
        }
    }

    /**
     * 暂停补登记的候选读取，在另一个请求中换代并耗尽本地预算。
     * @param bool $cluster 是否使用三主集群
     * @return void
     * @throws Throwable 共享协调或屏障失败
     * @prompt 旧验证不能作用于新载荷，提升失败后也不能保留旧副本。
     */
    #[DataProvider('servers')]
    public function testCallbackRegistrationRace(bool $cluster): void
    {
        $container = Fixture::container(['callback_query' => ['enabled' => true], 'query' => ['namespace' => $this->scope, 'store' => 'query.redis']]);
        $client = $this->client($cluster);
        $ready = new \Hyperf\Engine\Channel(1);
        $resume = new \Hyperf\Engine\Channel(1);
        $candidates = 0;
        // 只在首个候选读完后暂停，借出的客户端已完成操作。
        $container->set('query.redis', new RedisQueryCacheStore(static function (Closure $op) use ($client, $ready, $resume, &$candidates) {
            $reply = $op($client);
            // 排除连接检查和非候选回复。
            if (
                // 忽略连接检查的布尔结果。
                is_array($reply)
                // 仅新增标签才需要二次校验。
                && $reply[0] === 'candidate'
                // 后续候选计数但不再阻塞。
                && ++$candidates === 1
            ) {
                $ready->push(true);
                $resume->pop(3);
            }
            return $reply;
        }));
        $model = new TestEntity();
        RequestScope::run(static function () use ($model, $ready, $resume, $container): void {
            $model->cacheQuery(static fn () => 1, 'race');
            // 旧副本存在时补标签仍须回共享层。
            $task = RequestScope::spawn(static fn () => $model->cacheQuery(static fn () => 0, 'race', tags: ['new']));
            // 等待首次候选已读出。
            self::assertTrue($ready->pop(2));
            try {
                // 用独立请求改变候选代次。
                RequestScope::run(static fn () => $model->clearQueryCache(static fn () => 2, 'race'));
            } finally {
                $resume->push(true);
            }
            // 新代次必须重新验证和补登记。
            self::assertSame(2, $task->await());
            // 后端可继续补登记，本地不再允许提升。
            $container->get(\Hyperf\Contract\ConfigInterface::class)->set('model_cache.query.max_context_bytes', 1);
            // 共享确认仍然有效。
            self::assertSame(2, $model->cacheQuery(static fn () => 0, 'race', tags: ['more']));
            // 外部刷新使本地残留容易辨认。
            RequestScope::run(static fn () => $model->clearQueryCache(static fn () => 3, 'race'));
            // 不得命中之前的 2。
            self::assertSame(3, $model->cacheQuery(static fn () => 0, 'race'));
        });
        self::assertSame(3, $candidates);
    }

    /**
     * 共享层独用时，匿名读等待首个加载者发布。
     * @param bool $cluster 是否使用三主集群
     * @return void
     * @throws Throwable 存储或协程屏障失败
     * @prompt 必须观察到真实 busy 响应再放行加载者，防止串行命中掩盖等待策略。
     */
    #[DataProvider('servers')]
    public function testCallbackWaitForOwner(bool $cluster): void
    {
        $container = Fixture::container(['context' => ['enabled' => false], 'callback_query' => ['enabled' => true], 'query' => ['namespace' => $this->scope, 'store' => 'query.redis']]);
        $reader = $this->client($cluster);
        $writer = $this->client($cluster);
        $waiting = \Swoole\Coroutine::getCid();
        $gate = new \Hyperf\Engine\Channel(1);
        $ready = new \Hyperf\Engine\Channel(1);
        // Redis 返回忙状态时才允许首次回源结束。
        $container->set('query.redis', new RedisQueryCacheStore(static function (Closure $op) use ($reader, $writer, $waiting, $gate) {
            // 父协程重试读取时子协程可能仍在发布，不能共享同一套接字。
            $reply = $op(\Swoole\Coroutine::getCid() === $waiting ? $reader : $writer);
            // 第一个忙响应解除回源屏障。
            if ($reply === ['busy']) {
                $gate->push(true, 0.01);
            }
            return $reply;
        }));
        $model = new TestEntity();
        RequestScope::run(static function () use ($model, $gate, $ready): void {
            // 受管协程只负责生命周期，请求缓存已关闭。
            $owner = RequestScope::spawn(static fn () => $model->cacheQuery(static function () use ($gate, $ready): int {
                $ready->push(true);
                // 超时必须报告未进入共享等待。
                self::assertTrue($gate->pop(2));
                return 1;
            }, 'wait'));
            // 首个持有者取得许可后启动竞争。
            self::assertTrue($ready->pop(2));
            // 无标签读不能直接独立回源。
            self::assertSame(1, $model->cacheQuery(static fn () => 2, 'wait'));
            // 原加载者也取得同一结果。
            self::assertSame(1, $owner->await());
        });
    }

    /**
     * 直接构造协议目标，用可读短名称定位 Redis 字段，跳过 ORM 的摘要转换。
     * @param string $id 模拟查询身份的种子
     * @param string|null $name 测试别名，匿名时为空
     * @param list<string> $tags 模拟的分组标识
     * @param int $limit 名称与标签各自的数量上限
     * @return QueryTarget 当前测试范围内的目标
     * @prompt 使用屏障控制提交次序，核对令牌、名称和标签的最终归属。
     */
    private function target(string $id, ?string $name = null, array $tags = [], int $limit = 16): QueryTarget
    {
        // 同一测试标识派生定位指纹和验证摘要，名称及标签单独传递。
        return new QueryTarget($this->scope, md5($id), hash('sha256', $id), $name, $tags, $limit, $limit, 1048576);
    }

    /**
     * 从模型公开入口取得新构造器，防止复用上次终结操作留下的限制。
     * @return QueryCacheBuilder 使用生产缓存路径的构造器
     * @throws Throwable 测试模型启动或数据库连接解析失败
     * @prompt 使用屏障控制提交次序，核对令牌、名称和标签的最终归属。
     */
    private function query(): QueryCacheBuilder
    {
        $query = TestEntity::query();
        self::assertInstanceOf(QueryCacheBuilder::class, $query);
        return $query;
    }

    /**
     * 验证闭包候选补标签、竞争接管和校验前后换代。
     * @param bool $cluster 是否使用集群连接
     * @return void
     * @throws Throwable 测试连接、预留或候选校验失败
     * @prompt 在第二次借用客户端时精确插入刷新，旧候选不得给后继结果登记标签。
     */
    #[DataProvider('servers')]
    public function testCallbackRegistration(bool $cluster): void
    {
        $client = $this->client($cluster);
        $store = $this->store($client);
        $id = md5('callback');
        $verification = hash('sha256', 'callback');
        $probe = new CallbackCodec([], $verification, '/');
        $target = fn (array $tags) => new QueryTarget($this->scope, $id, $verification, null, $tags, 16, 32, 1048576, validator: $probe);
        $plain = $target([]);
        $first = $store->acquire($plain, false, 30000)->permit;
        self::assertNotNull($first);
        $busy = $store->acquire($plain, false, 30000);
        self::assertNull($busy->hit);
        self::assertNull($busy->permit);
        $owner = $store->acquire($plain, true, 30000)->permit;
        self::assertNotNull($owner);
        $payload = $probe->encode(null);
        self::assertNotNull($payload);
        // 新许可生效后，旧加载即使先返回也已失去发布资格。
        self::assertSame(PublishResult::Superseded, $store->publish($first, $payload, 60));
        // 合法 null 必须与尚未发布的预留分开处理。
        self::assertSame(PublishResult::Published, $store->publish($owner, $payload, 60));
        $tag = hash('sha256', 'one');
        $tagged = $target([$tag]);
        $hit = $store->acquire($tagged, false, 30000)->hit;
        self::assertNotNull($hit);
        self::assertSame([$tag], $hit->tags);
        self::assertSame($payload, $hit->payload);
        $calls = 0;
        $next = $probe->encode(['new']);
        self::assertNotNull($next);
        $interleaved = new RedisQueryCacheStore(static function (Closure $operation) use (&$calls, $client, $store, $plain, $next) {
            // 首次为取得候选，第二次为复核提交；启动校验单独计数。
            if (++$calls === 2) {
                $permit = $store->acquire($plain, true, 30000)->permit;
                self::assertNotNull($permit);
                // 刷新未给新标签，应继承首个标签。
                self::assertSame(PublishResult::Published, $store->publish($permit, $next, 60));
            }
            return $operation($client);
        });
        $interleaved->verify();
        $calls = 0;
        // 在候选核验后换代，后端只能返回 busy。
        $lost = $interleaved->acquire($target([hash('sha256', 'two')]), false, 30000);
        self::assertSame(2, $calls);
        self::assertNull($lost->hit);
        self::assertNull($lost->permit);
        $current = $store->acquire($plain, false, 30000)->hit;
        self::assertNotNull($current);
        self::assertSame($next, $current->payload);
        self::assertSame([$tag], $current->tags);
    }

    /**
     * 验证同请求复放、跨请求别名补登记及精确删除对本地副本的影响。
     * @param bool $cluster 是否通过集群路由访问共享快照
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 复核用例时注意：直接改库形成新旧值差异。匿名读取和补登记应看到旧快照，只有显式刷新才读到新值。
     */
    #[DataProvider('servers')]
    public function testBuilderAcrossRequests(bool $cluster): void
    {
        $container = Fixture::container(['query' => ['enabled' => true, 'namespace' => $this->scope, 'store' => 'query.redis']]);
        // 把当前拓扑的真实适配器交给模型调用链。
        $container->set('query.redis', $this->store($this->client($cluster)));
        $pdo = Fixture::pdo();
        $pdo->exec("INSERT INTO mc_entities(id,name) VALUES(78123,'old')");
        try {
            Fixture::$selects = 0;
            RequestScope::run(function (): void {
                // 冷读同时登记名称和首个标签。
                $first = $this->query()->withCache('k', tags: ['a'])->find(78123);
                $calls = $this->calls;
                // 匿名命中也应重新水合，不能返回首个模型对象。
                self::assertNotSame($first, $this->query()->withCache()->find(78123));
                self::assertSame($calls, $this->calls);
            });
            // 直接改库形成新旧值差异。匿名读取和补登记应看到旧快照，只有显式刷新才读到新值。
            $pdo->exec("UPDATE mc_entities SET name='new' WHERE id=78123");
            // 数据库改变后仍应复放旧值，证明跨请求共享生效。
            self::assertSame('old', $this->query()->withCache()->find(78123)->getAttribute('name'));
            // 为旧指纹追加名称和标签时不能偷偷刷新数据。
            self::assertSame('old', $this->query()->withCache('other', tags: ['b'])->find(78123)->getAttribute('name'));
            foreach (['withCache', 'clearCache'] as $method) {
                try {
                    // 用另一主键争用有效名称，普通读和刷新都必须拒绝。
                    $this->query()->{$method}('k')->find(78124);
                    self::fail('Expected conflicting binding');
                } catch (QueryCacheKeyConflictException) {
                    // 冲突分支核对累计 SQL，确保没有为冲突名称再次回源。
                    self::assertSame(1, Fixture::$selects);
                }
            }
            // 匿名刷新要更新同一指纹下的全部名称。
            self::assertSame('new', $this->query()->clearCache()->find(78123)->getAttribute('name'));
            // 无交集的过滤不能撤销有效绑定。
            self::assertFalse(TestEntity::forgetCache('k', ['unrelated']));
            // 新名称继承旧标签，过滤列表只需命中其中一项。
            self::assertTrue(TestEntity::forgetCache('other', ['a', 'unrelated']));
            self::assertSame(2, Fixture::$selects);
            // 删除别名对应的快照后匿名读取需要重新加载。
            $this->query()->withCache()->find(78123);
            self::assertSame(3, Fixture::$selects);
            RequestScope::run(function (): void {
                // 重复匿名读取用于区分已重新发布和每次都回源。
                $this->query()->withCache()->find(78123);
                // 在独立请求中登记名称，退出后仅共享层保有归属。
                RequestScope::run(fn () => $this->query()->withCache('remote', tags: ['a'])->find(78123));
                // 跨请求仍能通过名称定位并删除共享快照。
                self::assertTrue(TestEntity::forgetCache('remote'));
                // 为按查询精确删除重新建立匿名副本。
                $this->query()->withCache()->find(78123);
                self::assertSame(4, Fixture::$selects);
            });
            // 使用原终结方法和主键重新计算目标指纹。
            self::assertTrue($this->query()->forgetCache('find', [78123]));
            // 显式允许缺行结果占用名称并跨请求保存。
            self::assertNull($this->query()->withCache('missing', force: true)->find(78124));
            // 去掉名称后同一缺行指纹仍可命中。
            self::assertNull($this->query()->withCache()->find(78124));
            self::assertSame(5, Fixture::$selects);
        } finally {
            $pdo->exec('DELETE FROM mc_entities WHERE id=78123');
        }
    }

    /**
     * 未知版本即使校验和正确，也不能水合或登记新的名称及标签。
     * @param bool $cluster 是否在三主集群中验证
     * @return void
     * @throws RandomException 无法生成隔离标识或加载令牌
     * @throws JsonException 查询快照编码失败
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 复核用例时注意：模拟旧 Worker 写入完整但当前解码器不支持的版本。
     */
    #[DataProvider('servers')]
    public function testUnknownEncodingNeverHydrates(bool $cluster): void
    {
        $container = Fixture::container(['query' => ['enabled' => true, 'namespace' => $this->scope, 'store' => 'query.redis']]);
        $client = $this->client($cluster);
        $store = $this->store($client);
        $container->set('query.redis', $store);
        $args = [78128];
        // 用真实执行计划生成测试身份，排除伪造指纹造成的未命中。
        $plan = QueryPlan::compile($this->query(), 'find', $args);
        self::assertNotNull($plan);
        // 模拟旧 Worker 写入完整但当前解码器不支持的版本。
        $target = new QueryTarget($plan->scope, $plan->fingerprint, $plan->verification, hash('sha256', 'old'), [], 16, 32, 1048576);
        $permit = $store->acquire($target, false, 3000)->permit;
        $body = json_encode([0, $plan->verification, null, [[]]], JSON_THROW_ON_ERROR);
        // 为异常正文生成匹配校验值，确保进入格式验证阶段。
        self::assertSame(PublishResult::Published, $store->publish($permit, hash('sha256', $body) . $body, 60));
        // 匿名路径遇到损坏载荷应回源确认缺行。
        self::assertNull($this->query()->withCache()->find(78128));
        $key = 'mcq:v1:{' . $plan->scope . '}';
        $before = $client->hGetAll($key);
        foreach (['old', 'fresh'] as $name) {
            try {
                // 试图给损坏候选补登记，要求先验证再占用新关联。
                $this->query()->withCache($name, tags: ['new'])->find(78128);
                self::fail('Unknown format accepted');
            } catch (QueryCacheSerializationException) {
                // 损坏候选必须在登记前拒绝，同时检查 SQL 次数和原 Hash 未被修改。
                self::assertSame(1, Fixture::$selects);
                // 比较整个范围的字段，防止拒绝时仍写入部分索引。
                self::assertEquals($before, $client->hGetAll($key));
            }
        }
        // 原名称仍可用于清理损坏记录。
        self::assertTrue(TestEntity::forgetCache('old'));
    }

    /**
     * 候选返回后另一连接刷新同一指纹，旧代次不可给新快照补登记。
     * @param bool $cluster 是否使用集群客户端
     * @return void
     * @throws RandomException 无法生成隔离标识或加载令牌
     * @throws JsonException 查询快照编码失败
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 复核用例时注意：用相同字节刷新；只比对载荷无法辨别两代发布，必须复核令牌。
     */
    #[DataProvider('servers')]
    public function testRegistrationCannotCrossRefresh(bool $cluster): void
    {
        // 写者使用独立客户端，允许在读者校验期间完成刷新。
        $writer = $this->store($this->client($cluster));
        $plain = $this->target('one');
        $named = $this->target('one', 'new', ['blue']);
        $snapshot = new QuerySnapshot();
        $snapshot->capture([['id' => 1]]);
        $payload = $snapshot->encode($plain->verification);
        $first = $writer->acquire($plain, false, 3000)->permit;
        // 建立可供第一阶段读取的真实快照。
        self::assertSame(PublishResult::Published, $writer->publish($first, $payload, 60));

        // 用相同字节刷新；只比对载荷无法辨别两代发布，必须复核令牌。
        $client = $this->client($cluster);
        $reader = new RedisQueryCacheStore(static function (Closure $call) use ($client, $writer, $plain, $payload) {
            $reply = $call($client);
            // 只有收到待校验候选时才制造相同字节的新一代，检验提交是否复核令牌。
            if (
                // 只检查结构化脚本响应，忽略其他命令的返回值。
                is_array($reply)
                // 仅候选阶段插入并发刷新，制造校验与登记之间的换代。
                && $reply[0] === 'candidate'
            ) {
                $next = $writer->acquire($plain, true, 3000)->permit;
                // 用相同载荷换发代次，排除只比较内容的实现。
                self::assertSame(PublishResult::Published, $writer->publish($next, $payload, 60));
            }
            return $reply;
        });
        $decision = $reader->acquire($named, false, 3000);
        self::assertNull($decision->hit);
        self::assertNull($decision->permit);
        $current = $writer->acquire($plain, false, 3000)->hit;
        self::assertSame([], $current->names);
        self::assertSame([], $current->tags);
        // 通过另一客户端核对最终生效的标签归属。
        self::assertSame(['blue'], $writer->acquire($named, false, 3000)->hit->tags);
    }

    /**
     * 验证共享协程合并读取与超限后的逐次回源成本。
     * @param bool $cluster 是否使用集群客户端
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 复核用例时注意：首个加载者预留、发布各一次；等待者共享一次候选校验和一次条件提交。
     */
    #[DataProvider('servers')]
    public function testParallelWaitersAndOversizedResult(bool $cluster): void
    {
        $container = Fixture::container(['query' => ['enabled' => true, 'namespace' => $this->scope, 'store' => 'query.redis']]);
        $client = $this->client($cluster);
        $ready = new \Hyperf\Engine\Channel(1);
        $resume = new \Hyperf\Engine\Channel(1);
        $store = new RedisQueryCacheStore(function (Closure $op) use ($client, $ready, $resume) {
            $reply = $op($client);
            // 仅在首个有效回复后暂停，让其他操作可以继续执行并改变发布资格。
            if (
                // 仅结构化回复计入屏障次数，排除其他连接操作。
                is_array($reply)
                // 第一次回复才挂起，后续操作必须能继续完成竞争。
                && ++$this->calls === 1
            ) {
                $ready->push(true);
                $resume->pop(3);
            }
            return $reply;
        });
        $container->set('query.redis', $store);
        $pdo = Fixture::pdo();
        $pdo->exec("INSERT INTO mc_entities(id,name) VALUES(78130,'one')");
        try {
            RequestScope::run(function () use ($ready, $resume): void {
                // 首个任务先占用加载许可并登记初始关联。
                $tasks = [RequestScope::spawn(fn () => $this->query()->withCache('first', tags: ['a'])->find(78130))];
                // 等到首个请求确实暂停再引入并发读者。
                self::assertTrue($ready->pop(2));
                for ($i = 1; $i < 32; ++$i) {
                    // 第二个任务以另一名称加入同一指纹的竞争。
                    $tasks[] = RequestScope::spawn(fn () => $this->query()->withCache('second', tags: ['b'])->find(78130));
                }
                $resume->push(true);
                foreach ($tasks as $task) {
                    // 所有等待者应得到同一次加载的业务值。
                    self::assertSame('one', $task->await()->getAttribute('name'));
                }
                self::assertSame(1, Fixture::$selects);
                // 首个加载者预留、发布各一次；等待者共享一次候选校验和一次条件提交。
                self::assertSame(4, $this->calls);
                // 后登记的名称也必须能按首个标签定位。
                self::assertTrue(TestEntity::forgetCache('second', ['a']));
            });
            // 将单条预算压到正常载荷以下，稳定触发容量分支。
            $container->get(\Hyperf\Contract\ConfigInterface::class)->set('model_cache.query.max_result_bytes', 1);
            $before = $this->calls;
            Fixture::$selects = 0;
            for ($i = 0; $i < 3; ++$i) {
                // 预算不足仍需返回数据库结果，不能截断模型。
                self::assertSame('one', $this->query()->withCache('first')->find(78130)->getAttribute('name'));
            }
            self::assertSame(3, Fixture::$selects);
            self::assertSame(6, $this->calls - $before);
        } finally {
            $pdo->exec('DELETE FROM mc_entities WHERE id=78130');
        }
    }

    /**
     * 验证旧进程迟到的发布与新命名空间隔离，关闭再开启查询缓存不改写主键缓存。
     * @param bool $cluster 是否使用集群客户端
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws QueryException 执行测试查询失败
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 复核用例时注意：子进程在旧范围查到 old 后暂停；父进程在新范围先提交 new，再放行旧发布。
     */
    #[DataProvider('servers')]
    public function testRollingNamespaceAndRollback(bool $cluster): void
    {
        $container = Fixture::container(['query' => ['enabled' => true, 'namespace' => $this->scope . '-new', 'store' => 'query.redis']]);
        // 新版本使用独立命名空间但共用同一物理后端。
        $container->set('query.redis', $this->store($this->client($cluster)));
        $config = $container->get(\Hyperf\Contract\ConfigInterface::class);
        $pdo = Fixture::pdo();
        $pdo->exec("INSERT INTO mc_entities(id,name) VALUES(78125,'old')");
        try {
            RequestScope::run(function (): void {
                // 清除主键路径残留，为版本切换建立可比较的起点。
                TestEntity::findFromCache(78125)?->deleteCache();
                // 单独预热主键缓存，检查查询版本切换是否越界。
                self::assertSame('old', TestEntity::findFromCache(78125)?->getAttribute('name'));
            });
            // 子进程在旧范围查到 old 后暂停；父进程在新范围先提交 new，再放行旧发布。
            $worker = proc_open([PHP_BINARY, __DIR__ . '/../Support/query-worker.php', $this->scope, $cluster ? 'cluster' : 'single'],
                [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
            self::assertIsResource($worker);
            try {
                stream_set_timeout($pipes[1], 5);
                // 确认旧进程已读库但尚未发布，随后再切换版本。
                self::assertSame("before_publish\n", fgets($pipes[1]));
                $pdo->exec("UPDATE mc_entities SET name='new' WHERE id=78125");
                // 新范围可独立使用同名别名读取新值。
                self::assertSame('new', $this->query()->withCache('owner')->find(78125)->getAttribute('name'));
                fwrite($pipes[0], "resume\n");
                // 旧进程只允许完成最初一次查询并返回其原值。
                self::assertSame("old:1\n", fgets($pipes[1]));
            } finally {
                fclose($pipes[0]);
                fclose($pipes[1]);
                $exit = proc_close($worker);
            }
            self::assertSame(0, $exit);
            Fixture::$selects = 0;
            // 旧进程恢复发布不能覆盖新范围的数据。
            self::assertSame('new', $this->query()->withCache('owner')->find(78125)->getAttribute('name'));
            $config->set('model_cache.query.namespace', $this->scope);
            // 切回旧范围后应能看到旧进程自己的快照。
            self::assertSame('old', $this->query()->withCache('owner')->find(78125)->getAttribute('name'));
            self::assertSame(0, Fixture::$selects);
            // 回滚窗口内禁止访问查询后端；重启使用第三个范围，不能重新暴露 old 或 new。
            $config->set('model_cache.query.enabled', false);
            $calls = $this->calls;
            $pdo->exec("UPDATE mc_entities SET name='rollback' WHERE id=78125");
            // 关闭查询缓存后带名称读取也要直达数据库。
            self::assertSame('rollback', $this->query()->withCache('owner')->find(78125)->getAttribute('name'));
            // 关闭功能时不能报告已删除远端绑定。
            self::assertFalse(TestEntity::forgetCache('owner'));
            // 用无选项查询确认回滚后的真实数据。
            self::assertSame('rollback', $this->query()->find(78125)->getAttribute('name'));
            self::assertSame($calls, $this->calls);
            $config->set('model_cache.query.namespace', $this->scope . '-restart');
            $config->set('model_cache.query.enabled', true);
            // 重新启用时核对所选范围不会复活旧值。
            self::assertSame('rollback', $this->query()->withCache('owner')->find(78125)->getAttribute('name'));
            RequestScope::run(function (): void {
                // 整轮查询缓存切换不得改变独立主键缓存。
                self::assertSame('old', TestEntity::findFromCache(78125)?->getAttribute('name'));
            });
            self::assertSame(3, Fixture::$selects);
        } finally {
            $pdo->exec('DELETE FROM mc_entities WHERE id=78125');
        }
    }

    /**
     * 预留者异常退出后由父进程接管，下一轮异指纹竞争必须在查询数据库前失败。
     * @param bool $cluster 是否使用集群客户端
     * @return void
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 复核用例时注意：两轮有意共享 owner。第一轮强制退出跳过 finally，只能靠租期回收；第二轮保留接管者的绑定。
     */
    #[DataProvider('servers')]
    public function testKilledLoaderAndReverseContention(bool $cluster): void
    {
        $container = Fixture::container(['query' => ['enabled' => true, 'namespace' => $this->scope, 'store' => 'query.redis', 'metadata_wait_ms' => 3000]]);
        // 父进程复用指定的真实后端，才能观察子进程遗留的预留。
        $container->set('query.redis', $this->store($this->client($cluster)));
        $pdo = Fixture::pdo();
        $pdo->exec("INSERT INTO mc_entities(id,name) VALUES(78125,'old'),(78126,'other')");
        try {
            // 两轮有意共享 owner。第一轮强制退出跳过 finally，只能靠租期回收；第二轮保留接管者的绑定。
            foreach (['crash', 'contend'] as $mode) {
                // 子进程必须与父进程共享同一后端和范围，模式决定竞争名称还是模拟加载者崩溃。
                $worker = proc_open([PHP_BINARY, __DIR__ . '/../Support/query-worker.php', $this->scope, $cluster ? 'cluster' : 'single', $mode],
                    [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
                self::assertIsResource($worker);
                try {
                    stream_set_timeout($pipes[1], 5);
                    // 先确认已停在发布前再强制结束，以留下真实的未释放许可。
                    if ($mode === 'crash') {
                        // 等加载者进入发布前窗口，排除提前结束导致的空场景。
                        self::assertSame("before_publish\n", fgets($pipes[1]));
                        // 强制中止绕开正常释放，模拟进程崩溃。
                        self::assertTrue(proc_terminate($worker, 9));
                    } else {
                        // 正常竞争者应在 SQL 前被拒绝，用进程输出同时验证冲突与零次回源。
                        self::assertSame("conflict:0\n", fgets($pipes[1]));
                    }
                } finally {
                    fclose($pipes[0]);
                    fclose($pipes[1]);
                    $exit = proc_close($worker);
                    // 强制结束应返回非零状态，正常退出说明没有真正覆盖进程中断。
                    if ($mode === 'crash') {
                        self::assertNotSame(0, $exit);
                    } else {
                        // 预期名称冲突已在子进程处理，退出码仍应表明测试协议执行完毕。
                        self::assertSame(0, $exit);
                    }
                }
                // 崩溃后改变数据库内容，验证租期回收后能加载新值而非复活旧响应。
                if ($mode === 'crash') {
                    $pdo->exec("UPDATE mc_entities SET name='restored' WHERE id=78125");
                }
                // 租期回收后下一次读取必须能够取得恢复值。
                self::assertSame('restored', $this->query()->withCache('owner')->find(78125)->getAttribute('name'));
                self::assertSame(1, Fixture::$selects);
            }
        } finally {
            $pdo->exec('DELETE FROM mc_entities WHERE id IN (78125,78126)');
        }
    }

    /**
     * 改变父子进程的登记和删组顺序，验证命名排他性与分组并集。
     * @param bool $cluster 是否使用集群客户端
     * @return void
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 复核用例时注意：reverse 由子进程先占用另一指纹；其他场景先写入 red，子进程在登记 blue 前暂停。
     */
    #[DataProvider('servers')]
    public function testConcurrentRegistrationAndGroupRemoval(bool $cluster): void
    {
        $container = Fixture::container(['query' => ['enabled' => true, 'namespace' => $this->scope, 'store' => 'query.redis']]);
        // 共享同一存储范围以检验跨进程的登记次序。
        $container->set('query.redis', $this->store($this->client($cluster)));
        $pdo = Fixture::pdo();
        $pdo->exec("INSERT INTO mc_entities(id,name) VALUES(78125,'old'),(78126,'other')");
        try {
            foreach (['reverse', 'merge', 'delete-first', 'delete-last'] as $action) {
                // reverse 由子进程先占用另一指纹；其他场景先写入 red，子进程在登记 blue 前暂停。
                $reverse = $action === 'reverse';
                // 登记竞争需要一个已有名称；反向竞争必须留空，让子进程先取得许可。
                if (! $reverse) {
                    $pdo->exec("UPDATE mc_entities SET name='old' WHERE id=78125");
                    // 每轮先刷新到已知标签集，清除上轮附带的分组。
                    $this->query()->clearCache('owner', tags: ['red'])->find(78125);
                }
                // 反向竞争由子进程先预留，普通场景在补登记前暂停，两者必须访问相同实例。
                $worker = proc_open([PHP_BINARY, __DIR__ . '/../Support/query-worker.php', $this->scope,
                    $cluster ? 'cluster' : 'single', $reverse ? 'reverse' : 'register'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
                self::assertIsResource($worker);
                try {
                    stream_set_timeout($pipes[1], 5);
                    // 核对屏障阶段后才允许父进程操作，防止在错误时序下断言碰巧通过。
                    self::assertSame($reverse ? "before_publish\n" : "before_register\n", fgets($pipes[1]));
                    Fixture::$selects = 0;
                    // 子进程已经持有名称，父进程用另一指纹竞争时应在首次 SQL 前被拒绝。
                    if ($reverse) {
                        try {
                            // 通过现有名称读取以观察竞争时的有效归属。
                            $this->query()->withCache('owner')->find(78125);
                            self::fail('Expected exclusive reservation');
                        } catch (QueryCacheKeyConflictException) {
                            // 只检查冲突类型会漏掉先回源再拒绝的错误时序。
                            self::assertSame(0, Fixture::$selects);
                        }
                    } else {
                        // 人为制造数据库与快照的差异，通过返回值辨认子进程是否重新回源。
                        $pdo->exec("UPDATE mc_entities SET name='new' WHERE id=78125");
                        // 追加绿色分组时必须复放旧值，避免把登记误做刷新。
                        self::assertSame('old', $this->query()->withCache(tags: ['green'])->find(78125)->getAttribute('name'));
                        // 在允许子进程登记前先失效，旧候选不能继续获得新标签。
                        if ($action === 'delete-first') {
                            // 在另一进程登记期间推进分组版本。
                            self::assertTrue(TestEntity::forgetCache(tags: ['green']));
                        }
                    }
                    fwrite($pipes[0], "resume\n");
                    // green 已删除时旧快照整体失效，子进程须回源一次；其余登记应直接复用 old。
                    self::assertSame(match ($action) {
                        // 父进程竞争失败不应撤销子进程原许可，另一主键仍能发布。
                        'reverse' => "other:1\n",
                        // 登记前已经失效，只能查询数据库读取新值。
                        'delete-first' => "new:1\n",
                        // 登记先完成时旧代仍有效，补标签不应额外执行 SQL。
                        default => "old:0\n",
                    }, fgets($pipes[1]));
                } finally {
                    fclose($pipes[0]);
                    fclose($pipes[1]);
                    // 子进程应按屏障协议正常结束，不能因崩溃跳过断言。
                    self::assertSame(0, proc_close($worker));
                }
                // 按原标签删除可以证明竞争失败没有破坏子进程的名称和标签关联。
                if ($reverse) {
                    // 原名称与初始标签应保持关联直到精确删除。
                    self::assertTrue(TestEntity::forgetCache('owner', ['red']));
                } elseif ($action === 'delete-last') {
                    // 等子进程确认登记后再删 blue，下一次匿名读取也必须回源。
                    self::assertTrue(TestEntity::forgetCache(tags: ['blue']));
                    // 组失效后用匿名查询确认旧载荷不再可见。
                    self::assertSame('new', $this->query()->withCache()->find(78125)->getAttribute('name'));
                    self::assertSame(1, Fixture::$selects);
                    continue;
                } else {
                    // 未在登记后立即删除的场景还需区分标签合并与删除后的新登记。
                    // 合并时以新标签读取仍应命中原快照，不能因追加标签重新加载。
                    if ($action === 'merge') {
                        // 蓝色分组的加入不应触发第二次加载。
                        self::assertSame('old', $this->query()->withCache(tags: ['blue'])->find(78125)->getAttribute('name'));
                    }
                    // 只有合并场景保留旧代的绿色标签。
                    self::assertSame($action === 'merge', TestEntity::forgetCache('owner', ['green']));
                    // 先删后登记时只保留新代的 blue，旧代 green 不得继续参与删除。
                    if ($action === 'delete-first') {
                        // 新代蓝色关联必须可以独立用于精确删除。
                        self::assertTrue(TestEntity::forgetCache('owner', ['blue']));
                    }
                }
                self::assertSame(0, Fixture::$selects);
            }
        } finally {
            $pdo->exec('DELETE FROM mc_entities WHERE id IN (78125,78126)');
        }
    }

    /**
     * 在真实 SQL 返回与发布之间插入等待、接管、删除或改绑，检查旧加载者不能恢复失效结果。
     * @param bool $cluster 是否使用集群客户端
     * @return void
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 复核用例时注意：每轮子进程固定读到 old 并持有 owner。父进程改库后，先证明异指纹竞争没有执行 SQL。
     */
    #[DataProvider('servers')]
    public function testProcessBarrierBeforePublication(bool $cluster): void
    {
        $container = Fixture::container(['query' => ['enabled' => true, 'namespace' => $this->scope, 'store' => 'query.redis']]);
        // 让父进程通过真实存储观察子进程的加载许可。
        $container->set('query.redis', $this->store($this->client($cluster)));
        $pdo = Fixture::pdo();
        $pdo->exec("INSERT INTO mc_entities(id,name) VALUES(78125,'old'),(78126,'other')");
        try {
            // 每轮子进程固定读到 old 并持有 owner。父进程改库后，先证明异指纹竞争没有执行 SQL。
            foreach (['wait', 'refresh', 'delete', 'tags', 'rebind'] as $action) {
                $pdo->exec("UPDATE mc_entities SET name='old' WHERE id=78125");
                // 让独立进程持有发布许可，同一隔离范围下才能验证跨进程撤销。
                $worker = proc_open([PHP_BINARY, __DIR__ . '/../Support/query-worker.php', $this->scope, $cluster ? 'cluster' : 'single'],
                    [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
                self::assertIsResource($worker);
                try {
                    stream_set_timeout($pipes[1], 5);
                    // 收到明确的发布前通知才允许改变归属。
                    self::assertSame("before_publish\n", fgets($pipes[1]));
                    $pdo->exec("UPDATE mc_entities SET name='new' WHERE id=78125");
                    Fixture::$selects = 0;
                    try {
                        // 用不同主键验证预留期间名称已有排他性。
                        $this->query()->withCache('owner')->find(78126);
                        self::fail('Reservation must be exclusive');
                    } catch (QueryCacheKeyConflictException) {
                        // 核对预留期间的异指纹竞争在执行 SQL 前即被拒绝。
                        self::assertSame(0, Fixture::$selects);
                    }
                    // 等待者要先观察持有者仍在加载，再通过管道恢复子进程。
                    if ($action === 'wait') {
                        // 等待分支必须先观察到 busy 再放行，否则只验证了普通热读。
                        $client = $this->client($cluster);
                        $waiter = new RedisQueryCacheStore(static function (Closure $call) use ($client, $pipes) {
                            $reply = $call($client);
                            // 仅实际收到忙状态才解除屏障，避免退化为预热后的普通命中。
                            if ($reply === ['busy']) {
                                fwrite($pipes[0], "resume\n");
                            }
                            return $reply;
                        });
                        $container->set('query.redis', $waiter);
                        // 等待者应复用持有者的结果再追加自己的蓝色标签。
                        self::assertSame('old', $this->query()->withCache('waiter', tags: ['blue'])->find(78125)->getAttribute('name'));
                        self::assertSame(0, Fixture::$selects);
                        // 用受控客户端观察脚本忙响应，精确安排放行时机。
                        $container->set('query.redis', $this->store($client));
                        // 等待者新名称也应继承原有红色分组。
                        self::assertTrue(TestEntity::forgetCache('waiter', ['red']));
                    } elseif ($action === 'refresh') {
                        // 新刷新先取得后继许可，旧进程恢复后不得覆盖这次发布。
                        $this->query()->clearCache()->find(78125);
                    } elseif ($action === 'tags') {
                        // 切换标签版本验证无需枚举指纹也能阻止旧许可回填。
                        self::assertTrue(TestEntity::forgetCache(tags: ['red']));
                    } else {
                        // 先撤销原名称，分别覆盖保持缺失与立即改绑两种后续状态。
                        self::assertTrue(TestEntity::forgetCache('owner'));
                        // 将名称交给不同主键，触发旧进程发布时必须报告的名称冲突。
                        if ($action === 'rebind') {
                            // 将已释放的名称交给另一指纹，制造在途发布冲突。
                            $this->query()->withCache('owner')->find(78126);
                        }
                    }
                    // 其他分支到这里已经撤销旧许可。原调用仍可返回 old，只有改绑必须报告冲突。
                    if ($action !== 'wait') {
                        fwrite($pipes[0], "resume\n");
                    }
                    // 改绑必须报告冲突，其他撤权场景仍能返回查出的旧行，但都只能查库一次。
                    self::assertSame($action === 'rebind' ? "conflict:1\n" : "old:1\n", fgets($pipes[1]));
                } finally {
                    fclose($pipes[0]);
                    fclose($pipes[1]);
                    $exit = proc_close($worker);
                }
                self::assertSame(0, $exit);
                Fixture::$selects = 0;
                // 旧进程退出后匿名查询仍应得到后继数据。
                self::assertSame('new', $this->query()->withCache()->find(78125)->getAttribute('name'));
                // 仅刷新已预先发布 new；等待分支已删除合并后的条目，和其他删除场景一样需要回源。
                self::assertSame($action === 'refresh' ? 0 : 1, Fixture::$selects);
                // 冲突结束后读取新归属，确认旧进程的清理没有删除后继绑定。
                if ($action === 'rebind') {
                    // 改绑成功的查询不能被旧许可的清理误删。
                    self::assertSame('other', $this->query()->withCache('owner')->find(78126)->getAttribute('name'));
                }
                // 验证刷新继承原有名称和标签，旧许可释放后它们仍应可用。
                if ($action === 'refresh') {
                    // 刷新没有指定新标签时应保留原来的红色关联。
                    self::assertTrue(TestEntity::forgetCache('owner', ['red']));
                }
            }
        } finally {
            $pdo->exec('DELETE FROM mc_entities WHERE id IN (78125,78126)');
        }
    }

    /**
     * 精确失效第一页不应触及空页，标签并集失效则同时清除两页。
     * @param bool $cluster 是否使用集群客户端
     * @return void
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 复核用例时注意：总数为一，越界的第二页仍执行统计和取行两条 SQL，force 允许复用空页。
     */
    #[DataProvider('servers')]
    public function testPaginationAndGroupDeletion(bool $cluster): void
    {
        $container = Fixture::container(['query' => ['enabled' => true, 'namespace' => $this->scope, 'store' => 'query.redis']]);
        // 为分页和组删除提供跨请求共享的真实存储。
        $container->set('query.redis', $this->store($this->client($cluster)));
        // 加载框架分页接口绑定，使总数与页内容按原生规则构造。
        foreach ((new \Hyperf\Paginator\ConfigProvider())()['dependencies'] as $interface => $implementation) {
            $container->define($interface, $implementation);
        }
        $pdo = Fixture::pdo();
        $pdo->exec("INSERT INTO mc_entities(id,name) VALUES(78127,'page')");
        try {
            // 总数为一，越界的第二页仍执行统计和取行两条 SQL，force 允许复用空页。
            $page = function (int $number, array $tags = []) {
                $query = $this->query();
                $query->where('id', 78127);
                // 固定列和页大小，允许越界空页与普通页分别登记。
                return $query->withCache(force: true, tags: $tags)->paginate(1, ['id'], 'p', $number);
            };
            // 第一页保存实际行并加入首个分组。
            self::assertCount(1, $page(1, ['a'])->items());
            // 第二页无行仍需保存自己的分页快照。
            self::assertCount(0, $page(2, ['b'])->items());
            self::assertSame(4, Fixture::$selects);
            $query = $this->query();
            $query->where('id', 78127);
            // 用完整分页参数精确重建第一页的指纹。
            self::assertTrue($query->forgetCache('paginate', [1, ['id'], 'p', 1]));
            // 第一页删除后第二页仍应保有原始总数。
            self::assertSame(1, $page(2)->total());
            self::assertSame(4, Fixture::$selects);
            $page(1, ['a']);
            self::assertSame(6, Fixture::$selects);
            // 一次推进两个分组，覆盖已删页与仍有效的空页。
            self::assertTrue(TestEntity::forgetCache(tags: ['a', 'b']));
            $page(1);
            $page(2);
            self::assertSame(10, Fixture::$selects);
        } finally {
            $pdo->exec('DELETE FROM mc_entities WHERE id=78127');
        }
    }

    /**
     * 在字段截止毫秒附近反复申请同名许可，验证过期占位不会被判为损坏。
     * @param bool $cluster 是否使用三主集群
     * @return void
     * @throws QueryCacheException 获取、发布或释放许可失败
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @throws RandomException 无法生成加载令牌
     * @prompt Redis 可能在剩余寿命为零时仍返回字段，连续申请覆盖忙等待和到期后重建。
     */
    #[DataProvider('servers')]
    public function testLeaseDeadlineReacquisition(bool $cluster): void
    {
        // 同一连接连续访问同一槽，避免建立连接的时间跨过整个租期。
        $store = $this->store($this->client($cluster));
        $target = $this->target('boundary', 'owner');
        $old = $store->acquire($target, false, 1)->permit;
        self::assertNotNull($old);
        // 有限次竞争，不依赖客户端与 Redis 的时钟同步，也不要求某次必定处于忙状态。
        for ($attempt = 0; $attempt < 128; ++$attempt) {
            $store->acquire($target, false, 1);
        }
        // 等最后一次短预留失效，再建立可用于核对迟到发布的稳定许可。
        usleep(10000);
        $next = $store->acquire($target, false, 3000)->permit;
        self::assertNotNull($next);
        // 旧名称已经重新登记，旧发布和随后释放都不能影响新占位。
        self::assertSame(PublishResult::BindingChanged, $store->publish($old, 'late', 10));
        $store->release($old);
        // 新持有者仍有发布权，验证没有被旧任务误删。
        self::assertSame(PublishResult::Published, $store->publish($next, 'current', 10));
    }

    /**
     * 验证接管、租期结束及名称重绑时的旧许可失效规则。
     * @param bool $cluster 是否使用集群客户端
     * @return void
     * @throws RandomException 无法生成隔离标识或加载令牌
     * @throws JsonException 查询快照编码失败
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 复核用例时注意：补登记需要真实可解码的快照，避免纯字符串绕过版本与身份检查。
     */
    #[DataProvider('servers')]
    public function testTakeoverExpiryAndRebinding(bool $cluster): void
    {
        // 首个客户端保留加载许可供接管后重放。
        $a = $this->store($this->client($cluster));
        // 独立连接模拟另一进程对同一范围发起竞争。
        $b = $this->store($this->client($cluster));
        $named = $this->target('one', 'k', ['a', 'b']);
        $plain = $this->target('one');
        $old = $a->acquire($named, true, 3000)->permit;
        // 普通读取不得夺取在途写者的许可。
        self::assertNull($b->acquire($plain, false, 3000)->permit);
        $new = $b->acquire($plain, true, 3000)->permit;
        self::assertSame($old->bindings, $new->bindings);
        self::assertEquals($old->tagVersions, $new->tagVersions);
        // 后继接管使旧令牌失去发布权。
        self::assertSame(PublishResult::Superseded, $a->publish($old, 'old', 30));
        $a->release($old);
        // 补登记需要真实可解码的快照，避免纯字符串绕过版本与身份检查。
        $snapshot = new QuerySnapshot();
        $snapshot->capture([['name' => 'new']]);
        $payload = $snapshot->encode($plain->verification);
        // 只允许接管者提交自己的载荷。
        self::assertSame(PublishResult::Published, $b->publish($new, $payload, 30));
        // 为同一指纹追加名称和两个标签，验证关联并集。
        $hit = $a->acquire($this->target('one', 'k2', ['b', 'c']), false, 3000)->hit;
        self::assertSame($payload, $hit->payload);
        self::assertEqualsCanonicalizing(['a', 'b', 'c'], $hit->tags);
        self::assertLessThanOrEqual(30000, $hit->remainingMs);
        // 显式刷新仅保留指定分组，名称仍由原条目继承。
        $replacement = $a->acquire($this->target('one', null, ['c']), true, 3000)->permit;
        // 用另一连接撤销已被替换的旧分组。
        $b->forget(new ForgetTarget($this->scope, null, null, ['a', 'b']));
        // 旧组撤销不应影响仅依赖新组的刷新。
        self::assertSame(PublishResult::Published, $a->publish($replacement, 'third', 30));
        // 匿名命中只应返回替换后的有效分组。
        self::assertSame(['c'], $a->acquire($plain, false, 3000)->hit->tags);
        $pending = $a->acquire($plain, true, 3000)->permit;
        // 使当前许可所依赖的标签版本发生变化。
        $b->forget(new ForgetTarget($this->scope, null, null, ['c']));
        // 旧版本的许可不能把删除前的结果重新写回。
        self::assertSame(PublishResult::TagInvalidated, $a->publish($pending, 'late', 60));
        // 让另一指纹取得已失效名称的使用权。
        $other = $b->acquire($this->target('two', 'k'), false, 3000)->permit;
        // 旧发布应优先报告异指纹改绑冲突。
        self::assertSame(PublishResult::KeyConflict, $a->publish($pending, 'late', 60));
        $fresh = $a->acquire($plain, false, 3000)->permit;
        $a->release($pending);
        // 冲突不得撤销新所有者的许可。
        self::assertSame(PublishResult::Published, $b->publish($other, 'other', 30));
        // 原指纹仍可凭新许可独立发布。
        self::assertSame(PublishResult::Published, $a->publish($fresh, 'fresh', 30));
        // 失效前的第二个名称不得因原指纹重建而复活。
        self::assertSame('Absent', $b->forget(new ForgetTarget($this->scope, null, 'k2', []))->status);
        // 精确删除须返回新所有者的指纹供本地同步。
        self::assertSame(md5('two'), $b->forget(new ForgetTarget($this->scope, null, 'k', []))->fingerprint);
        // 此处需要 Redis 的真实字段期限届满；同一名称重新预留后旧绑定代次不得再发布。
        $expired = $a->acquire($named, true, 10)->permit;
        usleep(30000);
        $next = $b->acquire($named, false, 3000)->permit;
        // 过期加载者不能覆盖同名的新代绑定。
        self::assertSame(PublishResult::BindingChanged, $a->publish($expired, 'late', 30));
        $a->release($expired);
        // 新代发布不应受旧许可失败影响。
        self::assertSame(PublishResult::Published, $b->publish($next, 'next', 30));
    }

    /**
     * 区分 Redis 字节校验失败与回源 SQL 失败，二者都不能遗留新别名。
     * @param bool $cluster 是否使用集群客户端
     * @return void
     * @throws RandomException 无法生成隔离标识或加载令牌
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 复核用例时注意：只篡改载荷，保留元数据中的原校验和，确保脚本在补登记之前发现不一致。
     */
    #[DataProvider('servers')]
    public function testCorruptionAndFailedRefresh(bool $cluster): void
    {
        $client = $this->client($cluster);
        $store = $this->store($client);
        $key = 'mcq:v1:{' . $this->scope . '}';
        $target = $this->target('one', 'k');
        $permit = $store->acquire($target, false, 3000)->permit;
        // 先确认正常发布，再破坏字段以隔离损坏读取路径。
        self::assertSame(PublishResult::Published, $store->publish($permit, 'good', 30));
        // 只篡改载荷，保留元数据中的原校验和，确保脚本在补登记之前发现不一致。
        $client->hSet($key, 'd:' . $target->fingerprint, 'damaged');
        try {
            // 新增名称时必须先发现已有快照损坏。
            $store->acquire($this->target('one', 'new'), false, 3000);
            self::fail('Corrupt payload must not gain aliases');
        } catch (QueryCacheStorageException) {
            // 存储失败不能留下部分写入的新别名，核对后端实际字段。
            self::assertFalse($client->hExists($key, 'a:new'));
        } finally {
            $client->del($key);
        }
        $container = Fixture::container(['query' => ['enabled' => true, 'namespace' => $this->scope, 'store' => 'query.redis']]);
        $container->set('query.redis', $store);
        try {
            // 用不存在的列在获得许可后制造 SQL 失败。
            $this->query()->clearCache('failed')->get(['missing_column']);
            self::fail('Expected SQL failure');
        } catch (\Hyperf\Database\Exception\QueryException) {
            // SQL 失败后尝试将同一名称用于不同主键，检查残余预留没有阻塞后续读取。
            self::assertNull($this->query()->withCache('failed')->find(78128));
            // 另一主键应能复用失败刷新释放的名称。
            self::assertNull($this->query()->withCache('failed')->find(78129));
        }
    }

    /**
     * 启动校验成功不保证后续连接可用，匿名读可回源，严格操作必须失败。
     * @return void
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 连接关闭后在借出阶段报错，避免 phpredis 隐式连接默认端口掩盖故障。
     */
    public function testDisconnectAfterBoot(): void
    {
        $redis = Fixture::redis();
        $store = new RedisQueryCacheStore(static function (Closure $call) use ($redis) {
            // 只借出仍连接的实例，禁止执行命令时自动重连到本机 6379。
            if (! $redis->isConnected()) {
                throw new RedisException('Test connection closed');
            }
            return $call($redis);
        });
        $store->verify();
        // 先用真实连接完成启动校验，再断开同一连接。
        $redis->close();
        // 确认后续借用会进入故障分支，避免把正常的数据库缺行误判为降级成功。
        self::assertFalse($redis->isConnected());
        $container = Fixture::container(['query' => ['enabled' => true, 'namespace' => $this->scope, 'store' => 'query.redis']]);
        $container->set('query.redis', $store);
        // 匿名读在连接断开后仍可从数据库确认缺行。
        self::assertNull($this->query()->withCache()->find(78128));
        foreach (['withCache', 'clearCache'] as $method) {
            try {
                // 有名称的读取和刷新无法保证登记时必须显式失败。
                $this->query()->{$method}('k')->find(78128);
                self::fail('Expected storage failure');
            } catch (QueryCacheStorageException $error) {
                // 失败必须定位到预留阶段，额外 SQL 会暴露不该发生的降级。
                self::assertSame('acquire', $error->operation);
                self::assertSame(1, Fixture::$selects);
            }
        }
    }

    /**
     * 分别验证容量拒绝、分组版本消失、绑定丢失以及错误 Redis 键类型。
     * @param bool $cluster 是否使用集群客户端
     * @return void
     * @throws RandomException 无法生成隔离标识或加载令牌
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 复核用例时注意：标签缺失使旧条目逻辑失效；新预留的名称字段消失则必须阻止该次发布。
     */
    #[DataProvider('servers')]
    public function testLimitsMissingFieldsAndWrongType(bool $cluster): void
    {
        $client = $this->client($cluster);
        $store = $this->store($client);
        $key = 'mcq:v1:{' . $this->scope . '}';
        $target = $this->target('one', 'k', ['a'], 1);
        $permit = $store->acquire($target, false, 3000)->permit;
        // 用已确认发布的记录作为缺字段测试基准。
        self::assertSame(PublishResult::Published, $store->publish($permit, 'ok', 30));
        $before = $client->hGetAll($key);
        foreach ([$this->target('one', 'k2', [], 1), $this->target('one', null, ['b'], 1)] as $query) {
            try {
                $store->acquire($query, false, 3000);
                self::fail('Expected registration limit');
            } catch (QueryCacheInvalidArgumentException) {
                // 超限应在任何修改前拒绝，比较整个 Hash 以发现部分登记。
                self::assertEquals($before, $client->hGetAll($key));
            }
        }
        // 标签缺失使旧条目逻辑失效；新预留的名称字段消失则必须阻止该次发布。
        $client->hDel($key, 't:a');
        $reload = $store->acquire($target, false, 3000)->permit;
        self::assertNotSame($permit->tagVersions, $reload->tagVersions);
        $client->hDel($key, 'a:k');
        // 缺失的绑定不能由尚在回源的旧许可擅自恢复。
        self::assertSame(PublishResult::BindingChanged, $store->publish($reload, 'lost', 30));
        $store->release($reload);
        $client->setex($key, 5, 'wrong');
        $this->expectException(QueryCacheStorageException::class);
        $store->acquire($target, true, 3000);
    }
}
