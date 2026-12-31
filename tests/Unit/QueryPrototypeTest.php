<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Unit;

use Exception;
use HyperfTest\ModelCache\Support\BatchProbe;
use HyperfTest\ModelCache\Support\ChainEntity;
use HyperfTest\ModelCache\Support\ChainProbe;
use HyperfTest\ModelCache\Support\ProbeCollection;
use HyperfTest\ModelCache\Support\ProbeEntity;
use HyperfTest\ModelCache\Support\QueryProbe;
use HyperfTest\ModelCache\Support\TerminalProbe;
use HyperfTest\ModelCache\Support\TestEntity;
use Hyperf\Config\Config;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Database\ConnectionResolver;
use Hyperf\Database\ConnectionResolverInterface;
use Hyperf\Database\Exception\MultipleRecordsFoundException;
use Hyperf\Database\Exception\QueryException;
use Hyperf\Database\Model\Collection as ModelCollection;
use Hyperf\Database\Model\Events\Retrieved;
use Hyperf\Database\Model\ModelNotFoundException;
use Hyperf\Database\MySqlConnection;
use Hyperf\Database\Query\Expression;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSource;
use Hyperf\Engine\Channel;
use Hyperf\Event\EventDispatcher;
use Hyperf\Event\ListenerProvider;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Contract\CacheScopeProvider;
use Hyperf\ModelCache\Exception\QueryCacheException;
use Hyperf\ModelCache\Exception\QueryCacheKeyConflictException;
use Hyperf\ModelCache\Manager;
use Hyperf\ModelCache\Query\QueryCacheBuilder;
use Hyperf\ModelCache\Query\QueryPlan;
use Hyperf\Paginator\ConfigProvider;
use Hyperf\Paginator\Paginator;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionException;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/**
 * 以原生 ORM 为对照，分别验证生产请求缓存、P0 行复放和链式分派。
 * @prompt 同时验证返回值、事件序列与执行成本，防止伪命中。
 */
final class QueryPrototypeTest extends TestCase
{
    private ?ContainerInterface $previous;
    private MySqlConnection $db;
    private Container $container;
    private array $events = [];
    private string $marker = 'cold';
    private ?Channel $pause = null;
    private ?Channel $resume = null;

    /**
     * 安装独立数据库及可观测水合顺序的事件监听器。
     * @return void
     * @throws PDOException 无法打开内存数据库或初始化对照行
     * @prompt retrieved 监听器刻意修改并同步原始值，用不同标记识别复放时错误地缓存了水合后的属性。
     */
    protected function setUp(): void
    {
        // 同一进程会复用 ApplicationContext，先保留原容器以便用例结束后恢复。
        $this->previous = ApplicationContext::hasContainer() ? ApplicationContext::getContainer() : null;
        // 使用框架分页组件的依赖定义，保留真实分页器构造路径。
        $this->container = $container = new Container(new DefinitionSource((new ConfigProvider())()['dependencies']));
        ApplicationContext::setContainer($container);
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE mc_entities (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec("INSERT INTO mc_entities VALUES (1,'a'),(2,'b'),(3,'c')");
        $this->db = new MySqlConnection($pdo, 'prototype', '', ['driver' => 'mysql']);
        // 只在用例容器中启用查询缓存，隔离默认配置。
        $container->set(ConfigInterface::class, new Config(['model_cache' => [
            'context' => ['enabled' => true], 'query' => ['enabled' => true],
        ]]));
        $this->db->enableQueryLog();
        // 原生路径和缓存路径共用同一个可记录 SQL 的连接。
        $container->set(ConnectionResolverInterface::class, new ConnectionResolver(['default' => $this->db]));
        $listeners = new ListenerProvider();
        $listeners->on(Retrieved::class, function (Retrieved $event): void {
            $model = $event->getModel();
            $this->events[] = $model->getKey();
            // 只在并发场景暂停水合，给另一协程机会在快照发布前改变状态。
            if ($this->pause !== null) {
                $this->pause->push(true);
                // 有恢复通道时由测试精确控制放行顺序，避免靠调度时间推断先后。
                if ($this->resume) {
                    $this->resume->pop(2);
                } else {
                    // 没有放行信号时保持任务挂起，为超时或取消路径留下观察窗口。
                    \Swoole\Coroutine::sleep(1);
                }
            }
            // 注入监听器失败，验证已取出的数据库行不会因水合失败而被发布。
            if ($this->marker === 'throw') {
                throw new RuntimeException('listener');
            }
            // 仅对投影中存在的名称附加水合标记，避免测试自行补入未查询的列。
            if (isset($model->name)) {
                $model->name .= ':' . $this->marker;
                $model->syncOriginal();
            }
        });
        // 用实际事件分派器观察每次水合，包含命中后的复放。
        $container->set(EventDispatcherInterface::class, new EventDispatcher($listeners));
    }

    /**
     * 解除测试容器和监听器对后续用例的影响。
     * @return void
     * @prompt 同一测试进程可能复用容器和模型静态状态，单独运行及整套运行都应得到相同结果。
     */
    protected function tearDown(): void
    {
        // 恢复全局容器引用，避免用例结束后仍访问测试数据库。
        (new ReflectionProperty(ApplicationContext::class, 'container'))->setValue(null, $this->previous);
    }

    /**
     * 为三组读取对照提供相同输入。
     * @return iterable<array{string,list<mixed>,list<int>}> 方法、位置参数和按水合顺序排列的主键
     * @prompt 简单分页先水合第三行再裁剪，事件序列比第一页实际展示的行数多一。
     */
    public static function reads(): iterable
    {
        yield ['find', [2], [2]];
        yield ['first', [], [1]];
        yield ['get', [], [1, 2, 3]];
        yield ['findMany', [[3, 1]], [1, 3]];
        yield ['paginate', [2, ['*'], 'p', 1], [1, 2]];
        // 简单分页先水合第三行再裁剪，事件序列比第一页实际展示的行数多一。
        yield ['simplePaginate', [2, ['*'], 'p', 1], [1, 2, 3]];
        // 简单分页将单列字符串交给 get，精确删除也必须接受相同位置参数。
        yield ['simplePaginate', [2, 'id', 'p', 1], [1, 2, 3]];
        yield ['simplePaginate', [3, ['*'], 'p', 1], [1, 2, 3]];
        yield ['simplePaginate', [2, ['*'], 'p', 3], []];
    }

    /**
     * 取得生产路径的构造器。
     * @param bool $batch 是否启用批量写主键失效
     * @return QueryCacheBuilder 当前模型的新查询
     * @throws Throwable 测试模型启动或查询构造失败
     * @prompt 同时验证返回值、事件序列与执行成本，防止伪命中。
     */
    private function query(bool $batch = false): QueryCacheBuilder
    {
        $builder = TestEntity::query($batch);
        self::assertInstanceOf(QueryCacheBuilder::class, $builder);
        return $builder;
    }

    /**
     * 对照请求冷热读取的 SQL 次数和水合事件。
     * @param string $method 读取入口
     * @param list<mixed> $args 终结方法参数
     * @param list<int> $ids 预期水合主键序列
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：只有普通分页需要额外的总数查询。改变事件标记可识别是否直接复用了模型对象。
     */
    #[DataProvider('reads')]
    public function testRequestCacheMatchesNative(string $method, array $args, array $ids): void
    {
        // 只有普通分页需要额外的总数查询。改变事件标记可识别是否直接复用了模型对象。
        RequestScope::run(function () use ($method, $args, $ids): void {
            // 带名称捕获首份快照，空结果也需参与对照。
            $cold = $this->query()->withCache('one', force: true);
            $cold->orderBy('id');
            $result = $cold->{$method}(...$args);
            // 完整分页包含计数与取行两条 SQL，其他入口只允许一次读取。
            self::assertCount($method === 'paginate' ? 2 : 1, $this->db->getQueryLog());
            $this->marker = 'hot';
            $native = $this->query();
            $native->orderBy('id');
            $expected = $native->{$method}(...$args);
            $this->events = [];
            $this->db->flushQueryLog();
            $hot = $this->query(true);
            $hot->orderBy('id');
            // 移除名称后用相同终结参数验证自动指纹复用。
            $actual = $hot->withCache()->{$method}(...$args);
            self::assertNotSame($result, $actual);
            // 比较公开结果结构，覆盖模型转换和分页元数据。
            self::assertSame($expected->toArray(), $actual->toArray());
            self::assertSame($ids, $this->events);
            // 复放后构造器的 SQL 状态须与原生调用一致。
            self::assertSame($native->toSql(), $hot->toSql());
            // 参数顺序也要保持，防止复用构造器时条件错位。
            self::assertSame($native->getBindings(), $hot->getBindings());
            $target = $this->query();
            $target->orderBy('id');
            // 按原始方法和参数定位同一快照，避免依赖名称。
            self::assertTrue($target->forgetCache($method, $args));
            // 精确删除只能编译目标，不能实际执行读取。
            self::assertSame([], $this->db->getQueryLog());
            // 删除后的访问必须重新走加载路径。
            $target->withCache()->{$method}(...$args);
            // 按原生分页成本核对累计 SQL，避免把命中后重复计数误判为成功复放。
            self::assertCount($method === 'paginate' ? 2 : 1, $this->db->getQueryLog());
        });
    }

    /**
     * 验证最终投影决定查询身份，名称和标签只影响关联。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：显式投影优先于 first 的列参数，故意排除主键。
     */
    public function testProjectionIdentityAndManualInvalidation(): void
    {
        RequestScope::run(function (): void {
            $q = $this->query();
            // 为后续投影优先级和名称冲突固定查询条件。
            $q
                // 显式投影优先于 first 的列参数，故意排除主键。
                ->select('name')
                // 与后续匿名读取固定到同一行。
                ->where('id', 1);
            // 使用字符串零作有效名称，并让方法列与已有投影不同。
            $row = $q->withCache('0', tags: ['a'])->first(['id']);
            // 模型应采用已选投影，水合事件只作用于实际返回列。
            self::assertSame(['name' => 'a:cold'], $row->getAttributes());
            $this->db->update("update mc_entities set name = 'new' where id = 1");
            $this->db->flushQueryLog();
            // 每次创建独立构造器，排除前次终结操作的局部状态。
            $read = fn () => $this->query()->where('id', 1);
            // 等价投影应复用原行并为它追加别名与分组。
            self::assertSame('a:cold', $read()->withCache('alias', tags: ['b'])->first(['name'])->getAttribute('name'));
            foreach (['withCache', 'clearCache'] as $mode) {
                try {
                    // 省略投影改变了指纹，两个入口都不能抢占旧名称。
                    $read()->{$mode}('0')->first();
                    self::fail('Conflicting projection');
                } catch (QueryCacheKeyConflictException) {
                    // 冲突后用未登记的标签尝试删除，确认拒绝的请求没有改写原关联。
                    self::assertFalse(TestEntity::forgetCache('alias', ['other']));
                }
            }
            // 名称冲突必须在执行任何数据库操作前被识别。
            self::assertSame([], $this->db->getQueryLog());
            // 匿名刷新也必须替换已命名的同一投影。
            self::assertSame('new:cold', $read()->clearCache()->first(['name'])->getAttribute('name'));
            // 只命中第二个条件标签也足以删除整个指纹。
            self::assertTrue(TestEntity::forgetCache('0', ['other', 'b']));
            // 指纹被删除后其他别名不应仍可按旧分组命中。
            self::assertFalse(TestEntity::forgetCache('alias', ['a']));
            // 同一投影重新加载，作为绑定类型对照。
            $read()->withCache()->first(['name']);
            // 字符串主键不能与数值绑定共用指纹。
            $this->query()->where('id', '1')->withCache()->first(['name']);
            // 结合刷新及两种绑定核对独立加载次数。
            self::assertCount(3, $this->db->getQueryLog());
        });
    }

    /**
     * 对照空结果与未找到异常的缓存行为。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：相同的缺行结果可以返回 null 或触发异常，必须同时验证 SQL 是否重复执行。
     */
    public function testMissingResultsAndExceptions(): void
    {
        // 相同的缺行结果可以返回 null 或触发异常，必须同时验证 SQL 是否重复执行。
        RequestScope::run(function (): void {
            foreach (['first', 'firstOrFail', 'find', 'findOrFail', 'get', 'paginate', 'simplePaginate'] as $method) {
                // 主键入口使用确定不存在的 ID，其他入口沿用构造器的空结果条件。
                $args = str_starts_with($method, 'find') ? [99] : [];
                $this->db->flushQueryLog();
                foreach ([false, true, false] as $force) {
                    $q = $this->query();
                    $q->where('id', 99);
                    try {
                        $q->withCache(force: $force);
                        $result = match ($method) {
                            // 普通主键读取缺行应返回 null，复放不能构造空模型。
                            'find' => $q->find(99),
                            // 同一缺失主键走强制读取，命中负缓存也必须保留异常中的 ID。
                            'findOrFail' => $q->findOrFail(99),
                            // 其余入口沿用构造器已有条件，不再附加主键以免改变被测指纹。
                            default => $q->{$method}(),
                        };
                        // 正常返回仅适用于允许缺行的方法。
                        self::assertFalse(str_ends_with($method, 'Fail'));
                        // 单条和集合用各自的空结果语义，先排除 null 再统计元素以免触发类型错误。
                        self::assertTrue($result === null
                            // 非空引用对应集合或分页器，只接受没有实际项目的结果。
                            || count($result) === 0);
                    } catch (ModelNotFoundException $error) {
                        // 核对异常上下文，避免错误模型或丢失的主键列表仅凭异常类型通过测试。
                        self::assertSame(TestEntity::class, $error->getModel());
                        // 缺行异常必须保留原始主键参数。
                        self::assertSame($args, $error->getIds());
                    }
                }
                // 用累计次数确认缺行策略对各入口一致。
                self::assertCount(2, $this->db->getQueryLog(), $method);
            }
        });
    }

    /**
     * 确认等待者可复用加载，删除、刷新与取消能撤销旧发布权。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：首个加载者已在水合阶段暂停，后续竞争者必须能独立运行到完成。
     */
    public function testRequestFlightsAndRevocation(): void
    {
        foreach (['wait', 'forget', 'refresh', 'cancel'] as $action) {
            RequestScope::run(function () use ($action): void {
                $this->db->flushQueryLog();
                $ready = $this->pause = new Channel(1);
                $resume = $this->resume = new Channel(1);
                // 在持有者水合前建立带名称与标签的在途记录。
                $owner = RequestScope::spawn(fn () => $this->query()->withCache('old', tags: ['group'])->find(1));
                // 先等持有者到达屏障，确保后续动作发生在发布前。
                self::assertTrue($ready->pop(1));
                // 首个加载者已在水合阶段暂停，后续竞争者必须能独立运行到完成。
                $this->pause = null;
                // 启动第二个读者并补登记名称，验证等待者复用首个加载者的查询。
                if ($action === 'wait') {
                    // 不同别名仍应等待同一指纹的加载结果。
                    $other = RequestScope::spawn(fn () => $this->query()->withCache('second', tags: ['b'])->find(1));
                } elseif ($action === 'forget') {
                    // 发布前按组失效，检查被撤销的旧加载不能回填。
                    self::assertTrue(TestEntity::forgetCache(tags: ['group']));
                } elseif ($action === 'refresh') {
                    // 改变数据库值后主动刷新，通过名称区分新旧加载者的结果。
                    $this->db->update("update mc_entities set name = 'changed' where id = 1");
                    // 在旧任务挂起时为同一指纹建立后继快照。
                    $this->query()->clearCache()->find(1);
                } else {
                    // 取消在途加载，检查未完成的水合不会生成可复用条目。
                    $owner->cancel();
                }
                $resume->push(true);
                try {
                    $owner->await();
                    self::assertNotSame('cancel', $action);
                } catch (RuntimeException $e) {
                    // 只有取消场景允许任务失败，其他分支的运行异常不能被吞掉。
                    self::assertSame('cancel', $action);
                    // 核实异常来源是主动取消，排除意外查询失败。
                    self::assertStringContainsString('cancelled', $e->getMessage());
                }
                // 等待场景额外检查第二个名称可以按继承的标签删除，且两次读取共用一次 SQL。
                if (isset($other)) {
                    // 等待者应取得原持有者请求的主键。
                    self::assertSame(1, $other->await()->getKey());
                    // 两名读者只应产生一次实际取行。
                    self::assertCount(1, $this->db->getQueryLog());
                    // 通过旧标签删除新名称，验证等待完成后关联已合并。
                    self::assertTrue(TestEntity::forgetCache('second', ['group']));
                }
                $this->db->flushQueryLog();
                // 所有竞争动作结束后重新观察当前可复用结果。
                $value = $this->query()->withCache()->find(1);
                // 刷新已经建立新副本，其他场景清理后都要重新查库一次。
                self::assertCount($action === 'refresh' ? 0 : 1, $this->db->getQueryLog());
                // 新值与原名称都应保留，防止旧加载完成后覆盖后继快照。
                if ($action === 'refresh') {
                    // 旧持有者恢复执行不能覆盖刷新后的字段。
                    self::assertSame('changed:cold', $value->getAttribute('name'));
                    // 无标签刷新应保留原有关联。
                    self::assertTrue(TestEntity::forgetCache('old', ['group']));
                }
            });
        }
    }

    /**
     * 验证批量缺失判断和独立协程的请求边界。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：重复主键只要求找到一次；真正缺少 99 时必须保留原始请求列表。
     */
    public function testBatchCompletenessAndIndependentCoroutine(): void
    {
        // 重复主键只要求找到一次；真正缺少 99 时必须保留原始请求列表。
        RequestScope::run(function (): void {
            foreach ([1, 2] as $attempt) {
                // 混合乱序与重复主键，验证必需批量读取的集合语义。
                $rows = $this->query()->withCache()->findOrFail([2, 1, 1]);
                // 按实际主键核对去重后的成员。
                self::assertSame([1, 2], $rows->modelKeys());
                try {
                    // 即使允许空缓存也不能把部分缺失的集合当作完整命中。
                    $this->query()->withCache(force: true)->findOrFail([1, 99]);
                    self::fail('Partial result accepted');
                } catch (ModelNotFoundException $error) {
                    // 批量必需读取失败时核对完整输入列表，避免只保留缺失 ID 改变原生异常。
                    self::assertSame([1, 99], $error->getIds());
                }
                // 每次不完整读取都需要重新查询。
                self::assertCount(1 + $attempt, $this->db->getQueryLog());
            }
            $done = new Channel(1);
            \Hyperf\Engine\Coroutine::create(function () use ($done): void {
                // 重新访问完整集合，确认失败批次没有破坏先前条目。
                $this->query()->withCache()->findOrFail([2, 1, 1]);
                // 子协程向父任务报告是否意外继承请求上下文。
                $done->push(RequestScope::current() === null);
            });
            // 有界等待确保观察发生在子任务完成检查之后。
            self::assertTrue($done->pop(1));
            // 核对独立协程与请求内读取的真实回源总数。
            self::assertCount(4, $this->db->getQueryLog());
        });
    }

    /**
     * 检查作用域和原始表达式绕过刷新时的别名状态。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：先建立可命中的名称，才能发现绕过查询误清旧值的情况。
     */
    public function testScopedAndRawReadsCannotRefreshAnExistingAlias(): void
    {
        // 先建立可命中的名称，才能发现绕过查询误清旧值的情况。
        RequestScope::run(function (): void {
            // 先建立无作用域的完整结果供后续绕过检查。
            $this->query()->withCache('alias')->get();
            $calls = 0;
            foreach (['withCache', 'clearCache'] as $mode) {
                $q = $this->query();
                $q->withGlobalScope('only', static function ($builder) use (&$calls): void {
                    ++$calls;
                    $builder->where('id', 1);
                });
                // 分页总数必须受全局作用域约束。
                self::assertSame(1, $q->{$mode}('alias')->paginate(2)->total());
                $raw = $this->query();
                $raw->whereRaw('id = 2');
                // 原始条件应交给数据库，不能错误复放完整集合。
                self::assertCount(1, $raw->{$mode}('alias')->get());
            }
            self::assertSame(4, $calls);
            $this->db->flushQueryLog();
            // 绕过的刷新不得替换原名称下的三行结果。
            self::assertCount(3, $this->query()->withCache('alias')->get());
            // 确认旧结果来自命中，排除删除后重新查库。
            self::assertSame([], $this->db->getQueryLog());
        });
    }

    /**
     * 检查请求寿命、命名空间和容量边界。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：命中时传入的 3600 秒不能续期，越过原始一秒期限后名称应可改绑。
     */
    public function testRequestLimitsTtlAndScopeBoundaries(): void
    {
        $config = $this->container->get(ConfigInterface::class);
        RequestScope::run(function () use ($config): void {
            // 用短寿命名称建立可观察的过期边界。
            $this->query()->withCache('name', 1)->find(1);
            // 命中时传入长寿命，检查是否意外延长原截止时间。
            $this->query()->withCache(ttl: 3600)->find(1);
            // 同一指纹改变寿命参数不应触发回源。
            self::assertCount(1, $this->db->getQueryLog());
            // 嵌套请求可以将相同名称用于另一主键。
            RequestScope::run(fn () => $this->query()->withCache('name')->find(2));
            // 独立请求不能直接使用外层副本。
            self::assertCount(2, $this->db->getQueryLog());
            // 命中时传入的 3600 秒不能续期，越过原始一秒期限后名称应可改绑。
            \Swoole\Coroutine::sleep(1.05);
            // 原期限过后允许在外层重新分配名称。
            $this->query()->withCache('name')->find(2);
            // 新主键需要一次独立的加载。
            self::assertCount(3, $this->db->getQueryLog());
            $config->set('model_cache.query.namespace', 'different');
            // 切换命名空间后相同别名应有独立归属。
            $this->query()->withCache('name')->find(1);
            // 命名空间变化必须阻止复用先前结果。
            self::assertCount(4, $this->db->getQueryLog());
            $config->set('model_cache.query.max_result_bytes', 1);
            // 尝试写入超过当前预算的集合。
            $this->query()->withCache('large')->get();
            // 再次读取以观察超限结果是否错误保留。
            $this->query()->withCache('large')->get();
            // 两次大结果都必须执行 SQL。
            self::assertCount(6, $this->db->getQueryLog());
        });
        // 请求结束后不应再能通过本地名称执行删除。
        self::assertFalse(TestEntity::forgetCache('name'));
    }

    /**
     * 无效参数必须在执行 SQL 前失败，内部水合入口也必须消费一次性选项。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：入口拒绝空白字符串；校验器还须拒绝未经过静态检查的整数元素。
     */
    public function testInvalidArgumentsAndDisarmedInternalReads(): void
    {
        RequestScope::run(function (): void {
            $q = $this->query();
            // 以同一构造器逐一验证选项、投影和删除目标的参数边界。
            foreach ([
                fn () => $q->withCache(ttl: 0)->first(),
                fn () => $q->clearCache('  ')->get(),
                // 入口拒绝空白字符串；校验器还须拒绝未经过静态检查的整数元素。
                fn () => $q->withCache(tags: [' '])->get(),
                fn () => QueryPlan::validateOptions(null, null, [1]),
                fn () => $q->forgetCache('first', [null]),
                // 完整分页的原生签名仍要求数组，不能跟随简单分页放宽。
                fn () => $q->forgetCache('paginate', [2, 'id', 'p', 1]),
                fn () => $q->forgetCache('delete'),
                fn () => TestEntity::forgetCache(),
            ] as $call) {
                try {
                    $call();
                    self::fail('Invalid input accepted');
                } catch (\InvalidArgumentException) {
                    // 参数无效应在任何 SQL 前失败，不能以绕过缓存为由执行查询。
                    self::assertSame([], $this->db->getQueryLog());
                }
            }
            // 非法调用结束后正常预热，排除遗留选项。
            $q->withCache()->get();
            // 内部取模型入口需要消费刷新选项且不得污染下一次读取。
            $q->clearCache()->getModels();
            $q->get();
            // 再次显式读取检查原快照仍能复用。
            $q->withCache()->get();
            // 分别核算冷读、内部入口和无选项读取。
            self::assertCount(3, $this->db->getQueryLog());
        });
    }

    /**
     * 验证按页隔离名称和标签并集失效。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：页码改变查询身份，分组则允许一次删除跨越多个页面。
     */
    public function testPageAliasesAndTagUnion(): void
    {
        // 页码改变查询身份，分组则允许一次删除跨越多个页面。
        RequestScope::run(function (): void {
            $page = function (int $number, string $key, array $tags, bool $refresh = false) {
                $q = $this->query();
                $q->orderBy('id');
                // 同一组名称和标签分别走刷新与普通读取，用于比较替换和追加语义。
                $refresh ? $q->clearCache($key, tags: $tags) : $q->withCache($key, tags: $tags);
                return $q->paginate(1, ['id'], 'p', $number);
            };
            $page(1, 'a', ['old']);
            $page(2, 'b', ['old']);
            $page(3, 'c', ['extra']);
            $page(1, 'a', ['new'], true);
            $this->db->flushQueryLog();
            // 第二页必须保留自己的页码，不能被第一页刷新影响。
            self::assertSame(2, $page(2, 'b', [])->currentPage());
            // 按两个分组的并集撤销关联页。
            self::assertTrue(TestEntity::forgetCache(tags: ['old', 'extra']));
            // 第一页面已切换分组，仍应返回原页码。
            self::assertSame(1, $page(1, 'a', [])->currentPage());
            // 未受影响的页面应同时复用计数和行集。
            self::assertSame([], $this->db->getQueryLog());
            $page(2, 'b', []);
            $page(3, 'c', []);
            // 按完整分页的计数与取行成本核算失效后的回源。
            self::assertCount(4, $this->db->getQueryLog());
        });
    }

    /**
     * 验证租户、连接和范围禁用时的隔离行为。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：在不同范围复用名称，若索引跨范围共享就会发生错误命中或冲突。
     */
    public function testTenantConnectionAndDisabledScopeIsolation(): void
    {
        // 在不同范围复用名称，若索引跨范围共享就会发生错误命中或冲突。
        $provider = $this->createMock(CacheScopeProvider::class);
        // 按读取顺序切换租户并最终拒绝共享，验证三种边界。
        $provider->method('scope')->willReturn('tenant1', 'tenant2', 'tenant1', 'tenant1', null, null);
        $this->container->set(CacheScopeProvider::class, $provider);
        $config = $this->container->get(ConfigInterface::class);
        $config->set('model_cache.scope_provider', CacheScopeProvider::class);
        // 让两个连接名指向同一物理连接，隔离名称本身的影响。
        $this->container->set(ConnectionResolverInterface::class, new ConnectionResolver(['default' => $this->db, 'second' => $this->db]));
        RequestScope::run(function (): void {
            // 在首个租户下建立名称归属。
            $this->query()->withCache('same')->find(1);
            // 另一租户可独立把同名别名用于不同主键。
            $this->query()->withCache('same')->find(2);
            // 恢复首个租户后应命中原绑定。
            self::assertSame(1, $this->query()->withCache('same')->find(1)->getKey());
            // 通过模型显式连接创建第二个逻辑查询范围。
            $second = (new TestEntity())->setConnection('second')->newQuery();
            self::assertInstanceOf(QueryCacheBuilder::class, $second);
            // 连接名不同即使同库也可复用相同名称。
            $second->withCache('same')->find(2);
            // 无法确定范围时不得猜测要删除的归属。
            self::assertFalse(TestEntity::forgetCache('same'));
            // 无安全范围的读取应直接执行原生查询。
            $this->query()->withCache('same')->find(1);
            // 用总查询次数区分安全命中与范围绕过。
            self::assertCount(4, $this->db->getQueryLog());
        });
    }

    /**
     * 检查类型转换、隐藏字段和自定义集合在复放时保持原生语义。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：选用超过无符号 64 位上限的数字串，暴露快照中间转换导致的精度损失。
     */
    public function testCastsHiddenFieldsAndLargeStringsMatchNative(): void
    {
        // 选用超过无符号 64 位上限的数字串，暴露快照中间转换导致的精度损失。
        $this->db->statement('ALTER TABLE mc_entities ADD COLUMN payload TEXT');
        $this->db->statement('ALTER TABLE mc_entities ADD COLUMN stamp TEXT');
        $this->db->update('UPDATE mc_entities SET payload = ?, stamp = ? WHERE id = 1', ['{"value":"18446744073709551616"}', '2026-12-30 12:34:56']);
        $entity = new /**
             * 组合 JSON、日期、隐藏字段与自定义集合，验证冷热水合一致。
             * @prompt 同时验证返回值、事件序列与执行成本，防止伪命中。
             */
            class extends TestEntity {
            protected array $casts = ['payload' => 'array', 'stamp' => 'datetime'];
            protected array $hidden = ['stamp'];

            /**
             * 通过访问器观察 JSON 转换后的原值。
             * @return string 未截断的数字串
             * @prompt 组合 JSON、日期、隐藏字段与自定义集合，验证冷热水合一致。
             */
            public function getLabelAttribute(): string
            {
                return $this->getAttribute('payload')['value'];
            }

            /**
             * 用可辨识的集合检查复放是否经过模型工厂。
             * @param array<array-key,static> $models 已水合的模型
             * @return ProbeCollection<static> 测试模型指定的集合
             * @prompt 组合 JSON、日期、隐藏字段与自定义集合，验证冷热水合一致。
             */
            public function newCollection(array $models = [])
            {
                return new ProbeCollection($models);
            }
        };
        RequestScope::run(function () use ($entity): void {
            $q = $entity->newQuery();
            self::assertInstanceOf(QueryCacheBuilder::class, $q);
            $q->where('id', 1);
            $native = $q->get();
            // 先捕获含转换字段的原始行。
            $q->withCache()->get();
            $this->db->flushQueryLog();
            // 在相同构造器上复放以验证水合状态重建。
            $hot = $q->withCache()->get();
            self::assertInstanceOf(ProbeCollection::class, $hot);
            // 核对转换后的整体模型输出与原生一致。
            self::assertSame($native->toArray(), $hot->toArray());
            // 隐藏字段仍不得出现在外部序列化结果中。
            self::assertArrayNotHasKey('stamp', $hot->first()->toArray());
            // 超过整数范围的数字文本必须逐位保留。
            self::assertSame('18446744073709551616', $hot->first()->getAttribute('label'));
            // 日期转换结果应等价，允许重新创建对象。
            self::assertEquals($native->first()->getAttribute('stamp'), $hot->first()->getAttribute('stamp'));
            // 复放后的原始属性应同步，避免被判为待保存。
            self::assertFalse($hot->first()->isDirty());
            // 转换与隐藏逻辑必须在不重新取行的情况下成立。
            self::assertSame([], $this->db->getQueryLog());
        });
    }

    /**
     * 验证等待超时和刷新失败各自影响的请求状态。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：超时只结束等待者；显式刷新已清除的旧条目则不能在异常后重新出现。
     */
    public function testTimeoutDoesNotCancelOwnerAndFailedRefreshCannotRestoreOldValue(): void
    {
        // 超时只结束等待者；显式刷新已清除的旧条目则不能在异常后重新出现。
        RequestScope::run(function (): void {
            $ready = $this->pause = new Channel(1);
            $resume = $this->resume = new Channel(1);
            // 启动持有者并在水合回调内保持占位。
            $owner = RequestScope::spawn(fn () => $this->query()->withCache()->first());
            // 确认等待者面对的是真正在途的加载。
            self::assertTrue($ready->pop(1));
            $this->pause = null;
            try {
                // 让第二个读者触发等待期限。
                $this->query()->withCache()->first();
                self::fail('Waiting should time out');
            } catch (RuntimeException $e) {
                // 等待超时应能与加载者失败区分，退出时仍需放行原任务。
                self::assertStringContainsString('Timed out', $e->getMessage());
            } finally {
                $resume->push(true);
            }
            $owner->await();
            // 超时读者离开后再次检查持有者发布的结果。
            $this->query()->withCache()->first();
            // 等待失败不应取消持有者或制造额外回源。
            self::assertCount(1, $this->db->getQueryLog());
            $this->marker = 'throw';
            try {
                // 刷新时注入监听器异常，检查失败后的清理。
                $this->query()->clearCache()->first();
                self::fail('Listener should fail');
            } catch (RuntimeException $e) {
                // 核对水合监听器的原异常，再重试检查失败快照没有残留。
                self::assertSame('listener', $e->getMessage());
            }
            $this->marker = 'retry';
            // 撤销故障后重新读取，不能复放未完成的水合结果。
            $this->query()->withCache()->first();
            // 核对原加载、失败刷新和恢复读取各执行一次。
            self::assertCount(3, $this->db->getQueryLog());
        }, timeout: 0.05);
    }

    /**
     * 直接配对捕获与复放，隔离指纹算法对水合验证的影响。
     * @param string $method 原生读取入口
     * @param list<mixed> $args 原始位置参数
     * @param list<int> $ids 含分页探测行的事件主键
     * @return void
     * @throws ReflectionException 无法访问测试所需的框架成员
     * @throws Throwable 加载回调的未捕获异常向测试传播
     * @prompt 复核用例时注意：固定返回顺序，使事件差异只能来自复放过程。
     */
    #[DataProvider('reads')]
    public function testReplayMatchesNativeHydration(string $method, array $args, array $ids): void
    {
        // 固定返回顺序，使事件差异只能来自复放过程。
        $cold = new TerminalProbe(ProbeEntity::query());
        $cold->builder->orderBy('id');
        // 用空探针记录终结方法实际走过的底层路径。
        $result = $cold->arm()->run($method, $args);
        self::assertSame($ids, $this->events);
        // 以完整分页的两条 SQL 为基准，其他入口不应产生额外计数查询。
        self::assertCount($method === 'paginate' ? 2 : 1, $this->db->getQueryLog());
        foreach ($cold->snapshot['rows'] as $row) {
            // 单列投影没有事件使用的 name，不能为了验证事件而向原始行补列。
            if (($args[1] ?? null) === 'id') {
                // 核对完整键列表，确保探测行也只保留所选主键。
                self::assertSame(['id'], array_keys($row));
                continue;
            }
            self::assertStringNotContainsString(':', $row['name']);
        }
        $this->marker = 'hot';
        $this->events = [];
        $native = TestEntity::query();
        $native->orderBy('id');
        $expected = $native->{$method}(...$args);
        self::assertSame($ids, $this->events);
        $this->db->flushQueryLog();
        $this->events = [];
        // 新建探针，排除原构造器的内存状态干扰。
        $hot = new TerminalProbe(ProbeEntity::query());
        $hot->builder->orderBy('id');
        // 只提供冷读捕获的快照重演相同调用。
        $actual = $hot->arm($cold->snapshot)->run($method, $args);
        // 复放不应再次发送取行或计数 SQL。
        self::assertSame([], $this->db->getQueryLog());
        self::assertSame($ids, $this->events);
        self::assertNotSame($result, $actual);
        // 原生与探针复放必须产生相同公开数据。
        self::assertSame($expected->toArray(), $actual->toArray());
        // 检查复放没有改变终结操作留下的 SQL 约束。
        self::assertSame($native->toSql(), $hot->builder->toSql());
        // 确认构造器仍保留相同顺序的绑定参数。
        self::assertSame($native->getBindings(), $hot->builder->getBindings());
        // 简单分页依赖探测行，既要保留下一页判断又不能把探测行暴露给用户。
        if ($method === 'simplePaginate') {
            // 简单分页需要借助探测行恢复下一页标记。
            self::assertSame($expected->hasMorePages(), $actual->hasMorePages());
            // 实际暴露的行数不能超过请求页大小。
            self::assertCount(min(count($ids), $args[0]), $actual->items());
        }
        // 把单模型临时包装为列表，统一验证每个水合对象，保留原返回类型供其他断言使用。
        foreach ($actual instanceof ProbeEntity ? [$actual] : $actual as $model) {
            // 水合后原始属性与当前字段应同步。
            self::assertSame($model->getAttributes(), $model->getOriginal());
            // 读取不能凭空产生待保存修改。
            self::assertFalse($model->isDirty());
        }
    }

    /**
     * 有作用域时分页统计与取行都应绕过捕获。
     * @return void
     * @throws ReflectionException 无法访问测试所需的框架成员
     * @throws Throwable 加载回调的未捕获异常向测试传播
     * @prompt 复核用例时注意：避免把作用域改写后的总数与未改写的行集拼成快照。
     */
    public function testScopedPaginationSkipsCapture(): void
    {
        // 避免把作用域改写后的总数与未改写的行集拼成快照。
        foreach (['paginate', 'simplePaginate'] as $method) {
            foreach ([0, 9] as $threshold) {
                $calls = 0;
                // 以可计数作用域观察分页何时追加筛选。
                $builder = ProbeEntity::query()->withGlobalScope('counted', static function ($query) use (&$calls, $threshold): void {
                    ++$calls;
                    $query->where('id', '>', $threshold);
                });
                $probe = new TerminalProbe($builder);
                // 传入空快照，验证作用域查询绕过探针并执行原生分页。
                $probe->arm([])->run($method, [2, ['*'], 'p', 1]);
                self::assertNull($probe->snapshot);
                // 只有完整分页且存在匹配行时才同时计数与取行，空表会跳过第二次访问。
                self::assertSame($method === 'paginate'
                    // 阈值过滤掉全部行时计数已足够，不再为取行应用第二次作用域。
                    && ! $threshold ? 2 : 1, $calls);
            }
        }
    }

    /**
     * 对照间接读取和回调入口的原生行为。
     * @return void
     * @throws ReflectionException 无法访问测试所需的框架成员
     * @throws Throwable 加载回调的未捕获异常向测试传播
     * @prompt 复核用例时注意：内部即使调用 first 或 get，也不能把外层操作识别为受支持的读取。
     */
    public function testIndirectReadsAndCallbacksBypassReplay(): void
    {
        // 内部即使调用 first 或 get，也不能把外层操作识别为受支持的读取。
        foreach (['value' => ['name'], 'count' => [], 'pluck' => ['id'], 'firstOrCreate' => [['id' => 1]],
            'findOrNew' => [9], 'findOr' => [9, static fn () => 'missing'], 'firstOr' => [static fn () => 'missing'],
            'chunk' => [2, static fn () => true]] as $method => $args) {
            // 逐个入口隔离探针，防止前一个方法留下捕获状态。
            $probe = new TerminalProbe(ProbeEntity::query());
            $probe->builder->orderBy('id');
            // 让 firstOr 确定查不到记录，才能验证回调是否按原生路径运行。
            if ($method === 'firstOr') {
                $probe->builder->where('id', 9);
            }
            // 即使预置空值，不支持的入口仍要按原生语义执行。
            $value = $probe->arm([])->run($method, $args);
            self::assertFalse($probe->pending);
            self::assertNull($probe->snapshot);
            // 找不到主键时应产生未持久化对象，不能把新实例当作已命中的实体。
            if ($method === 'findOrNew') {
                self::assertFalse($value->exists);
            } elseif (in_array($method, ['findOr', 'firstOr'], true)) {
                // 带回调的缺行入口应返回回调结果，不能被探针的空快照替代。
                self::assertSame('missing', $value);
            }
        }
        foreach ([0 => MultipleRecordsFoundException::class, 9 => ModelNotFoundException::class] as $id => $exception) {
            // 通过主键阈值分别制造零行和多行的唯一性错误。
            $probe = new TerminalProbe(ProbeEntity::query()->where('id', '>', $id));
            try {
                // 唯一性判断必须实际执行，不能由空快照决定异常。
                $probe->arm([])->run('sole');
                self::fail('Expected sole() to throw');
            } catch (MultipleRecordsFoundException|ModelNotFoundException $error) {
                // 区分唯一性失败和缺行，并验证抛错后探针已消费待用选项。
                self::assertInstanceOf($exception, $error);
                self::assertFalse($probe->pending);
            }
        }
    }

    /**
     * 迭代延迟结果不能消费创建流之后登记的策略。
     * @return void
     * @throws ReflectionException 无法访问测试所需的框架成员
     * @throws Throwable 加载回调的未捕获异常向测试传播
     * @prompt 复核用例时注意：分开创建流和真正执行 SQL，覆盖正常迭代及事件抛错两种退出路径。
     */
    public function testDeferredReadsDoNotConsumeNewOptions(): void
    {
        // 分开创建流和真正执行 SQL，覆盖正常迭代及事件抛错两种退出路径。
        foreach (['lazy', 'cursor'] as $method) {
            foreach (['hot', 'throw'] as $marker) {
                $this->db->flushQueryLog();
                // 为每种流式方法创建独立的调用记录。
                $probe = new TerminalProbe(ProbeEntity::query());
                $probe->builder->orderBy('id');
                // 保留返回的惰性对象，分开检查创建和迭代时机。
                $stream = $probe->arm([])->run($method);
                self::assertFalse($probe->pending);
                // 创建流时不能提前取行。
                self::assertSame([], $this->db->getQueryLog());
                $probe->arm(['rows' => []]);
                $this->marker = $marker;
                try {
                    foreach ($stream as $row) {
                        // 开始迭代后核对首行确实来自数据库。
                        self::assertSame(1, $row->getKey());
                        break;
                    }
                    self::assertSame('hot', $marker);
                } catch (RuntimeException $error) {
                    // 仅故障标记允许触发监听器异常，正常复放失败不能被这个分支掩盖。
                    self::assertSame('throw', $marker);
                    // 只接受监听器故障，避免把其他异常误认为注入成功。
                    self::assertSame('listener', $error->getMessage());
                }
                self::assertTrue($probe->pending);
                // 检查失败后同一探针不再复用上次的临时结果。
                self::assertCount(0, $probe->run('get'));
                unset($stream);
            }
        }
    }

    /**
     * 检查异常退出与克隆后的探针状态。
     * @return void
     * @throws ReflectionException 无法访问测试所需的框架成员
     * @throws Throwable 加载回调的未捕获异常向测试传播
     * @prompt 复核用例时注意：克隆后的查询应独立消费策略，失败路径也不能留下可复放的半成品。
     */
    public function testFailureAndCloneIsolation(): void
    {
        // 克隆后的查询应独立消费策略，失败路径也不能留下可复放的半成品。
        $probe = (new TerminalProbe(ProbeEntity::query()))->arm();
        $copy = clone $probe;
        $this->marker = 'throw';
        try {
            $copy->run('get');
            self::fail('Expected listener failure');
        } catch (RuntimeException $error) {
            // 校验克隆对象上的监听器失败，再检查底层查询未残留临时复放状态。
            self::assertSame('listener', $error->getMessage());
        }
        $query = $copy->builder->getQuery();
        self::assertInstanceOf(QueryProbe::class, $query);
        self::assertNull($query->capture);
        self::assertNull($copy->snapshot);
        self::assertFalse($copy->pending);
        self::assertTrue($probe->pending);
        $this->marker = 'hot';
        // 恢复后应能重新读取完整数据集。
        self::assertCount(3, $probe->run('get'));
    }

    /**
     * 保留批量写入的主键探测和失效路径。
     * @return void
     * @throws ReflectionException 无法访问测试所需的框架成员
     * @throws Throwable 加载回调的未捕获异常向测试传播
     * @prompt 复核用例时注意：写入之前的主键读取必须使用数据库中的实际目标集合。
     */
    public function testBatchWriteStillProbesAndInvalidatesPrimaryKeys(): void
    {
        // 写入之前的主键读取必须使用数据库中的实际目标集合。
        $manager = $this->createMock(Manager::class);
        // 约束写入只清理实际受影响的模型和主键一次。
        $manager->expects(self::once())->method('destroy')->with([1], ProbeEntity::class)->willReturn(true);
        $this->container->set(Manager::class, $manager);
        foreach ([false, true] as $batch) {
            $this->db->flushQueryLog();
            // 相同筛选分别运行普通与增强写构造器。
            $probe = new TerminalProbe(ProbeEntity::query($batch)->where('id', 1));
            // 预置空读取结果不能影响真实更新的受影响行数。
            self::assertSame(1, $probe->arm(['rows' => []])->run('update', [['name' => 'new']]));
            // 批量写先探测主键再执行写入，普通写只应产生一条 SQL。
            self::assertCount($batch ? 2 : 1, $this->db->getQueryLog());
            self::assertNull($probe->snapshot);
        }
    }

    /**
     * 记录框架嵌套读取路径，供版本升级时核验。
     * @return void
     * @throws ReflectionException 无法访问测试所需的框架成员
     * @throws Throwable 加载回调的未捕获异常向测试传播
     * @prompt 复核用例时注意：find 和 value 共用内部读取路径，只有最外层入口能确定是否允许缓存。
     */
    public function testNativeCallPaths(): void
    {
        // find 和 value 共用内部读取路径，只有最外层入口能确定是否允许缓存。
        foreach ([
            ['find', [1], ['find', 'first', 'get', 'getModels']],
            ['value', ['name'], ['value', 'first', 'get', 'getModels']],
            ['paginate', [2, ['*'], 'p', 1], ['paginate', 'get', 'getModels']],
        ] as [$method, $args, $path]) {
            // 重新创建底层调用记录，避免上一种入口影响路径断言。
            $probe = new TerminalProbe(ProbeEntity::query());
            // 通过真实终结操作触发原生方法转发。
            $probe->arm()->run($method, $args);
            $query = $probe->builder->getQuery();
            self::assertInstanceOf(QueryProbe::class, $query);
            // 取最后一次取行栈，核对入口到数据库的分派链。
            self::assertSame($path, end($query->calls));
        }
    }

    /**
     * 总数为零时仅复放统计结果。
     * @return void
     * @throws ReflectionException 无法访问测试所需的框架成员
     * @throws Throwable 加载回调的未捕获异常向测试传播
     * @prompt 复核用例时注意：这里没有取行 SQL，因此快照应缺少 rows 字段，而非保存一次空取行。
     */
    public function testEmptyPageReplaysCountWithoutFetchingRows(): void
    {
        // 这里没有取行 SQL，因此快照应缺少 rows 字段，而非保存一次空取行。
        $probe = new TerminalProbe(ProbeEntity::query()->where('id', 99));
        $args = [2, ['*'], 'p', 1];
        // 用无匹配行的分页条件捕获零总数。
        $probe->arm()->run('paginate', $args);
        self::assertSame(['total' => 0], $probe->snapshot);
        // 零总数只需计数，无需额外取行。
        self::assertCount(1, $this->db->getQueryLog());
        $this->db->flushQueryLog();
        // 以仅含总数的快照验证空页复放。
        $page = $probe->arm($probe->snapshot)->run('paginate', $args);
        // 零是有效总数，不能当作未捕获。
        self::assertSame(0, $page->total());
        // 零总数对应空项目列表。
        self::assertSame([], $page->items());
        // 命中空页也不得重新执行计数。
        self::assertSame([], $this->db->getQueryLog());
    }

    /**
     * 核验不安全查询与本地宏的绕过行为。
     * @return void
     * @throws Exception 测试数据库无法切换事务状态
     * @throws ReflectionException 无法访问测试所需的框架成员
     * @throws Throwable 加载回调的未捕获异常向测试传播
     * @prompt 复核用例时注意：宏可以发起新的模型读取，不能把外层待用快照传入宏内部。
     */
    public function testUnsafeReadsAndLocalMacroDoNotReplay(): void
    {
        // 宏可以发起新的模型读取，不能把外层待用快照传入宏内部。
        foreach (['transaction', 'write', 'group', 'macro'] as $case) {
            // 为每个自定义入口准备全新探针。
            $probe = new TerminalProbe(ProbeEntity::query());
            $builder = $probe->builder;
            $method = 'get';
            switch ($case) {
                // 未提交数据只对当前连接可见，共享快照可能绕过事务视图。
                case 'transaction':
                    $this->db->beginTransaction();
                    break;
                // 强制主库读取表达了即时可见性要求，不能用之前的结果代答。
                case 'write':
                    $builder->useWritePdo();
                    break;
                // 分组改变行的含义，原型没有证明这类结果能按普通实体安全复放。
                case 'group':
                    $builder->groupBy('id');
                    break;
                // 宏内部再次调用 get，验证外层策略不会被内部读取误用。
                case 'macro':
                    $method = 'probeRead';
                    // 注册局部宏，让自定义方法转入真实集合查询。
                    $builder->macro($method, fn ($query) => $query->get());
                    break;
            }
            try {
                // 自定义分派应忽略预设空行并返回原生集合。
                self::assertCount(3, $probe->arm(['rows' => []])->run($method));
                self::assertNull($probe->snapshot);
                self::assertFalse($probe->pending);
            } finally {
                // 仅事务用例开启了连接级状态，即使断言失败也必须恢复后续用例的读取环境。
                if ($case === 'transaction') {
                    $this->db->rollBack();
                }
            }
        }
    }

    /**
     * 选择使用单槽探针的链式查询。
     * @param bool $batch 是否走批量写入口
     * @return ChainProbe|BatchProbe 可观察选项消费的构造器
     * @throws Throwable 模型启动或探针工厂初始化失败
     * @prompt 同时验证返回值、事件序列与执行成本，防止伪命中。
     */
    private function chain(bool $batch = false): ChainProbe|BatchProbe
    {
        $builder = ChainEntity::query($batch);
        // 按是否启用批量写核对实际构造器，防止两个测试分支落到同一个探针。
        self::assertInstanceOf($batch ? BatchProbe::class : ChainProbe::class, $builder);
        return $builder;
    }

    /**
     * 检查克隆后策略独立，嵌套终结方法不会重复消费。
     * @param string $method 外层终结方法
     * @param list<mixed> $args 调用参数
     * @param list<int> $ids 预期水合顺序
     * @return void
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 复核用例时注意：仅在副本上换成刷新策略，原构造器必须继续保留 old。
     */
    #[DataProvider('reads')]
    public function testChainConsumesOnlyOuterTerminal(string $method, array $args, array $ids): void
    {
        // 仅在副本上换成刷新策略，原构造器必须继续保留 old。
        $base = $this->chain();
        // 在追加排序前设置所有选项，检查克隆能否独立覆盖。
        $base->withCache('old', 20, true, ['old'])->orderBy('id');
        $cold = clone $base;
        $cold->clearCache(tags: ['new']);
        // 匿名覆盖应清掉克隆继承的旧名称。
        self::assertNull($cold->pendingOptions()['key']);
        // 克隆修改不得反向改变原构造器选项。
        self::assertSame('old', $base->pendingOptions()['key']);
        self::assertSame(0, $cold->clears);
        $result = $cold->{$method}(...$args);
        self::assertSame(1, $cold->clears);
        self::assertSame(1, $cold->loads);
        // 终结方法应一次性消费克隆上的全部选项。
        self::assertNull($cold->pendingOptions());
        self::assertSame($ids, $this->events);
        $base->slot = $cold->slot;
        $this->db->flushQueryLog();
        $this->events = [];
        $hot = $base->{$method}(...$args);
        // 以公开结果对照独立构造器的复放一致性。
        self::assertSame($result->toArray(), $hot->toArray());
        self::assertSame($ids, $this->events);
        // 等价克隆之间可以共享结果，无需重复查询。
        self::assertSame([], $this->db->getQueryLog());
        // 原构造器自己的选项也只能被消费一次。
        self::assertNull($base->pendingOptions());
        $base->get();
        // 不再显式启用时应恢复正常查库。
        self::assertCount(1, $this->db->getQueryLog());
    }

    /**
     * 验证每次分页只调用一次页码解析器。
     * @return void
     * @throws ReflectionException 无法访问测试所需的框架成员
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 复核用例时注意：解析器可能有副作用，重复调用会让实际读取页偏离首次解析的页码。
     */
    public function testChainResolvesPaginationOncePerInvocation(): void
    {
        // 解析器可能有副作用，重复调用会让实际读取页偏离首次解析的页码。
        $page = new ReflectionProperty(Paginator::class, 'currentPageResolver');
        $path = new ReflectionProperty(Paginator::class, 'currentPathResolver');
        $oldPage = $page->getValue();
        $oldPath = $path->getValue();
        $pages = $paths = 0;
        Paginator::currentPageResolver(static function () use (&$pages): int {
            ++$pages;
            return 1;
        });
        Paginator::currentPathResolver(static function () use (&$paths): string {
            return '/page/' . ++$paths;
        });
        try {
            foreach (['paginate', 'simplePaginate'] as $method) {
                $builder = $this->chain();
                // 预热当前分页内容，下一轮只改变路径解析环境。
                $builder->withCache()->{$method}(2);
                $this->db->flushQueryLog();
                // 再次构造分页器时应从快照恢复相同行数据。
                $result = $builder->withCache()->{$method}(2);
                // 链接应使用当前请求解析出的路径，不能缓存旧 URL。
                self::assertSame('/page/' . $paths . '?page=1', $result->url(1));
                // 重新生成链接无需重复读取数据。
                self::assertSame([], $this->db->getQueryLog());
            }
            self::assertSame([4, 4], [$pages, $paths]);
        } finally {
            $page->setValue(null, $oldPage);
            $path->setValue(null, $oldPath);
        }
    }

    /**
     * 对照读穿和刷新对不支持终结方法的处理。
     * @return void
     * @throws QueryException 原生标量或分批读取失败
     * @throws Throwable 探针工厂、模型水合或终结回调失败
     * @prompt 复核用例时注意：即使底层通过模型读取实现标量或分块操作，也不得读取或清空探针槽。
     */
    public function testChainBypassesNestedAndScalarTerminals(): void
    {
        // 即使底层通过模型读取实现标量或分块操作，也不得读取或清空探针槽。
        foreach (['withCache', 'clearCache'] as $mode) {
            foreach ([
                'count' => [], 'sum' => ['id'], 'avg' => ['id'], 'min' => ['id'], 'max' => ['id'],
                'exists' => [], 'doesntExist' => [], 'value' => ['name'], 'valueOrFail' => ['name'],
                'pluck' => ['id'], 'firstOrNew' => [['id' => 1]], 'firstOrCreate' => [['id' => 1]],
                'findOr' => [9, static fn () => null], 'findOrNew' => [9], 'firstOr' => [], 'sole' => [],
                'chunk' => [2, static fn () => true], 'chunkById' => [2, static fn () => true],
                'cursorPaginate' => [2],
            ] as $method => $args) {
                $builder = $this->chain();
                // 固定筛选与顺序，让不同终结入口可以共享对照条件。
                $builder->where('id', 1)->orderBy('id');
                $builder->slot = ['rows' => []];
                $this->db->flushQueryLog();
                // 从两种选项入口进入待验证的非缓存终结方法。
                $builder->{$mode}()->{$method}(...$args);
                // 实际 SQL 证明入口没有被复放路径短路。
                self::assertNotEmpty($this->db->getQueryLog(), $method);
                // 无论入口如何返回都要清除一次性配置。
                self::assertNull($builder->pendingOptions(), $method);
                self::assertSame(0, $builder->clears, $method);
                self::assertSame(['rows' => []], $builder->slot, $method);
            }
        }
    }

    /**
     * 不支持的查询结构必须完整交还 ORM。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @prompt 复核用例时注意：同时检查读取与刷新，防止只绕过复放却清除了已有结果。
     */
    public function testChainBypassesUnsupportedQueryShapes(): void
    {
        // 同时检查读取与刷新，防止只绕过复放却清除了已有结果。
        foreach (['withCache', 'clearCache'] as $mode) {
            // 逐项构造无法安全复放的查询形态，分别验证绕过。
            foreach ([
                static fn ($q) => $q->whereRaw('id > 0'),
                static fn ($q) => $q->selectRaw('id, CURRENT_TIMESTAMP as stamp'),
                static fn ($q) => $q->orderByRaw('random()'),
                static fn ($q) => $q->groupBy('id')->having('id', '>', 0),
                static fn ($q) => $q->whereIn('id', ProbeEntity::query()->select('id')),
                static fn ($q) => $q->withCount('related'),
                static fn ($q) => $q->join('mc_entities as m', 'm.id', '=', 'mc_entities.id'),
                static fn ($q) => $q->useWritePdo(),
                static fn ($q) => $q->withGlobalScope('all', static fn ($b) => $b->where('id', '>', 0)),
            ] as $configure) {
                $builder = $this->chain();
                $configure($builder);
                $builder->slot = ['rows' => []];
                $this->db->flushQueryLog();
                // 保留原生结果规模，避免绕过时丢失模型。
                self::assertCount(3, $builder->{$mode}()->get());
                // 每个绕过操作只允许一次真实读取。
                self::assertCount(1, $this->db->getQueryLog());
                self::assertSame(0, $builder->clears);
                // 绕过结束后不能把模式带到下一条查询。
                self::assertNull($builder->pendingOptions());
            }
        }
    }

    /**
     * 检查游标和惰性分块与后续链式选项隔离。
     * @return void
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 复核用例时注意：创建流时应消费刷新选项，真正迭代时不能再修改原构造器的选项。
     */
    public function testChainDeferredOptionsAreIsolated(): void
    {
        // 创建流时应消费刷新选项，真正迭代时不能再修改原构造器的选项。
        foreach (['cursor', 'lazy', 'lazyById', 'lazyByIdDesc'] as $method) {
            foreach (['hot', 'throw'] as $marker) {
                $builder = $this->chain();
                $builder->slot = ['rows' => []];
                $this->db->flushQueryLog();
                // 把刷新选项交给惰性入口，观察消费时机。
                $stream = $builder->clearCache()->{$method}();
                // 返回迭代器时选项就应清空，不能推迟到首次迭代。
                self::assertNull($builder->pendingOptions());
                // 尚未消费的惰性对象不应触发 SQL。
                self::assertSame([], $this->db->getQueryLog());
                $builder->withCache('next');
                $this->marker = $marker;
                try {
                    foreach ($stream as $row) {
                        // 启动旧流后检查新设置的名称未被占用。
                        self::assertSame('next', $builder->pendingKey());
                        self::assertInstanceOf(ChainEntity::class, $row);
                        break;
                    }
                    self::assertSame('hot', $marker);
                } catch (RuntimeException $error) {
                    // 故障注入时核对监听器标记与异常消息，排除其他运行错误造成的假阳性。
                    self::assertSame('listener', $error->getMessage());
                    self::assertSame('throw', $marker);
                }
                unset($stream);
                // 继续消费旧流不能清除下一次读取的选项。
                self::assertSame('next', $builder->pendingKey());
                // 验证后续查询仍按自身条件返回空集合。
                self::assertCount(0, $builder->get());
                self::assertSame(0, $builder->clears);
            }
        }
    }

    /**
     * 在水合过程中取消加载者，检查未完成结果不可见。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @prompt 复核用例时注意：SQL 已返回也不代表水合结束，发布前仍需检查请求是否有效。
     */
    public function testCancelledHydrationCannotPublish(): void
    {
        // SQL 已返回也不代表水合结束，发布前仍需检查请求是否有效。
        RequestScope::run(function (): void {
            $ready = $this->pause = new Channel(1);
            $builder = $this->chain();
            // 在独立任务中启动可被取消的查询。
            $task = RequestScope::spawn(static fn () => $builder->withCache()->first());
            // 等实际开始水合后再取消，确保覆盖异常退出。
            self::assertTrue($ready->pop(2));
            $this->pause = null;
            $task->cancel();
            try {
                $task->await();
                self::fail('Cancelled query published');
            } catch (RuntimeException $error) {
                // 只接受任务取消导致的退出，随后验证单槽中未保留取消前捕获的行。
                self::assertStringContainsString('cancelled', $error->getMessage());
            }
            self::assertNull($builder->slot);
            // 任务中断不能遗留等待消费的查询选项。
            self::assertNull($builder->pendingOptions());
            // 重新使用同一构造器验证取消后的可恢复性。
            $builder->withCache()->first();
            self::assertSame(2, $builder->loads);
        });
    }

    /**
     * 确认批量写在内部查询主键前消费策略。
     * @return void
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 复核用例时注意：内部探测会克隆构造器，若清理过晚，克隆会继承刷新选项。
     */
    public function testBatchChainDisarmsBeforePrimaryKeyProbe(): void
    {
        // 内部探测会克隆构造器，若清理过晚，克隆会继承刷新选项。
        $manager = $this->createMock(Manager::class);
        // 约束两次增强写都对同一主键发出清理请求。
        $manager->expects(self::exactly(2))->method('destroy')->with([1], ChainEntity::class)->willReturn(true);
        $this->container->set(Manager::class, $manager);
        foreach (['update' => [['name' => 'changed']], 'delete' => []] as $method => $args) {
            $builder = $this->chain(true);
            $builder->where('id', 1);
            $builder->slot = ['rows' => []];
            // 读取选项不得改变写操作的实际受影响行数。
            self::assertSame(1, $builder->withCache()->{$method}(...$args));
            // 写操作也必须消费尚未使用的读取设置。
            self::assertNull($builder->pendingOptions());
            self::assertSame(['rows' => []], $builder->slot);
        }
    }

    /**
     * 保留宏分派、自定义底层查询与模型构造器的覆写行为。
     * @return void
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @throws ReflectionException 无法访问测试所需的框架成员
     * @prompt 复核用例时注意：预填空行集；宏内部若误命中，便无法得到真实的首行模型。
     */
    public function testMacroDispatchAndCustomQueryBuilder(): void
    {
        // 预填空行集；宏内部若误命中，便无法得到真实的首行模型。
        $builder = $this->chain();
        // 用局部宏代理单行查询，覆盖动态方法分派。
        $builder->macro('probeRead', fn ($query) => $query->first());
        $builder->slot = ['rows' => []];
        // 显式进入动态调用入口后仍须返回正确模型类型。
        self::assertInstanceOf(ChainEntity::class, $builder->withCache()->__call('probeRead', []));
        // 宏执行后不得遗留外层选项。
        self::assertNull($builder->pendingOptions());
        // 替换底层构造器以验证自定义查询对象的兼容性。
        $builder->setQuery(TestEntity::query()->getQuery());
        // 替换后刷新应保留真实查询的完整集合。
        self::assertCount(3, $builder->clearCache()->get());
        self::assertSame(0, $builder->clears);
        // 底层查询变化不能妨碍选项清理。
        self::assertNull($builder->pendingOptions());

        // 用匿名构造器覆盖原生读取，验证扩展点不被探针截获。
        $custom = new /**
             * 强制仅查询主键，检查原型绕过自定义构造器。
             * @prompt 同时验证返回值、事件序列与执行成本，防止伪命中。
             */
            class (new QueryProbe($this->db)) extends \Hyperf\Database\Model\Builder {
            /**
             * 强制只读取主键，以便检测探针是否跳过了自定义实现。
             * @param array|string $columns 调用方投影，本夹具故意忽略
             * @return ModelCollection 仅含主键的模型集合
             * @prompt 强制仅查询主键，检查原型绕过自定义构造器。
             */
            public function get($columns = ['*'])
            {
                return parent::get(['id']);
            }
        };
        // 显式绑定模型，使自定义分派具备正确水合上下文。
        $custom->setModel(new ChainEntity());
        $probe = new TerminalProbe($custom);
        // 预置空结果应被自定义实现绕过。
        $models = $probe->arm(['rows' => []])->run('get');
        self::assertSame('custom_builder', $probe->bypass);
        // 仅返回主键的自定义投影不能被探针扩充。
        self::assertSame(['id' => 1], $models->first()->getAttributes());
    }

    /**
     * 模型刷新和关系懒加载各自发起独立查询。
     * @return void
     * @throws QueryCacheException 查询缓存配置或存储操作失败
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws QueryException 执行测试查询失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 复核用例时注意：从已读取的模型继续访问数据库，检查原查询的策略没有附着到模型上。
     */
    public function testModelRefreshAndLazyRelationUseIndependentQueries(): void
    {
        // 从已读取的模型继续访问数据库，检查原查询的策略没有附着到模型上。
        $manager = $this->createMock(Manager::class);
        // 锁定模型刷新过程预期的两次主键失效，防止重复清理。
        $manager->expects(self::exactly(2))->method('destroy')->with([1], ChainEntity::class)->willReturn(true);
        $this->container->set(Manager::class, $manager);
        $builder = $this->chain();
        // 通过必需读取建立后续刷新的原始模型。
        $model = $builder->withCache()->findOrFail(1);
        $snapshot = $builder->slot;
        $this->db->flushQueryLog();
        $this->marker = 'new';
        // 新建实例应执行当前水合逻辑，不能复用旧属性。
        self::assertSame('a:new', $model->fresh()->getAttribute('name'));
        // 原地刷新同样要重新执行最新的事件处理。
        self::assertSame('a:new', $model->refresh()->getAttribute('name'));
        // 关联刷新后仍需匹配正确主键。
        self::assertSame(1, $model->getAttribute('related')->getKey());
        // 用真实读取次数识别内部操作误命中查询快照。
        self::assertCount(3, $this->db->getQueryLog());
        self::assertSame($snapshot, $builder->slot);
    }

    /**
     * 写入终结读取策略，保留手动管理的查询槽。
     * @return void
     * @throws Exception 测试数据库无法切换事务状态
     * @throws Throwable 探针初始化或模型写入事件失败
     * @prompt 复核用例时注意：同时覆盖直接写入与先读后写，后者的内部读取也不能触发刷新。
     */
    public function testWritesConsumeOptionsAndLeaveSlotAlone(): void
    {
        // 同时覆盖直接写入与先读后写，后者的内部读取也不能触发刷新。
        foreach (['withCache', 'clearCache'] as $mode) {
            foreach ([
                'insert' => [['id' => 4, 'name' => 'test']],
                'update' => [['name' => 'test']],
                'increment' => ['id', 10],
                'updateOrCreate' => [['id' => 2], ['name' => 'updated']],
                'delete' => [],
            ] as $method => $arguments) {
                $builder = $this->chain();
                $builder->where('id', 2);
                $builder->slot = ['rows' => []];
                $this->db->beginTransaction();
                try {
                    // 按原生参数触发透传操作，覆盖普通及刷新两种模式。
                    $builder->{$mode}()->{$method}(...$arguments);
                    // 透传调用结束后不应影响下一次模型读取。
                    self::assertNull($builder->pendingOptions(), $method);
                    self::assertSame(0, $builder->clears);
                    self::assertSame(['rows' => []], $builder->slot);
                } finally {
                    $this->db->rollBack();
                }
            }
        }
    }

    /**
     * 验证预加载、表达式和事务下两种策略均绕过缓存。
     * @return void
     * @throws Exception 测试数据库无法切换事务状态
     * @throws Throwable 探针初始化、关系装配或水合事件失败
     * @prompt 复核用例时注意：关系装配和事务可见性需要由本次 ORM 调用决定，不能沿用预置行集。
     */
    public function testEagerLoadsExpressionsAndTransactionsBypassBothModes(): void
    {
        // 关系装配和事务可见性需要由本次 ORM 调用决定，不能沿用预置行集。
        foreach (['withCache', 'clearCache'] as $mode) {
            $builder = $this->chain();
            $builder->slot = ['rows' => []];
            // 用表达式投影制造计算列，要求交给数据库执行。
            $rows = $builder->{$mode}()->get([new Expression('id + 1 as next_id')]);
            self::assertCount(3, $rows);
            $this->db->beginTransaction();
            try {
                // 随后普通集合仍要返回完整模型。
                self::assertCount(3, $builder->{$mode}()->get());
            } finally {
                $this->db->rollBack();
            }
            // 在设置缓存模式前声明关联，验证预加载路径未被替换。
            $model = $builder->with('related')->{$mode}()->first();
            // 先检查关联已经装载，排除访问时懒加载造成的假通过。
            self::assertTrue($model->relationLoaded('related'));
            // 再核对预加载对象是否属于当前父记录。
            self::assertSame(1, $model->getRelation('related')->getKey());
            self::assertSame(0, $builder->clears);
            self::assertSame(['rows' => []], $builder->slot);
        }
    }
}
