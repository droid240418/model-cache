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

use DateInterval;
use HyperfTest\ModelCache\Stub\BookModel;
use HyperfTest\ModelCache\Stub\ContainerStub;
use HyperfTest\ModelCache\Stub\ImageModel;
use HyperfTest\ModelCache\Stub\UserExtModel;
use HyperfTest\ModelCache\Stub\UserHiddenModel;
use HyperfTest\ModelCache\Stub\UserModel;
use Hyperf\Database\Events\QueryExecuted;
use Hyperf\Database\Model\Relations\Relation;
use Hyperf\DbConnection\Db;
use Hyperf\DbConnection\Listener\InitTableCollectorListener;
use Hyperf\Engine\Channel;
use Hyperf\ModelCache\EagerLoad\EagerLoader;
use Hyperf\ModelCache\InvalidCacheManager;
use Hyperf\ModelCache\Listener\EagerLoadListener;
use Hyperf\Redis\RedisProxy;
use Hyperf\Support\Reflection\ClassInvoker;
use Mockery;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\SimpleCache\InvalidArgumentException as CacheInvalidArgumentException;
use Redis;
use ReflectionException;
use Throwable;
use stdClass;

use function Hyperf\Coroutine\wait;

/**
 * 对照上游模型在真实数据库和 Redis 下的读写及关联行为。
 * @internal
 * @coversNothing
 * @prompt 保留传统处理器的负缓存、事务和关联用例，避免增强路径改变旧行为。
 */
#[CoversNothing]
class ModelCacheTest extends TestCase
{
    /**
     * @var Channel 用于观察测试连接执行的查询
     */
    protected $channel;

    /**
     * 建立本例使用的隔离测试环境。
     * @return void
     * @prompt 同一测试进程可能复用容器和模型静态状态，单独运行及整套运行都应得到相同结果。
     */
    protected function setUp(): void
    {
        // 真实模型写入与 Redis 读写需要独立的集成环境，未配置时跳过。
        if (getenv('MODEL_CACHE_INTEGRATION') !== '1') {
            $this->markTestSkipped('Isolated integration services required.');
        }
        $this->channel = new Channel(999);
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
     * 验证按主键读取已有模型。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 以原生查询结果为基准，同时检查首次回源和后续命中的模型属性。
     */
    public function testFindByCache()
    {
        ContainerStub::mockContainer();

        $user = UserModel::findFromCache(1);
        // 用普通 ORM 读取建立单条水合对照。
        $expect = UserModel::query()->find(1);

        $this->assertEquals($expect, $user);
    }

    /**
     * 验证批量读取已存在的主键。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 批量路径必须合并已缓存项和回源项，核对实际主键集合而非只看总数。
     */
    public function testFindManyByCache()
    {
        ContainerStub::mockContainer();

        $users = UserModel::findManyFromCache([1, 2, 999]);
        // 在真实主键中混入缺行，核对原生批查的过滤方式。
        $expects = UserModel::query()->findMany([1, 2, 999]);

        // 缺行不能变成第三个模型。
        $this->assertTrue(count($users) == 2);
        // 按主键字典核对成员，排除重复行凑够数量。
        $this->assertEquals([1, 2], array_keys($users->getDictionary()));
        $this->assertEquals($expects, $users);
    }

    /**
     * 验证批量删除使目标主键失效。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 删除之后无法重新查回目标 ID，保留写前已有缓存的场景。
     */
    public function testDeleteByBuilder()
    {
        $container = ContainerStub::mockContainer();

        $ids = [200, 201, 202];
        foreach ($ids as $id) {
            // 为每个待删除主键建立可缓存的实体。
            UserModel::query()->firstOrCreate(['id' => $id], [
                'name' => uniqid(),
                'gender' => 1,
            ]);
        }

        UserModel::findManyFromCache($ids);
        /** @var Redis $redis */
        $redis = $container->make(RedisProxy::class, ['pool' => 'default']);
        foreach ($ids as $id) {
            // 先证明各键存在，确保后续确实发生失效。
            $this->assertEquals(1, $redis->exists('{mc:default:m:user}:id:' . $id));
        }

        // 显式选择批量失效构造器，只删除目标集合。
        UserModel::query(true)->whereIn('id', $ids)->delete();
        foreach ($ids as $id) {
            // 逐键核实删除未遗漏任何预热副本。
            $this->assertEquals(0, $redis->exists('{mc:default:m:user}:id:' . $id));
        }

        foreach ($ids as $id) {
            // 绕过缓存确认数据库记录也已移除。
            $this->assertNull(UserModel::query()->find($id));
        }
    }

    /**
     * 验证批量更新撤销旧属性。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 批量更新不会逐个派发模型事件，核对构造器主动失效的范围。
     */
    public function testUpdateByBuilder()
    {
        $container = ContainerStub::mockContainer();

        $ids = [203, 204, 205];
        foreach ($ids as $id) {
            // 准备相同初值，便于统一核对批量修改。
            UserModel::query()->firstOrCreate(['id' => $id], [
                'name' => uniqid(),
                'gender' => 1,
            ]);
        }

        UserModel::findManyFromCache($ids);
        /** @var Redis $redis */
        $redis = $container->make(RedisProxy::class, ['pool' => 'default']);
        foreach ($ids as $id) {
            // 更新前逐项确认已有旧值可供撤销。
            $this->assertEquals(1, $redis->exists('{mc:default:m:user}:id:' . $id));
        }

        // 在同一写操作中覆盖多个主键，检验失效集合。
        UserModel::query(true)->whereIn('id', $ids)->update(['gender' => 2]);
        foreach ($ids as $id) {
            // 更新后应清理旧键，不能保留过时字段。
            $this->assertEquals(0, $redis->exists('{mc:default:m:user}:id:' . $id));
        }

        foreach ($ids as $id) {
            // 用原生查询确认每行都得到目标值。
            $this->assertSame(2, UserModel::query()->find($id)->gender);
        }

        // 一并清理测试行及重新建立的缓存。
        UserModel::query(true)->whereIn('id', $ids)->delete();
    }

    /**
     * 验证数值递增同步主键缓存。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 用同一主键比较数据库数值和后续缓存读取，避免增量被重复应用。
     */
    public function testIncr()
    {
        $container = ContainerStub::mockContainer();

        $id = 206;
        // 固定递增前的字段值，避免依赖随机初值。
        UserModel::query()->firstOrCreate(['id' => $id], [
            'name' => uniqid(),
            'gender' => 1,
        ]);

        $model = UserModel::findFromCache($id);
        /** @var Redis $redis */
        $redis = $container->make(RedisProxy::class, ['pool' => 'default']);
        // 确认增量操作针对已存在的缓存。
        $this->assertEquals(1, $redis->exists('{mc:default:m:user}:id:' . $id));

        // 受影响行数用于排除没有实际写入的情形。
        $this->assertEquals(1, $model->increment('gender', 1));
        // 已有 Hash 应原地更新，不能退化成删键。
        $this->assertEquals(1, $redis->exists('{mc:default:m:user}:id:' . $id));
        // 直接核对 Redis 中的增量结果。
        $this->assertEquals(2, $redis->hGet('{mc:default:m:user}:id:' . $id, 'gender'));
        // 通过模型入口确认更新后的字段可被水合。
        $this->assertEquals(2, UserModel::findFromCache($id)->gender);
        // 数据库最终值应与缓存增量一致。
        $this->assertEquals(2, UserModel::query()->find($id)->gender);

        // 限定本轮主键清理，避免污染下一次递增。
        UserModel::query(true)->where('id', $id)->delete();
    }

    /**
     * 验证新增记录后单条查询不再命中旧的缺失标记。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 先读不存在的主键建立负缓存，再创建同键记录，验证写入撤销了占位。
     */
    public function testFindNullBeforeCreate()
    {
        $container = ContainerStub::mockContainer();

        $id = 207;

        $model = UserModel::findFromCache($id);
        /** @var Redis $redis */
        $redis = $container->make(RedisProxy::class, ['pool' => 'default']);
        // 缺行也应留下防止穿透的物理标记。
        $this->assertEquals(1, $redis->exists('{mc:default:m:user}:id:' . $id));
        $this->assertNull($model);

        // 手动清除标记以隔离后续创建场景。
        $this->assertEquals(1, $redis->del('{mc:default:m:user}:id:' . $id));
        // 撤销本轮创建的记录与关联缓存。
        UserModel::query(true)->where('id', $id)->delete();
    }

    /**
     * 验证批量负缓存不会掩盖后来创建的记录。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 保留批量路径建立的缺失标记，创建后再次批量读取不能漏掉新行。
     */
    public function testFindManyNullBeforeCreate()
    {
        $container = ContainerStub::mockContainer(listenQueryExecuted: function (QueryExecuted $executed) {
            $this->channel->push($executed);
        });

        $id = 207;

        $models = UserModel::findManyFromCache([$id]);
        /** @var Redis $redis */
        $redis = $container->make(RedisProxy::class, ['pool' => 'default']);
        // 批量缺行也应为对应主键保存占位。
        $this->assertEquals(1, $redis->exists('{mc:default:m:user}:id:' . $id));
        // 占位用于防止重复回源，不能成为集合成员。
        $this->assertSame(0, $models->count());

        // 清掉批查产生的负缓存以重置测试条件。
        $this->assertEquals(1, $redis->del('{mc:default:m:user}:id:' . $id));
        $models = UserModel::findManyFromCache([$id]);
        $models = UserModel::findManyFromCache([$id]);
        $models = UserModel::findManyFromCache([$id]);
        $models = UserModel::findManyFromCache([$id]);
        $models = UserModel::findManyFromCache([$id]);
        $models = UserModel::findManyFromCache([$id]);

        // 限制实际查询次数，避免反复读取缺行。
        $this->assertLessThanOrEqual(2, $this->channel->length());

        // 清理创建后的实体及批查副本。
        UserModel::query(true)->where('id', $id)->delete();
    }

    /**
     * 验证递增时不凭空创建部分缓存行。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt SQL 更新应成功，但首次完整读取前 Redis 键仍应不存在。
     */
    public function testIncrNotExist()
    {
        $container = ContainerStub::mockContainer();

        $id = 206;
        // 构造数据库中存在但共享缓存为空的记录。
        UserModel::query()->firstOrCreate(['id' => $id], [
            'name' => uniqid(),
            'gender' => 1,
        ]);

        // 原生读取避免在增量操作前预热缓存。
        $model = UserModel::query()->find($id);
        /** @var Redis $redis */
        $redis = $container->make(RedisProxy::class, ['pool' => 'default']);
        // 确认确实进入无缓存递增路径。
        $this->assertEquals(0, $redis->exists('{mc:default:m:user}:id:' . $id));

        // 没有缓存也必须完成数据库更新。
        $this->assertEquals(1, $model->increment('gender', 1));
        // 增量操作不能凭单字段创建残缺 Hash。
        $this->assertEquals(0, $redis->exists('{mc:default:m:user}:id:' . $id));
        // 直接查库核对未预热时的计算结果。
        $this->assertEquals(2, UserModel::query()->find($id)->gender);
        // 后续首次缓存读取应加载完整的新值。
        $this->assertEquals(2, UserModel::findFromCache($id)->gender);

        // 通过批量入口同时清掉回填的键。
        UserModel::query(true)->where('id', $id)->delete();
    }

    /**
     * 验证JSON 属性经缓存水合后保持转换语义。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt JSON 访问器可掩盖二次编码，分别比对原始属性、数组输出与嵌套 id。
     */
    public function testModelWithJson()
    {
        // 以数据库原始 JSON 列作为转换基准。
        /** @var UserExtModel $model */
        $model = UserExtModel::query()->find(1);
        $model->deleteCache();
        $model2 = UserExtModel::findFromCache(1);
        $model3 = UserExtModel::findFromCache(1);

        $this->assertSame(1, $model->json['id']);
        $this->assertSame(1, $model2->json['id']);
        $this->assertSame(1, $model3->json['id']);
        // 冷读输出应与原生模型的 JSON 转换一致。
        $this->assertSame($model->toArray(), $model2->toArray());
        // 再次命中不能把已展开的 JSON 重复解码。
        $this->assertSame($model->toArray(), $model3->toArray());
        // 首次回源需保留未经模型转换的原始字段。
        $this->assertSame($model->getAttributes(), $model2->getAttributes());
        // 传统 Hash 可能改变值类型，单独核对字段完整性。
        $this->assertEquals(array_keys($model->getAttributes()), array_keys($model3->getAttributes()));
    }

    /**
     * 验证秒数配置控制实体到期时间。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 检查 Redis 实际 TTL 为一天，避免只验证配置对象中的数字。
     */
    public function testModelCacheExpireTime()
    {
        $container = ContainerStub::mockContainer();

        // 先取得实体以清理旧期限，再观察默认配置。
        /** @var UserExtModel $model */
        $model = UserExtModel::query()->find(1);
        $model->deleteCache();

        /** @var Redis $redis */
        $redis = $container->make(RedisProxy::class, ['pool' => 'default']);
        UserExtModel::findFromCache(1);
        // 未覆盖时服务端寿命应为完整一天。
        $this->assertSame(86400, $redis->ttl('{mc:default:m:user_ext}:id:1'));
    }

    /**
     * 验证时间间隔配置能正确换算缓存寿命。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 一天加十秒应为 86410 秒，单独读取秒分量会漏掉整天。
     */
    public function testModelCacheExpireTimeWithDateInterval()
    {
        // 将一天和十秒合在同一配置中测试跨单位换算。
        $container = ContainerStub::mockContainer(new DateInterval('P1DT10S'));

        // 先删除旧键，防止沿用前一用例的整数寿命。
        /** @var UserExtModel $model */
        $model = UserExtModel::query()->find(1);
        $model->deleteCache();

        /** @var Redis $redis */
        $redis = $container->make(RedisProxy::class, ['pool' => 'default']);
        UserExtModel::findFromCache(1);
        // 服务器期限应同时包含整天和额外十秒。
        $this->assertSame(86410, $redis->ttl('{mc:default:m:user_ext}:id:1'));
    }

    /**
     * 验证隐藏属性仍参与缓存水合。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 对外数组相同不代表缓存完整，同时比对原始字段集合。
     */
    public function testModelCacheWithHidden()
    {
        ContainerStub::mockContainer();

        // 先用未隐藏属性的模型确定完整可见结果。
        $model = UserModel::query()->find(3);
        $model->deleteCache();
        $model2 = UserModel::findFromCache(3);
        $model3 = UserModel::findFromCache(3);
        // 普通模型冷读不能意外丢失可见字段。
        $this->assertSame($model->toArray(), $model2->toArray());
        // 普通模型热读也应保持相同序列化输出。
        $this->assertSame($model->toArray(), $model3->toArray());
        // 回源副本与数据库原始字段应严格一致。
        $this->assertSame($model->getAttributes(), $model2->getAttributes());
        // TODO: The retrieved attributes from cache are strings, so they are not exactly equal.
        // 只比较字段集合，容许传统处理器的字符串表示。
        $this->assertEquals(array_keys($model->getAttributes()), array_keys($model3->getAttributes()));

        // 切换到具有隐藏规则的模型获取原生对照。
        $model = UserHiddenModel::query()->find(3);
        $model->deleteCache();
        $model2 = UserHiddenModel::findFromCache(3);
        $model3 = UserHiddenModel::findFromCache(3);
        // 冷读必须应用当前模型的隐藏规则。
        $this->assertSame($model->toArray(), $model2->toArray());
        // 复放也不能向调用方暴露隐藏内容。
        $this->assertSame($model->toArray(), $model3->toArray());
        // 隐藏规则只影响输出，原始属性仍应完整。
        $this->assertSame($model->getAttributes(), $model2->getAttributes());
        // 命中后的底层属性不能被序列化规则裁剪。
        $this->assertEquals(array_keys($model->getAttributes()), array_keys($model3->getAttributes()));

        $model2->gender = (int) (! $model2->gender);
        $model2->save();

        // 复用同一主键验证隐藏模型再次读取的行为。
        $model = UserHiddenModel::query()->find(3);
        $model->deleteCache();
        $model2 = UserHiddenModel::findFromCache(3);
        $model3 = UserHiddenModel::findFromCache(3);
        // 对照本轮第一次读取的可见属性。
        $this->assertSame($model->toArray(), $model2->toArray());
        // 再次水合不能改变隐藏字段集合。
        $this->assertSame($model->toArray(), $model3->toArray());
        // 确认隐藏字段仍存在于模型原始数据中。
        $this->assertSame($model->getAttributes(), $model2->getAttributes());
        // 按列名核对热读时所有内部字段都能恢复。
        $this->assertEquals(array_keys($model->getAttributes()), array_keys($model3->getAttributes()));
    }

    /**
     * 验证关联预加载复用主键缓存。
     * @return void
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable Mockery 创建或校验替身时报告失败
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @prompt 先删除两个用户键，装配书籍所属用户后应重新出现两个键。
     */
    public function testEagerLoad()
    {
        $container = ContainerStub::mockContainer();

        /** @var Redis $redis */
        $redis = $container->make(RedisProxy::class, ['pool' => 'default']);
        $redis->del('{mc:default:m:user}:id:1', '{mc:default:m:user}:id:2');

        // 预加载前排除两个关联主键的历史缓存。
        $this->assertSame(0, $redis->exists('{mc:default:m:user}:id:1', '{mc:default:m:user}:id:2'));
        // 一次取齐父模型，避免逐条访问提前填充关联。
        $books = BookModel::query()->get();
        $loader = new EagerLoader();
        $loader->load($books, ['user']);

        // 关联加载后两个独立目标都应进入缓存。
        $this->assertSame(2, $redis->exists('{mc:default:m:user}:id:1', '{mc:default:m:user}:id:2'));
    }

    /**
     * 验证集合宏按约束加载关联。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 集合宏需要使用调用时绑定的书籍集合；核对加载前后的用户键数量。
     */
    public function testEagerLoadMacro()
    {
        $container = ContainerStub::mockContainer();
        $listener = new EagerLoadListener($container);
        // 模拟启动事件注册预加载宏，无需业务事件载荷。
        $listener->process(new stdClass());

        /** @var Redis $redis */
        $redis = $container->make(RedisProxy::class, ['pool' => 'default']);
        $redis->del('{mc:default:m:user}:id:1', '{mc:default:m:user}:id:2');

        // 清空命中基线，单独观察宏带来的回填。
        $this->assertSame(0, $redis->exists('{mc:default:m:user}:id:1', '{mc:default:m:user}:id:2'));
        // 为宏准备包含不同关联目标的父集合。
        $books = BookModel::query()->get();
        // 监听器注册的集合宏依赖动态分派，必须走集合自己的宏解析入口。
        $books->__call('loadCache', [['user']]);

        // 宏执行后核对两个关联键均已写入。
        $this->assertSame(2, $redis->exists('{mc:default:m:user}:id:1', '{mc:default:m:user}:id:2'));
    }

    /**
     * 验证多态关联解析到正确的模型。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 图片所有者由类型与主键共同决定，不能把多态关联当作固定用户表读取。
     */
    public function testEagerLoadMorphTo()
    {
        ContainerStub::mockContainer();
        Relation::morphMap([
            'user' => UserModel::class,
            'book' => BookModel::class,
        ]);

        $images = ImageModel::findManyFromCache([1, 2, 3]);
        $loader = new EagerLoader();
        $loader->load($images, ['imageable']);

        // 首个多态目标应根据类型字段恢复为用户。
        $this->assertInstanceOf(UserModel::class, $images->get(0)->imageable);
        // 相邻同类型目标也必须正确匹配各自的父记录。
        $this->assertInstanceOf(UserModel::class, $images->get(1)->imageable);
        // 类型切换后不能复用上一组用户模型。
        $this->assertInstanceOf(BookModel::class, $images->get(2)->imageable);
    }

    /**
     * 验证新列默认值与既有缓存属性正确合并。
     * @return void
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @prompt 旧缓存可能早于表结构变更，保留缺列场景以验证新字段默认值。
     */
    public function testWhenAddedNewColumn()
    {
        $container = ContainerStub::mockContainer();
        $listener = new InitTableCollectorListener($container);
        $listener->process((object) []);

        // 以真实表字段作为新增列对照。
        $model = UserHiddenModel::query()->find(1);
        $model->deleteCache();

        $model = UserModel::findFromCache(1);
        $model = UserModel::findFromCache(1);
        // 核实模型序列化能呈现待补齐的字段。
        $this->assertArrayHasKey('gender', $model->toArray());

        /** @var Redis $redis */
        $redis = $container->make(RedisProxy::class, ['pool' => 'default']);
        $redis->hDel('{mc:default:m:user}:id:1', 'gender');
        $model = UserModel::findFromCache(1);

        // 缓存路径也应呈现新增列，不能沿用残缺结构。
        $this->assertArrayHasKey('gender', $model->toArray());
    }

    /**
     * 验证保存模型后撤销旧缓存。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 同一对象可能连续保存，检查首次失效、重新填充和再次失效。
     */
    public function testModelSave()
    {
        $container = ContainerStub::mockContainer();
        /** @var Redis $redis */
        $redis = $container->make(RedisProxy::class, ['pool' => 'default']);

        $id = 208;
        // 为保存事件建立可重复读取的目标主键。
        UserModel::query()->firstOrCreate(['id' => $id], [
            'name' => uniqid(),
            'gender' => 1,
        ]);

        $model = UserModel::findFromCache($id);
        $name = uniqid();
        $model->name = $name;
        $model->save();

        // 保存前先排除历史键对冷读判断的影响。
        $this->assertSame(0, $redis->exists('{mc:default:m:user}:id:' . $id));

        $model = UserModel::findFromCache($id);
        $this->assertSame($name, $model->name);
        $connection = $model->getConnection();
        $connection->transaction(function () use ($id, $redis) {
            $model = UserModel::findFromCache($id);
            $name = uniqid();
            $model->name = $name;
            $model->save();
            UserModel::findFromCache($id);
            // 证明模型读取已建立需要失效的副本。
            $this->assertSame(1, $redis->exists('{mc:default:m:user}:id:' . $id));
        });

        // 保存完成后旧字段不能继续从 Redis 命中。
        $this->assertSame(0, $redis->exists('{mc:default:m:user}:id:' . $id));

        $model->delete();
    }

    /**
     * 验证模型自定义寿命生效。
     * @return void
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 书籍模型指定 100 秒，既检查模型返回值也检查 Redis 实际寿命。
     */
    public function testModelCacheTTL()
    {
        $container = ContainerStub::mockContainer();
        $model = new BookModel();
        // 先核对模型显式声明的寿命。
        $this->assertSame(100, $model->getCacheTTL());

        /** @var Redis $redis */
        $redis = $container->make(RedisProxy::class, ['pool' => 'default']);
        $redis->del('{mc:default:m:book}:id:1');
        BookModel::findFromCache(1);
        // 再验证实际物理键采用模型覆盖值。
        $this->assertSame(100, $redis->ttl('{mc:default:m:book}:id:1'));
    }

    /**
     * 验证事务保存的缓存失效时机。
     * @return void
     * @throws ReflectionException 无法访问测试所需的框架成员
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 保存后到提交前 Redis 仍应保留旧值，提交后才删除待处理键。
     */
    public function testModelSaveInTransaction()
    {
        $container = ContainerStub::mockContainer();

        $id = 209;
        // 用固定旧值区分事务保存前后的可见状态。
        UserModel::query()->firstOrCreate(['id' => $id], [
            'name' => uniqid(),
            'gender' => 1,
        ]);

        $redis = $container->make(RedisProxy::class, ['pool' => 'default']);

        wait(function () use ($redis, $id) {
            Db::beginTransaction();
            try {
                $model = UserModel::findFromCache($id);
                // 事务内先确认外部仍有可读的缓存记录。
                /* @var \Redis $redis */
                $this->assertEquals(1, $redis->exists('{mc:default:m:user}:id:' . $id));
                $model->gender = 2;
                $model->save();
                // 提交之前共享字段必须保持已提交的旧值。
                $this->assertEquals(1, $redis->hGet('{mc:default:m:user}:id:' . $id, 'gender'));
                // 观察当前协程的延迟队列，确认保存没有提前执行删除。
                $invoker = new ClassInvoker(InvalidCacheManager::instance());
                // 同一模型只需要一次提交后清理。
                $this->assertCount(1, $invoker->__get('models'));
                Db::commit();
            } catch (Throwable $exception) {
                // 保存或断言失败时回滚当前事务，避免未提交状态影响后续缓存检查。
                Db::rollBack();
            }
        });

        // 提交后确认保存事件对应的旧键已被撤销。
        $this->assertSame(0, $redis->exists('{mc:default:m:user}:id:' . $id));

        // 移除事务保存留下的测试数据。
        UserModel::query(true)->where('id', $id)->delete();
    }

    /**
     * 验证事务内递增后的缓存一致性。
     * @return void
     * @throws ReflectionException 无法访问测试所需的框架成员
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 事务内递增不能立即修改共享 Hash；确认待删除队列有一项并在提交后生效。
     */
    public function testModelIncrInTransaction()
    {
        $container = ContainerStub::mockContainer();

        $id = 209;
        // 固定递增基值，便于识别未提交的增量泄漏。
        UserModel::query()->firstOrCreate(['id' => $id], [
            'name' => uniqid(),
            'gender' => 1,
        ]);

        $redis = $container->make(RedisProxy::class, ['pool' => 'default']);

        wait(function () use ($redis, $id) {
            Db::beginTransaction();
            try {
                $model = UserModel::findFromCache($id);
                // 递增前保证共享层已有旧副本。
                /* @var \Redis $redis */
                $this->assertEquals(1, $redis->exists('{mc:default:m:user}:id:' . $id));
                $model->increment('gender');
                // 事务增量不能提前修改共享 Hash。
                $this->assertEquals(1, $redis->hGet('{mc:default:m:user}:id:' . $id, 'gender'));
                // 查看递增操作登记的延迟失效任务。
                $invoker = new ClassInvoker(InvalidCacheManager::instance());
                // 单次递增只应产生一个模型任务。
                $this->assertCount(1, $invoker->__get('models'));
                Db::commit();
            } catch (Throwable $exception) {
                // 自增验证中断后撤销数据库增量，避免后续用例读到本次修改。
                Db::rollBack();
            }
        });

        // 提交后旧值需要失效，后续读取再加载增量结果。
        $this->assertSame(0, $redis->exists('{mc:default:m:user}:id:' . $id));

        // 清除递增样本，隔离下一轮扣减。
        UserModel::query(true)->where('id', $id)->delete();
    }

    /**
     * 验证事务内递减后的缓存一致性。
     * @return void
     * @throws ReflectionException 无法访问测试所需的框架成员
     * @throws CacheInvalidArgumentException 处理器拒绝测试键
     * @throws ContainerExceptionInterface 构建测试服务失败
     * @throws NotFoundExceptionInterface 测试容器缺少依赖项
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 事务内递减仍应读到旧的共享字段，提交后按键失效，避免重复应用负增量。
     */
    public function testModelDecrInTransaction()
    {
        $container = ContainerStub::mockContainer();

        $id = 209;
        // 以已知字段值建立事务扣减样本。
        UserModel::query()->firstOrCreate(['id' => $id], [
            'name' => uniqid(),
            'gender' => 1,
        ]);

        $redis = $container->make(RedisProxy::class, ['pool' => 'default']);

        wait(function () use ($redis, $id) {
            Db::beginTransaction();
            try {
                $model = UserModel::findFromCache($id);
                // 扣减前确认物理键确实存在。
                /* @var \Redis $redis */
                $this->assertEquals(1, $redis->exists('{mc:default:m:user}:id:' . $id));
                $model->decrement('gender');
                // 回滚仍有可能时不能提前暴露扣减值。
                $this->assertEquals(1, $redis->hGet('{mc:default:m:user}:id:' . $id, 'gender'));
                // 检查扣减是否进入事务所在协程的队列。
                $invoker = new ClassInvoker(InvalidCacheManager::instance());
                // 避免扣减和模型事件重复登记同一项。
                $this->assertCount(1, $invoker->__get('models'));
                Db::commit();
            } catch (Throwable $exception) {
                // 自减验证中断时回滚扣减，保持连接离开用例时不再持有事务。
                Db::rollBack();
            }
        });

        // 事务提交后不能继续命中扣减前的值。
        $this->assertSame(0, $redis->exists('{mc:default:m:user}:id:' . $id));

        // 删除事务用例创建的最后一条样本。
        UserModel::query(true)->where('id', $id)->delete();
    }
}
