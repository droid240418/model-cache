<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Unit;

use Closure;
use Generator;
use Hyperf\Collection\Collection;
use Hyperf\Collection\LazyCollection;
use Hyperf\Config\Config;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Database\ConnectionResolver;
use Hyperf\Database\ConnectionResolverInterface;
use Hyperf\Database\Model\Builder as ModelBuilder;
use Hyperf\Database\Model\Collection as ModelCollection;
use Hyperf\Database\Model\Events\Retrieved;
use Hyperf\Database\Model\Model;
use Hyperf\Database\Model\SoftDeletingScope;
use Hyperf\Database\MySqlConnection;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSource;
use Hyperf\Event\EventDispatcher;
use Hyperf\Event\ListenerProvider;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Exception\QueryCacheConfigurationException;
use Hyperf\ModelCache\Exception\QueryCacheInvalidArgumentException;
use Hyperf\ModelCache\Exception\QueryCacheSerializationException;
use Hyperf\ModelCache\Exception\QueryCacheStorageException;
use Hyperf\ModelCache\Listener\QueryCacheBootListener;
use Hyperf\ModelCache\Query\CallbackBuilder;
use Hyperf\ModelCache\Query\CallbackCodec;
use Hyperf\ModelCache\Query\CallbackQuery;
use Hyperf\ModelCache\Query\CallbackShape;
use Hyperf\ModelCache\Query\QueryCacheManager;
use Hyperf\ModelCache\Query\QueryPlan;
use Hyperf\ModelCache\Query\QuerySettings;
use Hyperf\ModelCache\Query\QuerySnapshot;
use Hyperf\ModelCache\Query\Store\CallbackQueryStore;
use Hyperf\ModelCache\Query\Store\Psr16QueryCacheStore;
use Hyperf\ModelCache\Query\Store\PublishResult;
use Hyperf\ModelCache\Query\Store\QueryTarget;
use Hyperf\Paginator\ConfigProvider;
use Hyperf\Paginator\LengthAwarePaginator;
use Hyperf\Paginator\Paginator;
use HyperfTest\ModelCache\Support\ChainEntity;
use HyperfTest\ModelCache\Support\MemoryQueryStore;
use HyperfTest\ModelCache\Support\ProbeCollection;
use HyperfTest\ModelCache\Support\ProbeEntity;
use HyperfTest\ModelCache\Support\TestEntity;
use JsonException;
use LogicException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionMethod;
use ReflectionProperty;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Throwable;

/**
 * 在独立内存库验证闭包缓存的公开入口和底层协议。
 * @prompt 使用真实 ORM 事件与 SQL 计数区分结果复放和再次水合。
 */
final class CallbackPrototypeTest extends TestCase
{
    private ?ContainerInterface $previous;
    private MySqlConnection $db;
    private int $events = 0;

    /**
     * 安装只属于当前用例的解析器和事件分派器。
     * @return void
     * @throws PDOException 内存数据库初始化失败
     * @prompt 仅用 MySQL 编译器配合 SQLite，不访问业务连接。
     */
    protected function setUp(): void
    {
        // 无容器进程在用例结束后应恢复为空。
        $this->previous = ApplicationContext::hasContainer() ? ApplicationContext::getContainer() : null;
        // 沿用分页包的真实依赖，避免替身掩盖集合类型变化。
        $container = new Container(new DefinitionSource((new ConfigProvider())()['dependencies']));
        ApplicationContext::setContainer($container);
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE dynamic_entities (id INTEGER PRIMARY KEY, name TEXT, secret TEXT)');
        $pdo->exec("INSERT INTO dynamic_entities VALUES (1,'a','private'),(2,'b',NULL)");
        $this->db = new MySqlConnection($pdo, 'prototype', '', ['driver' => 'mysql']);
        $this->db->enableQueryLog();
        // 保持原有缓存关闭，确保每次真实取行都出现在计数中。
        $container->set(ConfigInterface::class, new Config([]));
        // 所有模型必须共用被观测的连接。
        $container->set(ConnectionResolverInterface::class, new ConnectionResolver(['default' => $this->db]));
        $listeners = new ListenerProvider();
        $listeners->on(Retrieved::class, function (): void {
            ++$this->events;
        });
        // 单独记录事件，避免仅凭 SQL 数判断复放是否无副作用。
        $container->set(EventDispatcherInterface::class, new EventDispatcher($listeners));
    }

    /**
     * 归还原容器，避免其他用例访问临时表。
     * @return void
     * @prompt 必须同时恢复无容器和已有容器两种初态。
     */
    protected function tearDown(): void
    {
        // 公开 setter 不接受 null，直接恢复用例前的引用。
        (new ReflectionProperty(ApplicationContext::class, 'container'))->setValue(null, $this->previous);
    }

    /**
     * 为公开实例方法启用独立请求缓存。
     * @return TestEntity 绑定到真实内存表的调用实例
     * @throws Throwable 用例容器或模型初始化失败
     * @prompt 默认不开 ORM 查询缓存，避免掩盖闭包重复回源。
     */
    private function callbackModel(): TestEntity
    {
        $container = ApplicationContext::getContainer();
        self::assertInstanceOf(Container::class, $container);
        $config = new Config(['model_cache' => ['context' => ['enabled' => true], 'callback_query' => ['enabled' => true]]]);
        $container->set(ConfigInterface::class, $config);
        // 必须沿用实例指定的动态表。
        return (new TestEntity())->setTable('dynamic_entities');
    }

    /**
     * 接入可推进时钟及注入故障的共享存储。
     * @param CallbackQueryStore|Psr16QueryCacheStore $store 实际协议适配器
     * @return TestEntity 绑定内存表的调用实例
     * @throws Throwable 初始化失败
     * @prompt 保持 ORM 自动查询缓存关闭，独立验证闭包共享路径。
     */
    private function sharedModel(CallbackQueryStore|Psr16QueryCacheStore $store): TestEntity
    {
        $model = $this->callbackModel();
        $container = ApplicationContext::getContainer();
        self::assertInstanceOf(Container::class, $container);
        $container->set('shared', $store);
        $config = $container->get(ConfigInterface::class);
        self::assertInstanceOf(Config::class, $config);
        // 缩短真实等待时间，租期仍使用独立的模拟时钟。
        $config->set('model_cache.query', ['store' => 'shared', 'mode' => $store instanceof CallbackQueryStore ? 'atomic' : 'basic', 'metadata_wait_ms' => 5]);
        return $model;
    }

    /**
     * 检查基础适配器的精确键、空值、过期和删除。
     * @return void
     * @throws Throwable 共享存储或模型调用失败
     * @prompt 不能依赖请求层模拟共享命中，过期时推进后端时钟。
     */
    public function testCallbackBasic(): void
    {
        $cache = $this->createMock(\Psr\SimpleCache\CacheInterface::class);
        $data = new \ArrayObject();
        // 缺失时必须返回适配器提供的哨兵。
        $cache->method('get')->willReturnCallback(static fn ($key, $default) => $data[$key] ?? $default);
        // 记录实际写入的位置和封装。
        $cache->method('set')->willReturnCallback(static function ($key, $value) use ($data) {
            // 外部键不能包含业务明文。
            self::assertMatchesRegularExpression('/^mcq\.d\.[a-f0-9]{32}$/D', $key);
            $data[$key] = $value;
            return true;
        });
        // 共享池仅删除指定键。
        $cache->method('delete')->willReturnCallback(static function ($key) use ($data) {
            unset($data[$key]);
            return true;
        });
        $clock = (object) ['now' => 0];
        // 使用正式 PSR-16 封装。
        $model = $this->sharedModel(new Psr16QueryCacheStore($cache, static fn () => $clock->now));
        // 首次写入合法空值。
        RequestScope::run(static fn () => $model->cacheQuery(static fn () => null, 'one', ttl: 1, force: true));
        // 请求关闭后仍能复放空值。
        self::assertNull($model->cacheQuery(static fn () => 'miss', 'one'));
        $clock->now = 1000;
        // 精确到期重载。
        self::assertSame(2, $model->cacheQuery(static fn () => 2, 'one'));
        $model->cacheQuery(static fn () => 3, 'two');
        // 刷新改变返回类型，必须替换旧载荷。
        $model->clearQueryCache(static fn () => new Collection([4]), 'one');
        // 共享集合应独立复放。
        self::assertSame([4], $model->cacheQuery(static fn () => new Collection(), 'one')->all());
        // 只删除目标键。
        self::assertTrue($model->forgetQueryCache('one'));
        self::assertCount(1, $data);
        // 其他键不受影响。
        self::assertSame(3, $model->cacheQuery(static fn () => 0, 'two'));
        // 同池、同表、同键，先只改变调用模型类型。
        $other = new /**
         * 使用原始模型工厂的独立类型。
         * @prompt 保持表和路由不变，单独验证模型身份。
         */ class extends TestEntity {};
        // 固定到同一张表，排除表名隔离的影响。
        $other->setTable($model->getTable());
        // 再切换 namespace，最后加入 ORM v2 结果。
        $config = ApplicationContext::getContainer()->get(ConfigInterface::class);
        self::assertInstanceOf(Config::class, $config);
        // 另一模型不能取得之前写入的 3。
        self::assertSame(4, $other->cacheQuery(static fn () => 4, 'two'));
        $config->set('model_cache.query.namespace', 'second');
        // 新命名空间必须重新加载。
        self::assertSame(5, $model->cacheQuery(static fn () => 5, 'two'));
        $config->set('model_cache.query.namespace', 'v1');
        $config->set('model_cache.query.enabled', true);
        $query = $model->newQuery();
        self::assertInstanceOf(\Hyperf\ModelCache\Query\QueryCacheBuilder::class, $query);
        // 同一缓存池内第四个独立指纹。
        self::assertCount(2, $query->withCache()->get());
        self::assertCount(4, $data);
        // 只删除默认命名空间的闭包键。
        self::assertTrue($model->forgetQueryCache('two'));
        self::assertCount(3, $data);
        // ORM 热读必须保持零新增 SQL。
        self::assertCount(2, $query->withCache()->get());
        // 两次读取只有冷读发出查询。
        self::assertCount(1, $this->db->getQueryLog());
        // ORM 精确删除同样不能删除另外两个闭包指纹。
        self::assertTrue($query->forgetCache('get'));
        self::assertCount(2, $data);
        // 其余模型和命名空间都仍可复放原值。
        self::assertSame(4, $other->cacheQuery(static fn () => 0, 'two'));
        $config->set('model_cache.query.namespace', 'second');
        // 跨命名空间验证原值。
        self::assertSame(5, $model->cacheQuery(static fn () => 0, 'two'));
        $this->expectException(QueryCacheConfigurationException::class);
        $model->forgetQueryCache(tags: ['group']);
    }

    /**
     * 按操作核对终态互斥、实际调用数及敏感值隔离。
     * @return void
     * @throws Throwable 测试容器或缓存操作失败
     * @prompt 进程累计指标仅比较本次增量，其他测试不能影响当前断言。
     */
    public function testCallbackCounters(): void
    {
        $model = $this->callbackModel();
        $before = QueryCacheManager::counters();
        $secret = 'private-value-4938';
        // 无可用层时区分绕过读取与不可用删除。
        $model->cacheQuery(static fn () => 1, $secret);
        $model->forgetQueryCache($secret);
        RequestScope::run(static function () use ($model, $secret): void {
            $model->cacheQuery(static fn () => $secret, $secret, tags: [$secret]);
            $model->cacheQuery(static fn () => 0, $secret);
            $model->forgetQueryCache($secret, ['other']);
            $model->forgetQueryCache($secret);
            $model->cacheQuery(static fn () => [], 'empty');
            // 不安全类型与超预算分别统计。
            $model->cacheQuery(static fn () => new \ArrayObject(), 'unsupported');
            // 单个字符串已占满单条上限，编码后必定超额。
            $model->cacheQuery(static fn () => str_repeat('x', 1048576), 'large');
        });
        $store = new /**
         * 提供共享命中及故障样本。
         * @prompt 验证适配器错误不会向外传递原始内容。
         */ class extends MemoryQueryStore implements CallbackQueryStore {};
        $model = $this->sharedModel($store);
        $model->clearQueryCache(static fn () => $secret, $secret);
        $model->cacheQuery(static fn () => 0, $secret);
        $store->fail = ['acquire'];
        try {
            $model->cacheQuery(static fn () => 0, $secret, tags: [$secret]);
            self::fail('Missing strict read failure.');
        } catch (QueryCacheStorageException $error) {
            // 诊断消息不能暴露键、标签、载荷或第三方细节。
            self::assertStringNotContainsString($secret, $error->getMessage());
            // 第三方原始异常也可能携带凭据。
            self::assertStringNotContainsString('Sensitive adapter detail', $error->getMessage());
        }
        $after = QueryCacheManager::counters();
        // 对所有成功和失败终态分别核对，不能重复计数。
        foreach (['loaded' => 2, 'hit_context' => 1, 'hit_shared' => 1, 'bypassed' => 4, 'failed' => 1,
            'deleted' => 1, 'unmatched' => 1, 'unavailable' => 1, 'invoked' => 6, 'unsupported' => 1, 'capacity' => 1, 'empty_skipped' => 1] as $name => $expected) {
            $key = 'callback_' . $name;
            // 首次出现的指标从零起算。
            self::assertSame($expected, $after[$key] - ($before[$key] ?? 0), $name);
        }
        // 包括未列入预期的其他指标，防止新增高基数键。
        self::assertStringNotContainsString($secret, serialize($after));
        // 每次加载令牌也必须留在后端协调层。
        self::assertStringNotContainsString($store->last->token, serialize($after));
    }

    /**
     * 逐项模拟原子发布拒绝、响应丢失及载荷损坏。
     * @return void
     * @throws Throwable 业务或测试夹具失败
     * @prompt 明确拒绝不能提升；已提交但响应丢失不能删除已发布值。
     */
    public function testCallbackSharedFailures(): void
    {
        $before = QueryCacheManager::counters();
        $store = new /**
         * 显式声明测试适配器支持新协议。
         * @prompt 基类仍用于验证旧适配器的拒绝路径。
         */
            class extends MemoryQueryStore implements CallbackQueryStore {};
        $model = $this->sharedModel($store);
        RequestScope::run(static function () use ($model, $store): void {
            $count = 0;
            $load = static function () use (&$count): int {
                return ++$count;
            };
            foreach ([PublishResult::LeaseExpired, PublishResult::Superseded, PublishResult::TagInvalidated, PublishResult::CapacityExceeded] as $status) {
                $store->outcome = $status;
                // 同键连续读取仍应回源，每次只执行一次。
                self::assertSame($count + 1, $model->cacheQuery($load, 'reject'));
            }
            foreach ([PublishResult::BindingChanged, PublishResult::KeyConflict] as $status) {
                $store->outcome = $status;
                try {
                    $model->cacheQuery($load, 'reject');
                    self::fail('Unexpected alias decision.');
                } catch (QueryCacheStorageException $error) {
                    // 闭包不允许出现别名决议。
                    self::assertSame('protocol', $error->stage);
                }
            }
            $store->outcome = null;
            $store->fail = ['after_commit'];
            try {
                $model->cacheQuery($load, 'lost', tags: ['x']);
                self::fail('Missing commit failure.');
            } catch (QueryCacheStorageException $error) {
                // 响应丢失不能推断未提交。
                self::assertSame('commit_unknown', $error->stage);
            }
            self::assertSame(7, $count);
            $store->fail = [];
            $store->corrupt = true;
            try {
                $model->cacheQuery($load, 'lost', tags: ['y']);
                self::fail('Corrupt candidate registered.');
            } catch (QueryCacheSerializationException) {
                // 补登记失败不能扩大删除范围。
                self::assertFalse($model->forgetQueryCache('lost', ['y']));
            }
            // 无标签仅降级一次，不覆盖已有值。
            self::assertSame(8, $model->cacheQuery($load, 'lost'));
            $store->corrupt = false;
            // 按令牌释放不能清除已提交的结果。
            self::assertSame(7, $model->cacheQuery($load, 'lost'));
            self::assertSame(8, $count);
            $store->fail = ['release'];
            $business = new QueryCacheStorageException('read', 'business');
            try {
                $model->cacheQuery(static function () use ($business, &$count) {
                    ++$count;
                    throw $business;
                }, 'business');
            } catch (QueryCacheStorageException $error) {
                // 业务异常优先于释放故障。
                self::assertSame($business, $error);
            }
            self::assertSame(9, $count);
        });
        $after = QueryCacheManager::counters();
        // 四次拒绝和一次损坏降级均绕过，协议、提交、严格损坏和业务错误合计五次失败。
        foreach (['lease_lost' => 3, 'capacity' => 1, 'commit_unknown' => 1, 'invalid_payload' => 2,
            'release_failure' => 1, 'invoked' => 9, 'bypassed' => 5, 'failed' => 5, 'hit_shared' => 1, 'unmatched' => 1] as $name => $expected) {
            $key = 'callback_' . $name;
            // 累计值可能来自前序测试，仅比较当前操作增量。
            self::assertSame($expected, $after[$key] - ($before[$key] ?? 0), $name);
        }
    }

    /**
     * 通过模型入口检查多条 SQL 组装、同键换闭包、标签合并与刷新。
     * @return void
     * @throws Throwable 查询执行或请求协调失败
     * @prompt 核对每一步累计次数，防止把仅缓存第一条 SQL 误判为整个结果命中。
     */
    public function testCallbackPublicLifecycle(): void
    {
        $model = $this->callbackModel();
        RequestScope::run(function () use ($model): void {
            $calls = 0;
            $load = static function (ModelBuilder $builder) use (&$calls): array {
                ++$calls;
                self::assertInstanceOf(CallbackBuilder::class, $builder);
                $count = $builder->count();
                // 独立克隆只读取第一条的名称。
                $name = (clone $builder)
                    // 仅取第一行展示字段。
                    ->where('id', 1)
                    ->value('name');
                return ['count' => $count, 'names' => [$name], 'call' => $calls];
            };
            $first = $model->cacheQuery($load, '0', 60, false, ['a', 'a']);
            self::assertSame(['count' => 2, 'names' => ['a'], 'call' => 1], $first);
            // 修改冷读返回值不能污染后续命中。
            $first['names'][0] = 'changed';
            $model->id = 999;
            // 换闭包、主键和 TTL 仍应命中原组装结果，追加标签 b。
            $hit = $model->cacheQuery(callback: static fn () => [], key: '0', ttl: 1, tags: ['b']);
            self::assertSame(['count' => 2, 'names' => ['a'], 'call' => 1], $hit);
            // 命中不能重新执行其中任意一条 SQL。
            self::assertCount(2, $this->db->getQueryLog());
            $new = $model->clearQueryCache(callback: $load, key: '0');
            self::assertSame(2, $new['call']);
            // 条件不匹配保留结果。
            self::assertFalse($model->forgetQueryCache('0', ['missing']));
            // 刷新后的读取不触发新闭包。
            self::assertSame($new, $model->cacheQuery($load, '0'));
            // 只有刷新增加两条 SQL。
            self::assertCount(4, $this->db->getQueryLog());
            // 空标签刷新继承命中时补入的 b。
            self::assertTrue($model->forgetQueryCache(key: '0', tags: ['b']));
            $model->cacheQuery($load, '0', tags: ['a']);
            self::assertSame(3, $calls);
            // 失效后两条 SQL 都重新执行。
            self::assertCount(6, $this->db->getQueryLog());
            $model->clearQueryCache(static fn () => 4, '0', tags: ['c']);
            // 非空分组刷新必须移除旧标签。
            self::assertFalse($model->forgetQueryCache('0', ['a']));
            // 组删除使用并集。
            self::assertTrue($model->forgetQueryCache(tags: ['c', 'd']));
            // 已无匹配项。
            self::assertFalse($model->forgetQueryCache('0', ['c']));
            // 无过滤删除可重复执行。
            self::assertTrue($model->forgetQueryCache('0'));
        });
    }

    /**
     * 在公开入口直接返回 ORM 集合，反复修改结果并观察 SQL 与事件。
     * @return void
     * @throws Throwable 查询或复放失败
     * @prompt 每次命中均需全新的集合和模型，不能用重复水合获得独立对象。
     */
    public function testCallbackReturnsModelCollection(): void
    {
        $model = $this->callbackModel();
        RequestScope::run(function () use ($model): void {
            // 保留无主键的别名投影。
            $load = static fn (ModelBuilder $builder) => $builder->get(['name as label']);
            $cold = $model->cacheQuery($load, 'rows');
            self::assertInstanceOf(ModelCollection::class, $cold);
            self::assertSame(2, $this->events);
            $first = $cold->first();
            $first->setAttribute('label', 'cold');
            $cold->pop();
            $hot = $model->cacheQuery($load, 'rows');
            self::assertNotSame($cold, $hot);
            self::assertCount(2, $hot);
            $row = $hot->first();
            self::assertInstanceOf(TestEntity::class, $row);
            self::assertNotSame($first, $row);
            // 不补主键，原值与当前属性必须完全一致。
            self::assertSame(['label' => 'a'], $row->getRawOriginal());
            // 恢复后模型仍处于持久化且没有变更的状态。
            self::assertFalse($row->isDirty());
            self::assertTrue($row->exists);
            $row->setAttribute('label', 'hot');
            $hot->pop();
            $again = $model->cacheQuery($load, 'rows');
            self::assertCount(2, $again);
            // 热读修改也不能污染后续结果。
            self::assertSame('a', $again->first()->getAttribute('label'));
            self::assertSame(2, $this->events);
            // 两次命中均没有额外 SQL。
            self::assertCount(1, $this->db->getQueryLog());
        });
    }

    /**
     * 检查空集合、空页、普通集合内嵌对象及真实 ORM 分页。
     * @return void
     * @throws Throwable 查询或复放失败
     * @prompt 总数非零的空页也需 force，普通集合中的对象不得跨命中共享。
     */
    public function testCallbackCollectionsAndPages(): void
    {
        $model = $this->callbackModel();
        RequestScope::run(function () use ($model): void {
            // 分别覆盖两种空集合和两种空分页器。
            foreach ([new Collection(), new ModelCollection(), new LengthAwarePaginator([], 5, 2, 4), new Paginator([], 2, 4)] as $empty) {
                $model->clearQueryCache(static fn () => $empty, 'empty');
                // 未强制保存的空值需要再次执行闭包。
                self::assertSame('miss', $model->cacheQuery(static fn () => 'miss', 'empty'));
                $model->clearQueryCache(static fn () => $empty, 'empty', force: true);
                $restored = $model->cacheQuery(static fn () => null, 'empty');
                self::assertInstanceOf($empty::class, $restored);
                self::assertNotSame($empty, $restored);
                self::assertCount(0, $restored);
            }
            $load = static function (ModelBuilder $builder): Collection {
                // 两个分页查询分别使用独立的模型对象。
                $full = (clone $builder)->paginate(1, ['*'], 'p', 1);
                $simple = $builder->simplePaginate(1, ['*'], 's', 2);
                // 键和嵌套对象都要保持原始类型。
                return new Collection([7 => $full, '02' => $simple, 'info' => (object) ['value' => 1]]);
            };
            $cold = $model->cacheQuery($load, 'mixed');
            $cold['info']->value = 2;
            $hot = $model->cacheQuery($load, 'mixed');
            self::assertSame(Collection::class, $hot::class);
            // 非连续数字键不能重排。
            self::assertSame([7, '02', 'info'], array_keys($hot->all()));
            self::assertSame(1, $hot['info']->value);
            $full = $hot[7];
            self::assertInstanceOf(LengthAwarePaginator::class, $full);
            self::assertInstanceOf(Paginator::class, $hot['02']);
            // 总数与当前页的模型类型仍可用。
            self::assertSame(2, $full->total());
            // 简单分页末页恰好满页。
            self::assertFalse($hot['02']->hasMorePages());
            // 分页器中的集合也必须保持 ORM 类型。
            self::assertInstanceOf(ModelCollection::class, $full->getCollection());
            // 总数、第一页、简单分页各一条 SQL。
            self::assertCount(3, $this->db->getQueryLog());
        });
    }

    /**
     * 额外模型必须在本地登记，撤销登记后不能读取旧条目或补标签。
     * @return void
     * @throws Throwable 模型初始化或请求协调失败
     * @prompt 同一个键连续切换许可，排除只在写入时校验类型的实现。
     */
    public function testCallbackModelPermission(): void
    {
        $model = $this->callbackModel();
        // 从额外模型的固定默认表真实水合，保留 Builder 设置的连接名。
        $this->db->statement('CREATE TABLE mc_entities (id INTEGER PRIMARY KEY)');
        $this->db->statement('INSERT INTO mc_entities VALUES (7)');
        // 禁止用手工构造的模型替代实际查询状态。
        $other = ProbeEntity::query()->firstOrFail();
        // 配置变更模拟新部署收紧许可。
        $config = ApplicationContext::getContainer()->get(ConfigInterface::class);
        self::assertInstanceOf(Config::class, $config);
        RequestScope::run(static function () use ($model, $other, $config): void {
            // 未登记模型使整个集合跳过，即使允许空值也一样。
            $load = static fn () => new ModelCollection([$other]);
            $model->cacheQuery($load, 'other', force: true);
            // 不能只保留外层的集合。
            self::assertSame('miss', $model->cacheQuery(static fn () => 'miss', 'other'));
            $config->set('model_cache.callback_query.model_types', ['extra' => ProbeEntity::class]);
            $model->clearQueryCache($load, 'other');
            $hot = $model->cacheQuery($load, 'other');
            $row = $hot->first();
            self::assertInstanceOf(ProbeEntity::class, $row);
            self::assertNotSame($other, $row);
            // 不使用缓存中的字符串构造模型。
            self::assertSame(7, $row->getKey());
            $config->set('model_cache.callback_query.model_types', []);
            try {
                $model->cacheQuery($load, 'other', tags: ['blocked']);
                self::fail('Revoked type was restored.');
            } catch (QueryCacheSerializationException) {
                // 不可恢复的条目不得补登记。
                self::assertFalse($model->forgetQueryCache('other', ['blocked']));
            }
        });
    }

    /**
     * 将集合与 ORM 查询共同占用的字节设为请求上限，检查补标签和清理。
     * @return void
     * @throws Throwable 查询或请求协调失败
     * @prompt 补登记超限时不能改动旧载荷、原期限或账本，释放后可重试。
     */
    public function testCallbackCollectionBudget(): void
    {
        $model = $this->callbackModel();
        // 使用 ORM 真实条目与闭包集合的实际编码尺寸。
        $config = ApplicationContext::getContainer()->get(ConfigInterface::class);
        self::assertInstanceOf(Config::class, $config);
        $config->set('model_cache.query.enabled', true);
        $state = RequestScope::run(static function () use ($config, $model) {
            $query = $model->newQuery();
            self::assertInstanceOf(\Hyperf\ModelCache\Query\QueryCacheBuilder::class, $query);
            // ORM 先占用部分请求空间。
            $query->withCache()->get();
            $load = static fn () => new Collection(['a' => (object) ['id' => 1]]);
            $model->cacheQuery($load, 'items');
            // 精确读取两个协议的联合计费。
            $state = RequestScope::current()->queries();
            $bytes = new ReflectionProperty($state, 'bytes');
            // 先验证条目存在，防止把一直绕过误判为容量拒绝。
            $entries = (new ReflectionProperty($state, 'entries'))->getValue($state);
            self::assertCount(2, $entries);
            $entry = array_values($entries)[1];
            self::assertIsString($entry->snapshot);
            // 闭包没有 ORM 别名，只收取字节串和两份空关联列表。
            self::assertSame(strlen($entry->snapshot) + strlen(serialize([[], []])), $entry->bytes);
            $expires = $entry->expires;
            $limit = $bytes->getValue($state);
            $config->set('model_cache.query.max_context_bytes', $limit);
            try {
                $model->cacheQuery($load, 'items', tags: ['group']);
                self::fail('Exceeded context budget.');
            } catch (QueryCacheStorageException $error) {
                // 精确达到上限，增加一个关联便应失败。
                self::assertSame('metadata_capacity', $error->stage);
            }
            self::assertSame([], $entry->tags);
            self::assertSame($expires, $entry->expires);
            // 失败的登记不能留下费用。
            self::assertSame($limit, $bytes->getValue($state));
            $query->forgetCache('get');
            $model->cacheQuery($load, 'items', tags: ['group']);
            self::assertCount(1, $entry->tags);
            // 成功补登记不能续期。
            self::assertSame($expires, $entry->expires);
            // ORM 删除后只剩当前集合的费用。
            self::assertSame($entry->bytes, $bytes->getValue($state));
            return $state;
        });
        // 关闭后不保留模型、条目或字节费用。
        self::assertSame([], (new ReflectionProperty($state, 'entries'))->getValue($state));
        // 防止重复扣还产生负数。
        self::assertSame(0, (new ReflectionProperty($state, 'bytes'))->getValue($state));
    }

    /**
     * 逐项跨过原始输入预算及去重后的关联上限。
     * @return void
     * @throws Throwable 共享适配器初始化或缓存操作失败
     * @prompt 非法刷新不能接管旧值，原始输入量必须先于去重检查。
     */
    public function testCallbackInputBoundaries(): void
    {
        $store = new /**
         * 用可控时钟和调用记录观察维护操作。
         * @prompt 区分入口拒绝与已经访问后端的失败。
         */ class extends MemoryQueryStore implements CallbackQueryStore {};
        $model = $this->sharedModel($store);
        $key = str_repeat('k', 1024);
        $tag = str_repeat('t', 256);
        // 重复标签用于独立构造 8191、8192、8193 字节，不触及去重后上限。
        $full = array_fill(0, 32, $tag);
        $less = $full;
        $less[0] = substr($tag, 1);
        // 独立控制去重后的标签数，避免触及输入字节预算。
        $unique = array_map('strval', range(1, 32));
        // 键长上限前一字节不能和边界键冲突。
        self::assertSame(0, $model->cacheQuery(static fn () => 0, substr($key, 1)));
        foreach ([[$less, $full], [array_fill(0, 255, 'a'), array_fill(0, 256, 'a')], [array_slice($unique, 1), $unique]] as [$below, $at]) {
            foreach ([$below, $at] as $tags) {
                // 每次刷新替换旧标签，避免上轮关联数量干扰边界。
                self::assertSame(1, $model->clearQueryCache(static fn () => 1, $key, 1, tags: $tags));
                // 合法输入不能只绕过而不发布。
                self::assertSame(1, $model->cacheQuery(static fn () => 0, $key, tags: $tags));
            }
        }
        $store->now = 999;
        $calls = $store->calls;
        $invoked = false;
        foreach ([[$key . 'x', []], [$key, [$tag . 'x']], [$key, [...$full, 'x']], [$key, array_fill(0, 257, 'a')], [$key, [...$unique, 'x']]] as [$input, $tags]) {
            try {
                // 非法输入必须先于适配器及业务回调拒绝。
                $model->clearQueryCache(static function () use (&$invoked): int {
                    $invoked = true;
                    return 3;
                }, $input, tags: $tags);
                self::fail('Invalid refresh accepted.');
            } catch (QueryCacheInvalidArgumentException) {
                // 不应发出接管、读取或释放操作。
                self::assertSame($calls, $store->calls);
                self::assertFalse($invoked);
            }
        }
        // 原期限最后一毫秒仍有旧值和完整关联。
        self::assertSame(1, $model->cacheQuery(static fn () => 0, $key, tags: $unique));
        $store->now = 1000;
        // 失败刷新和最后一次读取都不能为旧值续期。
        self::assertSame(2, $model->cacheQuery(static fn () => 2, $key));
    }

    /**
     * 在共享命中、补标签及请求提升后直接拦截回源工厂。
     * @return void
     * @throws Throwable 共享读取或请求协调失败
     * @prompt 仅核对 SQL 和用户闭包次数无法发现提前创建 Builder 的回归。
     */
    public function testCallbackHitSkipsFactory(): void
    {
        $store = new /**
         * 让独立请求读取已发布值。
         * @prompt 验证两层命中共用同一条延迟工厂路径。
         */ class extends MemoryQueryStore implements CallbackQueryStore {};
        $model = $this->sharedModel($store);
        $model->cacheQuery(static fn () => 7, 'factory');
        RequestScope::run(static function () use ($model, $store): void {
            $fail = static fn () => self::fail('Unexpected origin call.');
            // 先共享命中，再补标签，最后在本地复用已登记的标签。
            $read = static fn (array $tags) => CallbackQuery::execute($model, $fail, 'factory', null, false, $tags, false, $fail);
            $shared = $read([]);
            $registered = $read(['new']);
            $calls = $store->calls;
            $local = $read(['new']);
            self::assertSame([7, 7, 7], [$shared, $registered, $local]);
            self::assertSame($calls, $store->calls);
        });
    }

    /**
     * 对照编码长度检查请求层字节、空值策略和引用拒绝。
     * @return void
     * @throws Throwable 预算核对或请求执行失败
     * @prompt 只有空数组和 null 依赖 force，已缓存的 null 后续仍可直接复用。
     */
    public function testCallbackValuesAndLimits(): void
    {
        $model = $this->callbackModel();
        RequestScope::run(static function () use ($model): void {
            // 使用固定长度身份，对照完整 v1 外壳计费。
            $probe = new CallbackCodec([], hash('sha256', 'cost'), '/');
            foreach ([null, [], false, true, 0, 0.0, '', '0', [7 => ["\xff", null], 'items' => []]] as $value) {
                $payload = $probe->encode($value);
                self::assertNotNull($payload);
                $bytes = strlen($payload);
                // 逻辑计费必须精确等于实际编码。
                self::assertSame($payload, $probe->encode($value, $bytes));
                // 差一字节即不可发布。
                self::assertNull($probe->encode($value, $bytes - 1));
                $model->clearQueryCache(static fn () => $value, 'value');
                $hit = $model->cacheQuery(static fn () => 'miss', 'value');
                // 顶层空值才应触发默认跳过。
                self::assertSame(in_array($value, [null, []], true) ? 'miss' : $value, $hit);
                $model->clearQueryCache(static fn () => $value, 'value', force: true);
                // 命中时无需再次提供 force。
                self::assertSame($value, $model->cacheQuery(static fn () => 'miss', 'value'));
            }
            $external = 1;
            $model->clearQueryCache(static function () use (&$external): array {
                return [&$external];
            }, 'value', force: true);
            $external = 2;
            // 引用即使强制也不可进入请求索引。
            self::assertSame('miss', $model->cacheQuery(static fn () => 'miss', 'value'));
            // 未登记的对象结果应整体跳过。
            $model->clearQueryCache(static fn () => new \ArrayObject(), 'value', force: true);
            // 未支持的对象不会恢复旧值。
            self::assertSame('fresh', $model->cacheQuery(static fn () => 'fresh', 'value'));
        });
    }

    /**
     * 校验关闭路径、参数、事务、递归和被用户捕获的写入尝试。
     * @return void
     * @throws Throwable 请求、模型工厂或查询失败
     * @prompt 参数失败不能进入业务闭包，异常清理必须允许后续同键重新回源。
     */
    public function testCallbackGuards(): void
    {
        $disabled = new TestEntity();
        // 关闭时保留原生构造器。
        self::assertFalse($disabled->cacheQuery(static fn ($q) => $q instanceof CallbackBuilder, 'x'));
        // 关闭时没有可撤销条目。
        self::assertFalse($disabled->forgetQueryCache('x'));
        // 原始标签限制包括去重前的元素数与累计长度。
        foreach ([[' ', null, []], [str_repeat('k', 1025), null, []], ['x', 0, []], ['x', PHP_INT_MAX, []],
            ['x', null, [str_repeat('x', 257)]], ['x', null, array_fill(0, 257, 'x')], ['x', null, array_fill(0, 33, str_repeat('x', 256))]] as [$key, $ttl, $tags]) {
            try {
                // 闭包一旦执行即失败。
                $disabled->cacheQuery(static fn () => self::fail('Invalid input invoked callback.'), $key, $ttl, tags: $tags);
            } catch (QueryCacheInvalidArgumentException $error) {
                // 即使关闭也要先拒绝错误参数。
                self::assertNotSame('', $error->getMessage());
            }
        }
        $model = $this->callbackModel();
        RequestScope::run(function () use ($model): void {
            foreach ([
                static fn () => $model->cacheQuery(static fn () => 1, 'a'),
                static fn () => $model->clearQueryCache(static fn () => 1, 'a'),
                static fn () => $model->forgetQueryCache(tags: ['g']),
            ] as $nested) {
                try {
                    // 经过另一键进入原目标，必须在等待或删除之前拒绝。
                    $model->cacheQuery(static fn () => $model->cacheQuery($nested, 'b'), 'a', tags: ['g']);
                    self::fail('Recursive call accepted.');
                } catch (LogicException $error) {
                    // 错误不能来自 SQL 或等待超时。
                    self::assertSame('Recursive callback query.', $error->getMessage());
                }
            }
            $model->cacheQuery(static function (ModelBuilder $query): int {
                try {
                    // 写入尝试发生在克隆对象上。
                    (clone $query)->delete();
                } catch (LogicException $error) {
                    // 模拟用户吞掉异常并返回正常结果。
                    self::assertSame('Query cache callbacks are read-only.', $error->getMessage());
                }
                return 1;
            }, 'a');
            // 捕获异常不能恢复发布资格。
            self::assertSame(2, $model->cacheQuery(static fn () => 2, 'a'));
            // 写入未到达连接。
            self::assertSame([], $this->db->getQueryLog());
            $this->db->beginTransaction();
            try {
                // 事务内不能读取或覆盖已有结果。
                self::assertSame(3, $model->cacheQuery(static fn () => 3, 'a'));
            } finally {
                $this->db->rollBack();
            }
            // 事务结束后原条目仍然有效。
            self::assertSame(2, $model->cacheQuery(static fn () => 4, 'a'));
        });
    }

    /**
     * 精确控制并发加载与刷新顺序，核对旧加载没有后继发布权。
     * @return void
     * @throws Throwable 子任务或请求协调失败
     * @prompt 旧加载阻塞在用户闭包内，待刷新已发布再放行，旧结果只能返回给原调用者。
     */
    public function testCallbackTakeover(): void
    {
        $model = $this->callbackModel();
        RequestScope::run(static function () use ($model): void {
            $ready = new Channel(1);
            $resume = new Channel(1);
            $slow = static function () use ($ready, $resume): int {
                $ready->push(true);
                // 超时须明确失败，不能误当刷新已完成。
                self::assertTrue($resume->pop(2));
                return 1;
            };
            // 旧加载先占用唯一请求槽位。
            $task = RequestScope::spawn(static fn () => $model->cacheQuery($slow, 'one'));
            // 看见闭包开始才发起刷新。
            self::assertTrue($ready->pop(2));
            try {
                // 同键刷新无需新槽位。
                self::assertSame(2, $model->clearQueryCache(static fn () => 2, 'one'));
            } finally {
                $resume->push(true);
            }
            // 原调用者仍拿到自己的值。
            self::assertSame(1, $task->await());
            // 迟到结果不允许覆盖刷新。
            self::assertSame(2, $model->cacheQuery(static fn () => 3, 'one'));
        }, 1);
    }

    /**
     * 两个协程各持一个键，强制形成相反的等待顺序。
     * @return void
     * @throws Throwable 请求任务或等待协调失败
     * @prompt 第二条等待边会形成环，必须立即退出并允许第一条边上的读者重新加载。
     */
    public function testCallbackCircularWait(): void
    {
        $model = $this->callbackModel();
        RequestScope::run(static function () use ($model): void {
            $gate = new Channel(1);
            // 第一条链占有 a，直到 b 已经在等待 a。
            $first = RequestScope::spawn(static function () use ($gate, $model) {
                return $model->cacheQuery(static function () use ($gate, $model) {
                    // 超时不能作为正常放行。
                    self::assertTrue($gate->pop(2));
                    return $model->cacheQuery(static fn () => 1, 'b');
                }, 'a');
            });
            // 子任务同步运行到第一次等待，此时 b 已占位。
            $second = RequestScope::spawn(static function () use ($model) {
                return $model->cacheQuery(static function () use ($model) {
                    return $model->cacheQuery(static fn () => 2, 'a');
                }, 'b');
            });
            $gate->push(true);
            try {
                $first->await();
                self::fail('Circular wait accepted.');
            } catch (LogicException $error) {
                // 不允许等到请求超时才解除环路。
                self::assertSame('Circular callback query wait.', $error->getMessage());
            }
            // a 的原持有者释放后，第二个调用应能重新加载。
            self::assertSame(2, $second->await());
            // 原持有者的失败不应阻止后续命中。
            self::assertSame(2, $model->cacheQuery(static fn () => 3, 'a'));
        });
    }

    /**
     * 两种公开接口在同一请求中交替占满槽位，并按相同文本键精确清理。
     * @return void
     * @throws Throwable SQL、ORM 或请求协调失败
     * @prompt 用真实的闭包条目替代容量原型中的单列包装，验证过滤和计费边界。
     */
    public function testCallbackSharesOrmCapacity(): void
    {
        $model = $this->callbackModel();
        // 双开并使用相同模型、名称及标签，唯一差异是协议。
        $config = ApplicationContext::getContainer()->get(ConfigInterface::class);
        self::assertInstanceOf(Config::class, $config);
        $config->set('model_cache.query.enabled', true);
        RequestScope::run(function () use ($model): void {
            $orm = static function () use ($model) {
                $query = $model->newQuery();
                self::assertInstanceOf(\Hyperf\ModelCache\Query\QueryCacheBuilder::class, $query);
                // 使用同名别名检查两类缓存独立失效。
                $rows = $query->withCache('same', tags: ['g'])->get();
                return $rows->count();
            };
            // ORM 先占住唯一槽位。
            self::assertSame(2, $orm());
            // 无槽位时闭包每次都执行，ORM 仍可命中。
            self::assertSame(1, $model->cacheQuery(static fn () => 1, 'same', tags: ['g']));
            // 第二次应看到新回源值。
            self::assertSame(2, $model->cacheQuery(static fn () => 2, 'same'));
            // 没有闭包条目时不能按组删掉 ORM 别名。
            self::assertTrue($model->forgetQueryCache(tags: ['g']));
            // 同名 ORM 仍能命中。
            self::assertSame(2, $orm());
            // 只有第一次 ORM 读取真正执行 SQL。
            self::assertCount(1, $this->db->getQueryLog());
            $query = $model->newQuery();
            self::assertInstanceOf(\Hyperf\ModelCache\Query\QueryCacheBuilder::class, $query);
            // 精确删除 ORM 查询后释放唯一槽位。
            self::assertTrue($query->forgetCache('get'));
            $model->cacheQuery(static fn () => 3, 'same');
            // 闭包占位后 ORM 只能回源。
            self::assertSame(2, $orm());
            // 删除后原 ORM 结果不可再用。
            self::assertCount(2, $this->db->getQueryLog());
            // ORM 无槽位回源不能覆盖闭包结果。
            self::assertSame(3, $model->cacheQuery(static fn () => 4, 'same'));
        }, 1);
    }

    /**
     * 等待超时仅清理等待边，取消加载者才释放其槽位和预付标签。
     * @return void
     * @throws Throwable 任务取消或请求协调失败
     * @prompt 避免用等待超时作为回源许可，确保取消后同键可以重新加载。
     */
    public function testCallbackWaitAndCancel(): void
    {
        $model = $this->callbackModel();
        RequestScope::run(static function () use ($model): void {
            $gate = new Channel(1);
            // 持有唯一槽位，直到请求主动取消。
            $owner = RequestScope::spawn(static fn () => $model->cacheQuery(static fn () => $gate->pop(2), 'held', tags: ['g']));
            // 直接核对共享账本，避免仅凭下一次回源判断占位已释放。
            $state = RequestScope::current()->queries();
            $bytes = new ReflectionProperty($state, 'bytes');
            $entries = new ReflectionProperty($state, 'entries');
            // 取消持有者之前只应出现一次请求等待超时。
            $timeouts = QueryCacheManager::counters()['callback_wait_timeout'] ?? 0;
            $start = hrtime(true);
            try {
                // 等待方不可自行重跑业务。
                $model->cacheQuery(static fn () => self::fail('Waiter executed.'), 'held');
            } catch (QueryCacheStorageException $error) {
                // 本地等待不能误报为共享层竞争。
                self::assertSame('request_wait', $error->stage);
                // 等待中的重试不能重复记为超时。
                self::assertSame($timeouts + 1, QueryCacheManager::counters()['callback_wait_timeout']);
                // 不能直接失败或等到持有者自行退出。
                self::assertGreaterThan(5000000, hrtime(true) - $start);
                // 超时后加载者仍持有标签费用。
                self::assertGreaterThan(0, $bytes->getValue($state));
            } finally {
                $owner->cancel();
            }
            try {
                $owner->await();
                self::fail('Cancelled owner returned.');
            } catch (\RuntimeException $error) {
                // 已取消的协程不可发布。
                self::assertSame('Request cache task was cancelled.', $error->getMessage());
            }
            // 取消回收占位与完整费用。
            self::assertSame([], $entries->getValue($state));
            // finally 不得重复扣还。
            self::assertSame(0, $bytes->getValue($state));
            // 同键重新加载并发布。
            self::assertSame(5, $model->cacheQuery(static fn () => 5, 'held'));
            // 确认槽位已恢复。
            self::assertSame(5, $model->cacheQuery(static fn () => 6, 'held'));
        }, 1, 0.02);
    }

    /**
     * 用请求条目的截止时间模拟内层先到期，检查同名分组的模型隔离。
     * @return void
     * @throws Throwable 请求协调或作用域解析失败
     * @prompt 只移动内层期限，不等待真实的六十秒，也不改变外层快照。
     */
    public function testIndependentCallbackLifetime(): void
    {
        $model = $this->callbackModel();
        $other = new /**
         * 与调用模型采用相同工厂的另一个模型类。
         * @prompt 只改变类身份，排除工厂差异导致的绕过。
         */ class extends TestEntity {};
        // 固定表名以排除默认推导差异。
        $other->setTable($model->getTable());
        RequestScope::run(static function () use ($model, $other): void {
            // 同表、同键、同标签，只有模型类和寿命不同。
            $load = static fn () => $other->cacheQuery(static fn () => 1, 'same', 60, tags: ['g']);
            $model->cacheQuery($load, 'same', 3600, tags: ['g']);
            // 独立检查两个请求条目的截止时间。
            $state = RequestScope::current()->queries();
            // 外层先占位，内层随后独立发布。
            $entries = (new ReflectionProperty($state, 'entries'))->getValue($state);
            self::assertCount(2, $entries);
            [$outer, $inner] = array_values($entries);
            self::assertGreaterThan($inner->expires, $outer->expires);
            $expires = $outer->expires;
            $inner->expires = hrtime(true) - 1;
            // 内层已到期，外层仍然复用旧值并补标签。
            self::assertSame(1, $model->cacheQuery(static fn () => 9, 'same', 1, tags: ['h']));
            self::assertSame($expires, $outer->expires);
            // 内层可独立加载新值。
            self::assertSame(2, $other->cacheQuery(static fn () => 2, 'same', tags: ['g']));
            $other->forgetQueryCache(tags: ['g']);
            // 按内层模型删除不能触及外层结果。
            self::assertSame(1, $model->cacheQuery(static fn () => 3, 'same'));
        });
    }

    /**
     * 对同一显式身份执行一次冷读和两次原始属性复放。
     * @return void
     * @throws Throwable 模型工厂、查询或事件分派失败
     * @prompt 动态表名和连接在构造查询前可用；复放不能调用 newFromBuilder。
     */
    public function testLazyFactoryAndEventFreeReplay(): void
    {
        // 默认表不存在，任何误用默认模型的 SQL 都会失败。
        $model = (new TestEntity())->setTable('dynamic_entities');
        $model->id = 999;
        $entries = [];
        $factories = $callbacks = 0;
        $read = function () use ($model, &$entries, &$factories, &$callbacks): TestEntity {
            // 固定测试连接、作用域和 Key，仅观察动态表对命中的影响。
            $connection = $model->getConnection();
            self::assertSame($this->db, $connection);
            // 在查询工厂运行前即可观察事务层级。
            self::assertSame(0, $connection->transactionLevel());
            $table = $model->getTable();
            // 热读以独立新实例同步原值，避免复用被调用者修改过的对象。
            if (isset($entries[$table])) {
                // 同步原始属性，不触发 retrieved。
                return $model->newInstance([], true)->setRawAttributes($entries[$table], true);
            }
            ++$factories;
            $builder = $model->newQuery();
            // 对比预检与实际执行连接，捕获工厂改道。
            self::assertSame($connection, $builder->getQuery()->getConnection());
            $result = self::invoke($builder, function (ModelBuilder $query) use (&$callbacks) {
                ++$callbacks;
                // 实例主键不得隐式过滤查询。
                $query->where('id', 1);
                return $query->firstOrFail();
            });
            $entries[$table] = $result->getAttributes();
            return $result;
        };
        $cold = $read();
        $cold->name = 'changed';
        $hot = $read();
        self::assertSame('a', $hot->name);
        // 原型恢复的模型仍应指向调用时的表。
        self::assertSame('dynamic_entities', $hot->getTable());
        self::assertTrue($hot->exists);
        // 原始列不能经过访问器或丢失类型。
        self::assertSame($hot->getAttributes(), $hot->getRawOriginal());
        // 不得让热读实例产生虚假的待写变更。
        self::assertFalse($hot->isDirty());
        $hot->name = 'again';
        // 第二次热读也必须与用户修改隔离。
        self::assertSame('a', $read()->name);
        // 回源四个阶段分别计数，防止 SQL 被缓存后仍重复调用工厂。
        self::assertSame([1, 1, 1, 1], [$factories, $callbacks, $this->events, count($this->db->getQueryLog())]);
        // 同样的属性无法表达运行时可见性，必须在发布前拒绝。
        $hot->makeHidden(['secret']);
        // 对外表示已隐藏该列。
        self::assertArrayNotHasKey('secret', $hot->toArray());
        // 与可信默认实例比较可检测这次可见性变更。
        self::assertNotSame($model->getHidden(), $hot->getHidden());
        // 原始列仍存在，直接恢复会泄露字段。
        self::assertArrayHasKey('secret', $hot->getAttributes());
    }

    /**
     * 以目标方法的泛型约束调用测试闭包，交由分析器推断返回值。
     * @template TResult
     * @param ModelBuilder<TestEntity> $builder 已预检的查询
     * @param Closure(ModelBuilder<TestEntity>): TResult $callback 只读回源逻辑
     * @return TResult 闭包原始结果
     * @throws Throwable 业务回源失败时保留原异常
     * @prompt 不在闭包上预填返回类型，确保外层能推断具体实体类型。
     */
    private static function invoke(ModelBuilder $builder, Closure $callback): mixed
    {
        return $callback($builder);
    }

    /**
     * 识别分别重写底层查询和模型工厂的反例。
     * @return void
     * @throws Throwable 模型连接或事务启动失败
     * @prompt 继承 Trait 入口不保证下游工厂仍为原厂实现，必须检查整条链。
     */
    public function testPreflightCounterexamples(): void
    {
        // Trait 只提供两个入口，中间步骤和全局作用域应沿用原厂实现。
        foreach (['newQueryWithoutScopes', 'newModelQuery', 'newBaseQueryBuilder', 'registerGlobalScopes', 'getGlobalScopes', 'getTable', 'getConnectionName'] as $method) {
            $factory = new ReflectionMethod(TestEntity::class, $method);
            // 夹具若改变了分派来源，必须重新审查预检名单。
            self::assertSame(Model::class, $factory->getDeclaringClass()->getName());
        }
        foreach (['newBaseQueryBuilder' => ProbeEntity::class, 'newModelBuilder' => ChainEntity::class] as $method => $custom) {
            // 仅比较入口会把这两个自定义工厂误判为标准工厂。
            $entry = new ReflectionMethod($custom, 'newQuery');
            // 两个反例共享相同 Trait 入口。
            self::assertSame(TestEntity::class, $entry->getDeclaringClass()->getName());
            // 下游方法在自定义类中有明确重写，可在读取缓存前识别。
            $factory = new ReflectionMethod($custom, $method);
            // 即使返回类型兼容也不能复用标准路由假设。
            self::assertSame($custom, $factory->getDeclaringClass()->getName());
        }
        $this->db->beginTransaction();
        try {
            // 无需创建 Builder 就能看见调用连接已进入事务。
            $connection = (new TestEntity())->getConnection();
            // 此时应绕过缓存，不能把事务读取发布给其他请求。
            self::assertSame(1, $connection->transactionLevel());
        } finally {
            $this->db->rollBack();
        }
        // 在预检与工厂调用之间替换同名连接，名称和表均无法识别此次漂移。
        $resolver = ApplicationContext::getContainer()->get(ConnectionResolverInterface::class);
        self::assertInstanceOf(ConnectionResolver::class, $resolver);
        $model = new TestEntity();
        $before = $model->getConnection();
        self::assertSame($this->db, $before);
        // 使用不同的物理数据库，确保误执行不会污染原夹具。
        $replacement = new MySqlConnection(new PDO('sqlite::memory:'), 'prototype', '', ['driver' => 'mysql']);
        $resolver->addConnection('default', $replacement);
        try {
            // 取实际底层连接，不能仅比较配置中的库名。
            $actual = $model->newQuery()->getQuery()->getConnection();
            self::assertNotSame($before, $actual);
            self::assertSame($replacement, $actual);
            // 在闭包前发现连接漂移应能保持原库零查询。
            self::assertSame([], $this->db->getQueryLog());
        } finally {
            $resolver->addConnection('default', $before);
        }
    }

    /**
     * 对紧凑位置数组验证节点计数和原始结构预算能在 JSON 展开前生效。
     * @return void
     * @throws JsonException 规范样本无法编码
     * @throws QueryCacheSerializationException 边界内样本被拒绝
     * @prompt 仅统计带标记节点会漏掉无标记的宽数组，必须另限结构标点。
     */
    public function testWideTreePreflight(): void
    {
        // 紧凑协议中的字符串只用受限字母表，节点以左方括号和双引号起始。
        $prefix = '["callback-query",1,"' . str_repeat('a', 64) . '",["a",[';
        $pairs = [];
        for ($i = 0; $i < 32768; ++$i) {
            // 使用互异的规范整数键，排除重复键对拒绝原因的干扰。
            $pairs[] = json_encode([['i', (string) $i], ['n']], JSON_THROW_ON_ERROR);
        }
        $wide = $prefix . implode(',', $pairs) . ']]]';
        // 单条字节限制无法挡住已超过节点预算的合法载荷。
        self::assertLessThan(1048576, strlen($wide));
        // 扣除外壳，键和值均计一节点，另加根数组。
        self::assertSame(65537, substr_count($wide, '["') - 1);
        array_pop($pairs);
        $valid = $prefix . implode(',', $pairs) . ']]]';
        // 少一个键值对即可落入节点预算。
        self::assertSame(65535, substr_count($valid, '["') - 1);
        $malformed = $prefix . str_repeat('0,', 400000) . '0]]]';
        // 大量裸数字不会被带标记节点计数覆盖，结构上限必须独立生效。
        self::assertSame(1, substr_count($malformed, '["') - 1);
        // 最多六个逗号的分页节点还含两个必需子节点；此样本超过保守上界。
        self::assertGreaterThan(6 * 65536 + 3, substr_count($malformed, ','));
        $verification = str_repeat('a', 64);
        CallbackShape::check($valid, $verification, 65536);
        foreach ([$wide, $malformed] as $payload) {
            try {
                CallbackShape::check($payload, $verification, 65536);
                self::fail('Wide payload passed preflight.');
            } catch (QueryCacheSerializationException $error) {
                // 合法超宽树被节点限制拒绝，裸值数组被结构检查拒绝。
                self::assertContains($error->getMessage(), ['Callback node limit.', 'Invalid callback shape.']);
            }
        }
    }

    /**
     * 覆盖规范节点、预算边界以及每个字节位置的截断。
     * @return void
     * @throws JsonException 固定样本无法编码
     * @throws QueryCacheSerializationException 合法结构被误拒绝
     * @prompt 截断不得抛出越界异常，错误绝不能夹带业务字符串。
     */
    public function testSnapshotShapeLimits(): void
    {
        $verification = hash('sha256', 'shape');
        // ORM 集合嵌入简单分页，覆盖多层包装以及 Base64 中的斜杠。
        $model = ['m', 'self', $verification, ['a', [[['s', 'aWQ='], ['i', '1']]]]];
        $items = ['c', 'orm', ['a', [[['i', '0'], $model]]]];
        $page = ['p', 'simple', 1, 2, ['s', '/w=='], false, $items];
        $encode = static fn (array $node): string => json_encode(['callback-query', 1, $verification, $node], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $valid = $encode($page);
        $bytes = strlen($valid);
        // 九个节点，最深路径为分页、集合、数组、模型、属性数组及属性值。
        CallbackShape::check($valid, $verification, 9, 6, $bytes);
        $page[1] = 'length';
        $page[5] = 2;
        // 两种分页形状、对象、浮点、布尔和空数组均应能完整消费。
        CallbackShape::check($encode($page), $verification);
        // 浮点节点的内容留给语义校验，只要求文本形式合法。
        CallbackShape::check($encode(['o', [[['s', 'eA=='], ['f', 'AAAAAAAAAAA=']]]]), $verification);
        // 独立布尔值不能受分页字段逻辑影响。
        CallbackShape::check($encode(['b', true]), $verification);
        // 根空数组不消耗子节点预算。
        CallbackShape::check($encode(['a', []]), $verification, 1, 1);
        $cases = [
            [$valid, 8, 6, $bytes], [$valid, 9, 5, $bytes], [$valid, 9, 6, $bytes - 1],
            [$valid . '0', 9, 6, $bytes + 1], [$encode(['unknown']), 9, 6, $bytes],
            [$encode(['b', 1]), 9, 6, $bytes], [$encode(['n', 0]), 9, 6, $bytes],
            [$encode(['a', [0]]), 9, 6, $bytes], [$encode(['s', "\n"]), 9, 6, $bytes],
        ];
        for ($i = 0; $i < $bytes; ++$i) {
            // 在每个可能的截断点只保留前缀，覆盖游标刚好到末尾的情况。
            $cases[] = [substr($valid, 0, $i), 9, 6, $bytes];
        }
        foreach ($cases as [$payload, $nodes, $depth, $limit]) {
            try {
                CallbackShape::check($payload, $verification, $nodes, $depth, $limit);
                self::fail('Invalid payload passed preflight.');
            } catch (QueryCacheSerializationException $error) {
                // 所有损坏位置均应以受控异常报告，禁止泄露摘要。
                self::assertStringNotContainsString($verification, $error->getMessage());
            }
        }
    }

    /**
     * 验证直接方法和转发方法在克隆后都能阻止执行。
     * @return void
     * @throws Throwable 非预期框架异常或查询失败
     * @prompt 同时暴露底层对象的逃逸反例，禁止把拒绝表当作数据库权限。
     */
    public function testCloneAndForwardingBoundaries(): void
    {
        // 即使拦截失败也只可能命中内存表。
        $model = (new TestEntity())->setTable('dynamic_entities');
        $expected = 0;
        // 复用标准工厂的底层查询，单独替换被测分派入口。
        $builder = new CallbackBuilder($model->newQuery()->getQuery(), $model);
        // 注册真实软删除宏，保证恢复类方法在宏回调执行前就被拒绝。
        (new SoftDeletingScope())->extend($builder);
        // 宏内部回到同一 Builder 时仍必须命中直接方法的拦截。
        $builder->macro('writeViaMacro', fn (ModelBuilder $query) => $query->delete());
        $builder->macro('readViaMacro', function (ModelBuilder $query): ModelBuilder {
            // 常规只读宏应继续追加筛选条件。
            return $query->where('id', 1);
        });
        // 只编译条件，不执行数据库读取。
        $read = (clone $builder)->__call('readViaMacro', []);
        // 检查绑定，避免把吞掉整个宏误判为成功。
        self::assertSame([1], $read->getQuery()->getBindings());
        // 只读宏不能影响调用者的发布资格。
        self::assertSame(0, $builder->rejections());
        // 将新工厂生成的查询作为替换反例，不能只拒绝切换到其他连接。
        $replacement = $model->newQuery()->getQuery();
        foreach ([
            'update' => [['name' => 'x']], 'delete' => [], 'insert' => [['id' => 3]],
            'increment' => ['id'], 'firstOrCreate' => [['id' => 1]], 'lockForUpdate' => [],
            'sharedLock' => [], 'lock' => [], 'useWritePdo' => [], 'USEWRITEPDO' => [],
            'create' => [], 'forceCreate' => [[]], 'createOrFirst' => [], 'updateOrCreate' => [[]],
            'incrementOrCreate' => [[]], 'decrement' => ['id'], 'forceDelete' => [], 'touch' => [],
            'incrementEach' => [['id' => 1]], 'decrementEach' => [['id' => 1]],
            'insertGetId' => [[]], 'insertUsing' => [['id'], 'select 3'], 'insertOrIgnore' => [[]],
            'insertOrIgnoreUsing' => [['id'], 'select 3'], 'updateOrInsert' => [['id' => 1]],
            'truncate' => [], 'upsert' => [[['id' => 1]], ['id']],
            'restore' => [], 'restoreOrCreate' => [], 'createOrRestore' => [], 'writeViaMacro' => [],
            '__call' => ['update', [['name' => 'changed']]],
            'setQuery' => [$replacement],
        ] as $method => $args) {
            foreach ([$builder, clone $builder] as $candidate) {
                try {
                    // 动态宏无静态声明，直接走其真实分派入口。
                    if (in_array($method, ['restore', 'restoreOrCreate', 'createOrRestore', 'writeViaMacro'], true)) {
                        $candidate->__call($method, $args);
                    } else {
                        // 其余方法保留 PHP 原生分派，覆盖显式和转发调用。
                        $candidate->{$method}(...$args);
                    }
                    self::fail($method);
                } catch (LogicException $error) {
                    // 用户捕获拒绝异常后，外部仍能观察到本次调用不可发布。
                    self::assertSame('Query cache callbacks are read-only.', $error->getMessage());
                    // 每次分派须让原始对象恰好多记录一次拒绝，不能依赖前一次状态。
                    self::assertSame(++$expected, $builder->rejections());
                }
            }
        }
        // applyScopes 使用克隆执行全局作用域，不能丢失拒绝状态。
        $scoped = clone $builder;
        $scoped->withGlobalScope('attempt-write', static function (ModelBuilder $query): void {
            // 模拟全局作用域在真正发出查询之前尝试切换写连接。
            $query->useWritePdo();
        });
        try {
            $scoped->applyScopes();
            self::fail('Scope changed the read route.');
        } catch (LogicException $error) {
            // 作用域的拒绝必须传播到原始查询，且没有执行 SQL。
            self::assertSame('Query cache callbacks are read-only.', $error->getMessage());
            // 已终止的作用域仍会撤销原始查询的发布资格。
            self::assertSame($expected + 1, $builder->rejections());
        }
        // 只改变克隆的底层标志，绝不执行锁定查询。
        $escaped = (clone $builder)->toBase();
        $escaped->lockForUpdate();
        self::assertTrue($escaped->useWritePdo);
        // 验证克隆的路由修改不会回传到原始查询。
        self::assertFalse($builder->getQuery()->useWritePdo);
        // 直接取得底层查询同样可以改变路由；只在克隆上演示，不运行 SQL。
        $raw = (clone $builder)->getQuery();
        $raw->useWritePdo();
        self::assertTrue($raw->useWritePdo);
        // 连 firstOrCreate 的存在性探测也不能发生。
        self::assertSame([], $this->db->getQueryLog());
    }

    /**
     * 用同一满页验证简单分页标志与总数分页的恢复差异。
     * @return void
     * @throws Throwable 分页器或模型初始化失败
     * @prompt 路径取自新请求，额外一行已经裁掉，不能用条数推断下一页。
     */
    public function testPageMetadata(): void
    {
        // 选用 ORM 集合，检测分页器是否将其退化成基础集合。
        $rows = new ModelCollection([new TestEntity()]);
        $options = ['path' => '/second', 'pageName' => 'p'];
        foreach ([true, false] as $more) {
            // 同一条记录可以出现在末页或非末页。
            $page = (new Paginator($rows, 1, 2, $options))->hasMorePagesWhen($more);
            // 满页时只能依赖显式的下一页标志。
            self::assertSame($more, $page->hasMorePages());
            // 简单分页内部切片必须保留集合种类。
            self::assertInstanceOf(ModelCollection::class, $page->getCollection());
            // 页名与新路径共同决定链接。
            self::assertSame('/second?p=1', $page->previousPageUrl());
        }
        $full = new LengthAwarePaginator($rows, 3, 1, 2, $options);
        // 总数分页应能从总数重新计算末页。
        self::assertSame(3, $full->lastPage());
        // 总数分页也不得沿用旧请求路径。
        self::assertSame('/second?p=3', $full->nextPageUrl());
    }

    /**
     * 通过两次实际查询生成混合模型、基础集合、分页和二进制数据。
     * @return void
     * @throws Throwable 查询、模型水合或快照恢复失败
     * @prompt 跨路径复放使用新请求的模板和路径，不能复用调用者修改过的对象。
     */
    public function testMixedSnapshotAcrossRequests(): void
    {
        // 两种登记类型读取同一测试表，必须依靠本地短名区分类别。
        $self = (new TestEntity())->setTable('dynamic_entities');
        // 第二种模型使用独立的底层查询工厂。
        $other = (new ProbeEntity())->setTable('dynamic_entities');
        // 主模型只取别名，验证不补主键、不自动查询遗漏列。
        $projection = $self->newQuery()
            // 锁定第一条记录以核对别名内容。
            ->where('id', 1)
            // 只需展示列，明确排除敏感字段。
            ->firstOrFail(['name as label']);
        // 第二个模型保留真实主键，用不同记录验证映射。
        $entity = $other->newQuery()
            // 与外层查询的来源分开。
            ->where('id', 2)
            ->firstOrFail();
        $types = ['self' => $self, 'other' => $other];
        $identity = hash('sha256', 'mixed');
        $writer = new CallbackCodec($types, $identity, '/first');
        $options = ['path' => '/first', 'pageName' => 'p'];
        // 非连续数字键和字符串键在两种集合的恢复过程中都要保留。
        $models = new ModelCollection([7 => $projection, '02' => $entity]);
        $page = new LengthAwarePaginator($models, 9, 2, 2, $options);
        // 满页也可能存在下一页，须保留显式探测标志。
        $simple = (new Paginator(new Collection(['x' => 'value']), 1, 2, $options))->hasMorePagesWhen(true);
        $meta = (object) ['raw' => "\xff\0", 'zero' => -0.0, 'missing' => null];
        $result = new Collection(['full' => $page, 'simple' => $simple, 'meta' => $meta]);
        $payload = $writer->encode($result);
        self::assertNotNull($payload);
        self::assertStringNotContainsString('/first', $payload);
        $entity->name = 'changed';
        $meta->raw = 'changed';
        // 新读者不持有冷读对象，页链接必须使用新请求路径。
        $reader = new CallbackCodec($types, $identity, '/second');
        $hot = $reader->restore($payload);
        self::assertSame(Collection::class, $hot::class);
        self::assertInstanceOf(LengthAwarePaginator::class, $hot['full']);
        // 使用当前路径及原页参数名恢复分页链接。
        self::assertSame('/second?p=3', $hot['full']->nextPageUrl());
        // 总数不能以当前集合的长度代替。
        self::assertSame(9, $hot['full']->total());
        $rows = $hot['full']->getCollection();
        self::assertSame(ModelCollection::class, $rows::class);
        // 不允许 items 重排非连续主键。
        self::assertSame([7, '02'], array_keys($rows->all()));
        self::assertSame(TestEntity::class, $rows[7]::class);
        self::assertSame(ProbeEntity::class, $rows['02']::class);
        // 原生水合使用实际连接名，不能把 null 改回调用模型的 default。
        self::assertSame($entity->getConnectionName(), $rows['02']->getConnectionName());
        // 空名解析后的对象仍须是原连接。
        self::assertSame($this->db, $rows['02']->getConnection());
        // 别名投影保持原始列形状，不能隐式补查主键。
        self::assertSame(['label' => 'a'], $rows[7]->getAttributes());
        // 同步原值与数据库读取一致。
        self::assertSame('b', $rows['02']->getRawOriginal('name'));
        self::assertSame('b', $rows['02']->name);
        // 恢复简单分页时不得从已截断条目推断 hasMore。
        self::assertSame('/second?p=3', $hot['simple']->nextPageUrl());
        // 字符串键不能因为分页器重新切片丢失。
        self::assertSame(['x' => 'value'], $hot['simple']->getCollection()->all());
        self::assertSame("\xff\0", $hot['meta']->raw);
        // 严格比较浮点的位模式才能区分正负零。
        self::assertSame(pack('E', -0.0), pack('E', $hot['meta']->zero));
        self::assertNull($hot['meta']->missing);
        $rows['02']->name = 'modified again';
        $again = $reader->restore($payload);
        // 修改上次热读不得影响后续恢复。
        self::assertSame('b', $again['full']['02']->name);
        self::assertNotSame($hot['meta'], $again['meta']);
        self::assertSame(2, $this->events);
        // 两次恢复均不触发补查。
        self::assertCount(2, $this->db->getQueryLog());
    }

    /**
     * 在外层有效数据中插入不可恢复成员，确认整体跳过且无隐式遍历。
     * @return void
     * @throws Throwable 夹具初始化或模型查询失败
     * @prompt 对照同一个原始模型修改前后状态，拒绝分支不得破坏原结果。
     */
    public function testUnsafeMemberSkipsEntireSnapshot(): void
    {
        // 使用已知存在敏感列的行，专门验证运行时隐藏设置。
        $model = (new TestEntity())->setTable('dynamic_entities');
        // 第一条记录包含非空敏感字段。
        $row = $model->newQuery()
            ->where('id', 1)
            ->firstOrFail();
        // 仅登记主模型，其他模型均视为不可缓存的成员。
        $probe = new CallbackCodec(['self' => $model], hash('sha256', 'skip'), '/first');
        // 排除夹具本身无法编码导致的假阳性。
        self::assertNotNull($probe->encode($row));
        $changed = clone $row;
        $changed->name = 'dirty';
        $recent = clone $row;
        $recent->wasRecentlyCreated = true;
        $cast = clone $row;
        $cast->mergeCasts(['name' => 'string']);
        $ran = 0;
        $source = static function () use (&$ran): Generator {
            ++$ran;
            yield 'must not run';
        };
        $cycle = [];
        $cycle['self'] = &$cycle;
        $alias = 'same';
        $object = (object) [];
        $object->self = $object;
        $options = ['path' => '/first', 'pageName' => 'p'];
        // 非默认链接状态会泄露其他请求的查询参数。
        $custom = (new Paginator(['x'], 1, 1, $options))->appends('filter', 'private');
        // 每个反例独立放在合法兄弟节点之后，确保不会发布半份结果。
        foreach ([
            $model, $changed, $recent, $cast, (clone $row)->makeHidden(['secret']),
            (clone $row)->setVisible(['id']), (clone $row)->setAppends(['computed']),
            (clone $row)->setRelation('empty', []), (clone $row)->setConnection('elsewhere'),
            (clone $row)->setTable('another_table'), (new ProbeEntity())->newInstance([], true),
            new ProbeCollection([$row]), [$row, $row], $object, $cycle, [&$alias], $source(),
            new LazyCollection($source), $source, $custom, INF, NAN,
            // 运行时改变集合的字符串转义设置不可丢失。
            (new Collection(['x']))->escapeWhenCastingToString(),
        ] as $unsafe) {
            // 任何不可逆成员都应使整份结果绕过。
            self::assertNull($probe->encode(['valid' => 1, 'invalid' => $unsafe]), get_debug_type($unsafe));
        }
        self::assertSame(0, $ran);
        // 拒绝后可再次安全处理合法空值。
        self::assertNotNull($probe->encode(null));
        // 所有失败分支均未执行额外 SQL。
        self::assertCount(1, $this->db->getQueryLog());
    }

    /**
     * 检查编码期间所有分支共用的字节、深度和节点上限。
     * @return void
     * @throws Throwable 合法边界无法恢复
     * @prompt 长字符串重复出现时应在分配超额副本之前停止，后续调用重新计费。
     */
    public function testCaptureLimits(): void
    {
        // 不登记模型时仍可独立缓存标量及嵌套数组。
        $probe = new CallbackCodec([], hash('sha256', 'budget'), '/');
        // 96 字节外壳和节点，剩余字节刚好容纳整组 Base64。
        $value = str_repeat("\xff", 786360);
        $payload = $probe->encode($value);
        self::assertNotNull($payload);
        // 单条允许恰好达到上限。
        self::assertSame(1048576, strlen($payload));
        // 达到上限的二进制内容也必须无损恢复。
        self::assertSame($value, $probe->restore($payload));
        // 多一个原始字节需要额外四个编码字节。
        self::assertNull($probe->encode($value . 'x'));
        $part = str_repeat('a', 400000);
        // 两个独立子树不能分别消费整份预算。
        self::assertNull($probe->encode([[$part], [$part]]));
        // 外层键也参与节点计数。
        self::assertNull($probe->encode(array_fill(0, 8192, null)));
        $nested = null;
        for ($i = 1; $i < 32; ++$i) {
            $nested = [$nested];
        }
        $encoded = $probe->encode($nested);
        self::assertNotNull($encoded);
        // 最深路径需允许键值对包装增加的 JSON 层级。
        self::assertSame($nested, $probe->restore($encoded));
        // 再加一层超过业务深度。
        self::assertNull($probe->encode([$nested]));
    }

    /**
     * 用独立的字节样本固定候选协议的标量表示、键顺序及外壳。
     * @return void
     * @throws Throwable 规范载荷未通过检查
     * @prompt 避免读写两端同时改变格式后往返测试仍通过。
     */
    public function testWireSamples(): void
    {
        $identity = str_repeat('a', 64);
        $probe = new CallbackCodec([], $identity, '/');
        $prefix = '["callback-query",1,"' . $identity . '",';
        foreach ([
            [null, '["n"]'], [false, '["b",false]'], [0, '["i","0"]'],
            [-0.0, '["f","gAAAAAAAAAA="]'], ["\xff", '["s","/w=="]'],
            [[7 => '', 'x' => '0'], '["a",[[["i","7"],["s",""]],[["s","eA=="],["s","MA=="]]]]'],
        ] as [$value, $root]) {
            $payload = $prefix . $root . ']';
            // 写入端必须生成逐字节相同的紧凑格式。
            self::assertSame($payload, $probe->encode($value));
            // 独立验证器也须接受这些固定的旧字节。
            self::assertSame(json_decode($root, true, 100, JSON_THROW_ON_ERROR), $probe->validatedRoot($payload));
            // 读取端保留精确的类型和键顺序。
            self::assertSame($value, $probe->restore($payload));
        }
    }

    /**
     * 注入合法 JSON 但错误的类型、键和元数据。
     * @return void
     * @throws Throwable 夹具准备或样本编码失败
     * @prompt 欺骗性的模型短名不能触发自动加载，候选失败不应产生任何事件。
     */
    public function testRejectsInvalidSnapshotSemantics(): void
    {
        $model = new TestEntity();
        $identity = hash('sha256', 'semantic');
        $reader = new CallbackCodec(['self' => $model], $identity, '/');
        // 用真实水合路径准备合法样本，连接名由实际查询的连接给出。
        $valid = $reader->encode($model->newInstance([], true)->setConnection($this->db->getName()));
        self::assertNotNull($valid);
        // 获取真实定义摘要，避免无效类型测试被较早的摘要检查掩盖。
        $definition = json_decode($valid, true, 100, JSON_THROW_ON_ERROR)[3][2];
        $attempted = [];
        $loader = static function (string $class) use (&$attempted): void {
            $attempted[] = $class;
        };
        spl_autoload_register($loader, true, true);
        try {
            $key = ['s', 'eA=='];
            $items = ['c', 'base', ['a', []]];
            // 这些节点都具有可解析的外壳，须由语义验证器逐项拒绝。
            foreach ([
                ['m', 'UnknownCallbackFixture', $definition, ['a', []]], ['m', 'self', 'bad', ['a', []]],
                ['m', 'self', $definition, ['a', [[$key, $items]]]], ['c', 'custom', ['a', []]],
                ['a', [[$key, ['n']], [$key, ['n']]]], ['a', [[['s', 'MQ=='], ['n']]]],
                ['i', '01'], ['i', (string) PHP_INT_MAX . '0'], ['s', 'eA'], ['f', 'eA=='],
                ['p', 'simple', 1, 2, $key, 1, $items], ['p', 'length', 1, 0, $key, 1, $items],
                ['p', 'length', PHP_INT_MAX, 2, $key, 1, $items],
            ] as $node) {
                $payload = json_encode(['callback-query', 1, $identity, $node], JSON_THROW_ON_ERROR);
                CallbackShape::check($payload, $identity);
                // 候选登记和最终热读必须拒绝完全相同的语义错误。
                foreach ([$reader->validatedRoot(...), $reader->restore(...)] as $read) {
                    try {
                        $read($payload);
                        self::fail('Invalid semantic node accepted.');
                    } catch (QueryCacheSerializationException $error) {
                        // 只接受语义拒绝，不以任意异常代替。
                        self::assertSame('Incompatible callback result.', $error->getMessage());
                    }
                }
            }
        } finally {
            spl_autoload_unregister($loader);
        }
        self::assertNotContains('UnknownCallbackFixture', $attempted);
        self::assertSame(0, $this->events);
        // 解码器不能通过查询来确认载荷里的模型类别。
        self::assertSame([], $this->db->getQueryLog());
    }

    /**
     * 在无请求状态时让十六个读者等待同一许可，并交错使用独立只读构造器。
     * @return void
     * @throws Throwable 预留、发布或子协程执行失败
     * @prompt 每个读者第一次尝试后在协调器中让出执行权，写者须等全部读者进入竞争后才发布。
     */
    public function testSharedWaitWithoutRequest(): void
    {
        $container = ApplicationContext::getContainer();
        self::assertInstanceOf(Container::class, $container);
        // 使用实际配置解析器，明确关闭请求层。
        $container->set(ConfigInterface::class, new Config(['model_cache' => ['query' => ['enabled' => true, 'store' => 'test']]]));
        $config = QuerySettings::resolve($container);
        self::assertNotNull($config);
        $store = new MemoryQueryStore();
        $manager = new QueryCacheManager(null, $store, $config);
        $acquire = new ReflectionMethod($manager, 'acquire');
        $verification = hash('sha256', 'wait');
        $probe = new CallbackCodec([], $verification, '/');
        // 同一匿名目标分别使用旧 ORM 竞争策略和闭包等待策略。
        $target = new QueryTarget(hash('sha256', 'scope'), md5('wait'), $verification, null, [], 16, 32, 1048576, validator: $probe);
        $owner = $store->acquire($target, false, 30000)->permit;
        self::assertNotNull($owner);
        [$busy] = $acquire->invoke($manager, $target, false, 0);
        self::assertNull($busy->permit);
        self::assertNull($busy->hit);
        foreach ([[], ['tag']] as $tags) {
            $waiting = new QueryTarget($target->scope, $target->fingerprint, $verification, null, $tags, 16, 32, 1048576, validator: $probe);
            try {
                // 截止后不允许再退避或申请第二次，降级由上层按标签决定。
                $acquire->invoke($manager, $waiting, false, 0, true);
                self::fail('Expired wait was accepted.');
            } catch (QueryCacheStorageException $error) {
                // 无许可不能误报为命中或进入发布流程。
                self::assertSame('metadata_wait', $error->stage);
            }
        }
        self::assertCount(4, $store->calls);
        $done = new Channel(16);
        $model = new TestEntity();
        $deadline = hrtime(true) + 1000000000;
        for ($i = 0; $i < 16; ++$i) {
            Coroutine::create(static function () use ($model, $i, $done, $manager, $target, $deadline, $acquire): void {
                try {
                    // 共享层独用时不能借助请求状态协调。
                    self::assertNull(RequestScope::current());
                    // 在各自的协程内构造探针，奇数协程仅执行读取。
                    $builder = new CallbackBuilder($model->newQuery()->getQuery(), $model);
                    // 偶数协程在克隆上触发一次拒绝，恢复后再检查原对象。
                    if ($i % 2 === 0) {
                        try {
                            // 写入必须在执行任何 SQL 前被拒绝。
                            (clone $builder)->delete();
                        } catch (LogicException $error) {
                            // 只有只读探针的拒绝才符合预期。
                            self::assertSame('Query cache callbacks are read-only.', $error->getMessage());
                        }
                    }
                    [$decision] = $acquire->invoke($manager, $target, false, $deadline, true);
                    // 等待跨越其他协程的拒绝操作后，本次计数仍须独立。
                    self::assertSame(1 - $i % 2, $builder->rejections());
                    self::assertNull($decision->permit);
                    $done->push($decision->hit?->payload);
                } catch (Throwable $error) {
                    // 交还父协程报告，避免协程异常提前终止测试进程。
                    $done->push($error);
                }
            });
        }
        // create 同步运行到首次让出；每个读者至少申请过一次才允许发布。
        self::assertGreaterThanOrEqual(20, count($store->calls));
        $payload = $probe->encode('winner');
        self::assertNotNull($payload);
        // 所有读者都必须观察到这次发布，不能提前独立回源。
        self::assertSame(PublishResult::Published, $store->publish($owner, $payload, 60));
        for ($i = 0; $i < 16; ++$i) {
            $result = $done->pop(2);
            // 传播实际失败位置，不能把超时和子任务错误视为正常未命中。
            if ($result instanceof Throwable) {
                throw $result;
            }
            self::assertSame($payload, $result);
        }
        // 克隆上的拒绝不能向数据库发出任何写入。
        self::assertSame([], $this->db->getQueryLog());
    }

    /**
     * 在同一常驻容器切换独立开关，确保策略共用且无全局配置污染。
     * @return void
     * @throws Throwable 配置或启动监听器初始化失败
     * @prompt 旧适配器仅在开启闭包原子模式时拒绝，空映射和仅请求层不依赖 Redis。
     */
    public function testCallbackSettingsAndBoot(): void
    {
        $container = ApplicationContext::getContainer();
        self::assertInstanceOf(Container::class, $container);
        $settings = new Config(['model_cache' => ['context' => ['enabled' => true], 'query' => ['enabled' => false, 'ttl' => 17]]]);
        $container->set(ConfigInterface::class, $settings);
        $listener = new QueryCacheBootListener($container);
        $event = new \stdClass();
        // 缺省开关不启用闭包查询。
        self::assertNull(QuerySettings::resolveCallback($container));
        $settings->set('model_cache.callback_query', ['enabled' => true]);
        $listener->process($event);
        $config = QuerySettings::resolveCallback($container);
        self::assertNotNull($config);
        self::assertSame(32, $config['max_depth']);
        self::assertSame(16384, $config['max_nodes']);
        self::assertSame([], $config['model_types']);
        // 只复用寿命，不启用原 ORM 路径。
        self::assertSame(17, $config['query']['ttl']);
        // 再次从同一容器解析，排除全局开关被覆盖。
        self::assertNull(QuerySettings::resolve($container));
        foreach ([
            ['enabled' => null], ['enabled' => 'false'], ['max_depth' => 33], ['max_depth' => 0],
            ['max_nodes' => 16385], ['max_nodes' => '1'], ['unknown' => 1],
            ['model_types' => ['self' => TestEntity::class]],
            ['model_types' => ['a' => 'Item', 'b' => '\\item']],
        ] as $invalid) {
            $settings->set('model_cache.callback_query', $invalid + ['enabled' => true]);
            try {
                $listener->process($event);
                self::fail('Invalid callback configuration accepted.');
            } catch (QueryCacheConfigurationException $error) {
                // 错误只能定位本地配置项。
                self::assertStringContainsString('model_cache.callback_query', $error->getMessage());
            }
        }
        $settings->set('model_cache.callback_query', ['enabled' => true, 'max_nodes' => 1]);
        $settings->set('model_cache.query.store', 'legacy');
        // 旧后端没有显式声明闭包原子登记能力。
        $container->set('legacy', new MemoryQueryStore());
        $this->expectException(QueryCacheConfigurationException::class);
        $this->expectExceptionMessage('CallbackQueryStore');
        $listener->process($event);
    }

    /**
     * 旧原子适配器可以继续接收 ORM 请求，但不能隐式启用闭包协议。
     * @return void
     * @throws Throwable 容器或配置初始化异常
     * @prompt 配置拒绝之前不能向后端写入探测值或占用加载许可。
     */
    public function testLegacyStoreCapability(): void
    {
        $container = ApplicationContext::getContainer();
        self::assertInstanceOf(Container::class, $container);
        $legacy = new MemoryQueryStore();
        $container->set('legacy', $legacy);
        // 仅本用例显式选择旧原子服务。
        $container->set(ConfigInterface::class, new Config(['model_cache' => ['query' => ['enabled' => true, 'store' => 'legacy']]]));
        $config = QuerySettings::resolve($container);
        self::assertNotNull($config);
        // 原 ORM 配置仍能取得同一服务。
        self::assertSame($legacy, QuerySettings::store($container, $config));
        try {
            QuerySettings::callbackStore($container, $config);
            self::fail('Legacy atomic store implicitly opted in.');
        } catch (QueryCacheConfigurationException $error) {
            // 能力检查只看声明，不访问任何缓存条目。
            self::assertStringContainsString('CallbackQueryStore', $error->getMessage());
            self::assertSame([], $legacy->calls);
        }
    }

    /**
     * 将闭包字节临时装入单列快照，对照原 ORM 行共享同一个请求索引。
     * @return void
     * @throws Throwable 请求状态、计划编译或快照恢复异常
     * @prompt 仅用两个隔离计划验证现有账本，正式实现不得用 SQL 推断闭包身份。
     */
    public function testSharedRequestBudget(): void
    {
        $container = ApplicationContext::getContainer();
        self::assertInstanceOf(Container::class, $container);
        $settings = new Config(['model_cache' => ['context' => ['enabled' => true], 'query' => ['enabled' => true]]]);
        $container->set(ConfigInterface::class, $settings);
        // 分别让第二项触发槽位不足、字节不足和正常共存。
        foreach ([[1, 4096, 1], [2, 512, 1], [2, 4096, 2]] as [$limit, $budget, $expected]) {
            $settings->set('model_cache.query.max_context_bytes', $budget);
            $state = RequestScope::run(static function () use ($settings, $expected) {
                $request = RequestScope::current();
                self::assertNotNull($request);
                $state = $request->queries();
                $entries = new ReflectionProperty($state, 'entries');
                $bytes = new ReflectionProperty($state, 'bytes');
                $model = new TestEntity();
                $args = [];
                $settings->set('model_cache.query.namespace', 'orm');
                // 同一查询用不同命名空间模拟协议隔离，只验证请求计费。
                $orm = QueryPlan::compile($model->newQuery(), 'get', $args);
                $settings->set('model_cache.query.namespace', 'callback-query:v1');
                // 第二个计划仅作为测试用身份载体。
                $callback = QueryPlan::compile($model->newQuery(), 'get', $args);
                self::assertNotNull($orm);
                self::assertNotNull($callback);
                self::assertNotSame($orm->fingerprint, $callback->fingerprint);
                $probe = new CallbackCodec([], $callback->verification, '/');
                $payload = $probe->encode('value');
                self::assertNotNull($payload);
                $options = ['key' => null, 'tags' => [], 'force' => false, 'ttl' => 60, 'refresh' => false];
                $load = static function (QuerySnapshot $snapshot) use ($payload): string {
                    // 回源才装入字节，命中则使用账本保存的原始列。
                    if ($snapshot->rows === null) {
                        $snapshot->capture([['payload' => $payload]]);
                    }
                    // 保留原始字符串，交由闭包解码器复放。
                    return $snapshot->replay()[0]['payload'];
                };
                $state->execute($orm, $options, static function (QuerySnapshot $snapshot): void {
                    $snapshot->capture([['id' => 1]]);
                });
                $before = $bytes->getValue($state);
                self::assertGreaterThan(0, $before);
                // 容量不足时仍须返回本次结果，不能挤掉已有 ORM 项。
                self::assertSame('value', $probe->restore($state->execute($callback, $options, $load)));
                // 槽位和字节预算任一不足均只保留原始项。
                self::assertCount($expected, $entries->getValue($state));
                // 确认原项身份仍在，避免把替换误算为容量拒绝。
                self::assertArrayHasKey($orm->fingerprint, $entries->getValue($state));
                $state->forget($orm->scope, $orm->fingerprint, null, []);
                $state->execute($callback, $options, $load);
                // 释放 ORM 项后闭包条目可占用空出的预算。
                self::assertArrayHasKey($callback->fingerprint, $entries->getValue($state));
                $used = $bytes->getValue($state);
                // 重复命中不应重复计费。
                self::assertSame($payload, $state->execute($callback, $options, $load));
                // 复用同一请求账本的字节数应保持不变。
                self::assertSame($used, $bytes->getValue($state));
                return $state;
            }, $limit);
            // 关闭后即使保留对旧状态的引用，也不能留下快照或计费。
            self::assertSame([], (new ReflectionProperty($state, 'entries'))->getValue($state));
            // 关闭信号必须归还全部逻辑字节。
            self::assertSame(0, (new ReflectionProperty($state, 'bytes'))->getValue($state));
        }
    }

    /**
     * 验证旧后端能存放不透明字节，但补标签仍强制校验 ORM v2。
     * @return void
     * @throws Throwable 原子预留、发布或读取失败
     * @prompt 候选校验失败后原标签集合必须保持不变。
     */
    public function testLegacyRegistrationRejectsCallbackPayload(): void
    {
        $store = new MemoryQueryStore();
        $scope = hash('sha256', 'callback-query:v1');
        $id = md5('one');
        $verification = hash('sha256', 'one');
        $plain = new QueryTarget($scope, $id, $verification, null, [], 16, 32, 1048576);
        $permit = $store->acquire($plain, false, 30000)->permit;
        self::assertNotNull($permit);
        $payload = json_encode(['callback-query', 1, $verification, ['n']], JSON_THROW_ON_ERROR);
        // 仅发布时后端不需要理解载荷结构。
        self::assertSame(PublishResult::Published, $store->publish($permit, $payload, 60));
        // 追加唯一标签迫使旧端执行候选校验。
        $tagged = new QueryTarget($scope, $id, $verification, null, [hash('sha256', 'tag')], 16, 32, 1048576);
        try {
            $store->acquire($tagged, false, 30000);
            self::fail('Legacy validator accepted callback payload.');
        } catch (QueryCacheSerializationException) {
            // 失败后复查原始数据，避免先登记再校验。
            $hit = $store->acquire($plain, false, 30000)->hit;
            self::assertNotNull($hit);
            self::assertSame($payload, $hit->payload);
            self::assertSame([], $hit->tags);
        }
        $probe = new CallbackCodec([], $verification, '/');
        $callback = new QueryTarget($scope, $id, $verification, null, $tagged->tags, 16, 32, 1048576, validator: $probe);
        // 本地校验器不能进入 Redis Lua 参数或影响既有 JSON 字段。
        self::assertSame(json_encode($tagged, JSON_THROW_ON_ERROR), json_encode($callback, JSON_THROW_ON_ERROR));
        $store->now = 1000;
        $store->corrupt = true;
        try {
            $store->acquire($callback, false, 30000);
            self::fail('Corrupt candidate acquired a tag.');
        } catch (QueryCacheSerializationException) {
            // 恢复真实读取，检查候选拒绝后没有污染元数据。
            $store->corrupt = false;
            // 旧结果仍无标签。
            self::assertSame([], $store->acquire($plain, false, 30000)->hit?->tags);
        }
        $registered = $store->acquire($callback, false, 30000)->hit;
        self::assertNotNull($registered);
        self::assertSame($payload, $registered->payload);
        self::assertSame($tagged->tags, $registered->tags);
        self::assertSame(59000, $registered->remainingMs);
    }
}
