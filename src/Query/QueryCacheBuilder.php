<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query;

use BadMethodCallException;
use Closure;
use Error;
use Generator;
use Hyperf\Collection\Collection;
use Hyperf\Collection\LazyCollection;
use Hyperf\Contract\Arrayable;
use Hyperf\Contract\LengthAwarePaginatorInterface;
use Hyperf\Contract\PaginatorInterface;
use Hyperf\Database\Exception\MultipleRecordsFoundException;
use Hyperf\Database\Exception\QueryException;
use Hyperf\Database\Exception\UniqueConstraintViolationException;
use Hyperf\Database\Model\Builder;
use Hyperf\Database\Model\Collection as ModelCollection;
use Hyperf\Database\Model\MassAssignmentException;
use Hyperf\Database\Model\Model;
use Hyperf\Database\Model\ModelNotFoundException;
use Hyperf\Database\Query\Expression;
use Hyperf\ModelCache\Exception\QueryCacheException;
use Hyperf\ModelCache\Exception\QueryCacheInvalidArgumentException;
use Hyperf\Paginator\Contract\CursorPaginator;
use Hyperf\Paginator\Cursor;
use Hyperf\Paginator\Paginator;
use InvalidArgumentException;
use JsonException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use RuntimeException;
use Throwable;
use TypeError;

/**
 * 仅为下一次顶层查询保存显式选项；模型水合、事件和分页仍由 Hyperf 执行。
 * @template TModel of Model
 * @extends Builder<TModel>
 * @phpstan-import-type QueryOptions from QueryCacheManager
 * @prompt 嵌套终结调用不能重复消费策略；用原生水合、分页和异常行为作对照。
 */
class QueryCacheBuilder extends Builder
{
    // Hyperf 3.2 还会把这些终结操作转给底层查询，但未将它们列入模型的 passthru。
    private const FORWARDED_TERMINALS = [
        'aggregate', 'numericaggregate', 'getcountforpagination', 'implode', 'existsor', 'doesntexistor',
        'insertusing', 'incrementeach', 'decrementeach', 'truncate',
    ];

    /** @var QueryOptions|null 尚未消费的显式策略，null 时直接交给父类 */
    protected ?array $options = null;

    /** 仅在顶层读取进入原生水合入口之前暂存，禁止跨查询共享。 */
    private ?QuerySnapshot $snapshot = null;

    /**
     * 设置下一次读取的缓存策略，后一次调用整体替换前一次选项。终结操作时才校验并访问存储。
     * @param string|null $key 查询别名，省略时仅按指纹定位
     * @param int|null $ttl 回填寿命（秒），省略时采用配置值，命中不续期
     * @param bool $force 是否允许写入空结果，不强制刷新
     * @param list<string> $tags 命中时与已有标签取并集
     * @return static 当前构造器
     * @prompt 链式设置只保留最后一次策略；构造查询时不应访问后端，异常后也不能泄漏选项。
     */
    public function withCache(?string $key = null, ?int $ttl = null, bool $force = false, array $tags = []): static
    {
        $this->options = compact('key', 'ttl', 'force', 'tags') + ['refresh' => false];
        return $this;
    }

    /**
     * 下一次可缓存读取先失效再回源，仅影响最终指纹对应的查询或当前页。
     * @param string|null $key 刷新前需确认归属的别名
     * @param int|null $ttl 新结果寿命（秒），省略时采用配置值
     * @param bool $force 是否允许写入空结果
     * @param list<string> $tags 非空时替换分组，空列表继承有效分组
     * @return static 当前构造器，单独调用不触发删除
     * @prompt 刷新当前页不能清空其他页；名称冲突时原绑定必须继续有效。
     */
    public function clearCache(?string $key = null, ?int $ttl = null, bool $force = false, array $tags = []): static
    {
        $this->withCache($key, $ttl, $force, $tags);
        $this->options['refresh'] = true;
        return $this;
    }

    /**
     * 按终结方法编译指纹并删除，不执行读取或分页统计。
     * @param string $method 支持缓存的终结方法名
     * @param list<mixed> $arguments 与终结方法相同的位置参数，分页建议显式提供页码
     * @param list<string> $tags 非空时要求至少匹配一个标签
     * @return bool 已确认删除或无条件目标已不存在时为真；绕过或条件未满足时为假
     * @throws QueryCacheInvalidArgumentException 方法、参数或标签无效
     * @throws QueryCacheException 配置不兼容或无法确认删除
     * @throws Throwable 解析目标查询的作用域、连接或页码失败
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @prompt 即使目标校验失败，复用此构造器也不能携带上一次的刷新选项。
     */
    public function forgetCache(string $method, array $arguments = [], array $tags = []): bool
    {
        // 即使目标校验失败，复用此构造器也不能携带上一次的刷新选项。
        $this->options = null;
        QueryPlan::validateTarget($method, $arguments);
        QueryPlan::validateOptions(null, null, $tags);
        $plan = $this->plan($method, $arguments);
        // 无法编译计划时返回 false 并跳过删除，避免猜测目标。
        return $plan !== null
            // 已确认查询身份后才执行精确删除，标签只过滤这个指纹，直接返回删除确认结果。
            && $plan->manager->forget($plan->scope, $plan->fingerprint, null, $tags);
    }

    /**
     * 仅为能按标准 Hyperf 规则重建的终结操作编译计划。
     * @param string $method 顶层读取方法名
     * @param array<int,mixed> $args 位置参数，编译分页时写回已解析值
     * @return QueryPlan|null 扩展行为可能改变 SQL 或水合时返回 null
     * @throws QueryCacheException 已启用的缓存配置不兼容
     * @throws Throwable 原生查询编译、作用域或分页回调失败
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @prompt 作用域可能在编译后改写条件；关联加载和未知子类还可能执行额外查询。
     */
    private function plan(string $method, array &$args): ?QueryPlan
    {
        // 作用域可能在编译后改写条件；关联加载和未知子类还可能执行额外查询。
        if (
            // 作用域可能在执行时追加当前用户的可见性约束。
            $this->scopes
            // 关联加载会引入主查询快照之外的读取。
            || $this->getEagerLoads()
            // 未知构造器可能改写终结方法，交还原生分派。
            || ! in_array(static::class, [self::class, \Hyperf\ModelCache\Builder::class], true)
        ) {
            QueryCacheManager::record('bypass_builder');
            return null;
        }
        // 编译器直接推导行数和偏移。宏或模型作用域接管这些调用后，推导值可能不再成立。
        foreach (['take', 'skip', 'forPage'] as $operation) {
            // 任一扩展接管分页操作都可能改变最终 SQL，放弃缓存以免把不同页面绑定到同一指纹。
            if (
                // 实例宏可能覆盖当前操作，优先保留其行为。
                $this->hasMacro($operation)
                // 全局宏同样可以改变这次调用的查询语义。
                || static::hasGlobalMacro($operation)
                // 模型局部作用域可能追加条件，不能按普通方法推导目标。
                || method_exists($this->model, 'scope' . ucfirst($operation))
            ) {
                QueryCacheManager::record('bypass_dispatch');
                return null;
            }
        }
        return QueryPlan::compile($this, $method, $args);
    }

    /**
     * 消费一次显式策略，让冷读和命中经过相同的模型事件及原生返回值转换。
     * @param string $method 首次进入的终结方法，内部嵌套调用不再独立缓存
     * @param array<int,mixed> $args 调用方实际提供的参数
     * @return mixed 原生模型、集合、分页器或未找到时的 null
     * @throws QueryCacheInvalidArgumentException 名称、寿命或标签不合法
     * @throws QueryCacheException 配置、绑定或严格存储操作失败
     * @throws ModelNotFoundException 必需查询缺少记录
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws QueryException 数据库执行模型查询失败
     * @throws JsonException 查询快照编码失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 在校验前消费，防止异常后残留，也避免 find → first → get 递归创建多个缓存条目。
     */
    protected function readQuery(string $method, array $args): mixed
    {
        // 在校验前消费，防止异常后残留，也避免 find → first → get 递归创建多个缓存条目。
        $options = $this->options;
        $this->options = null;
        QueryPlan::validateOptions($options['key'], $options['ttl'], $options['tags']);
        $plan = $this->plan($method, $args);
        // 计划无法安全编译时，选项已清空，可重新进入原方法而不会递归尝试缓存。
        if (! $plan) {
            return $this->{$method}(...$args);
        }
        return $plan->manager->execute($plan, $options, function (QuerySnapshot $snapshot) use ($method, $args) {
            // 一次分页回源可能执行两条 SQL，按顶层读取计一次。
            if ($snapshot->rows === null) {
                QueryCacheManager::record('load');
            }
            $this->snapshot = $snapshot;
            try {
                // 总数为零也是已命中。复用统计值，分页路径和页码参数名仍取自当前请求。
                if (
                    // 只有完整分页才需要还原计数查询。
                    $method === 'paginate'
                    // 总数为零也要复放，只有未捕获总数时才跳过。
                    && $snapshot->total !== null
                ) {
                    [$size, $columns, $name, $page] = $args;
                    // 与原生分页一致：总数为零时跳过取行，非零时即使当前页为空也要复放。
                    $items = $snapshot->total ? $this->forPage($page, $size)->get($columns) : $this->model->newCollection();
                    // 仅复用行和总数，链接路径与页码参数取自本次请求，避免把上次请求的地址带入响应。
                    return $this->paginator($items, $snapshot->total, $size, $page, [
                        'path' => Paginator::resolveCurrentPath(), 'pageName' => $name,
                    ]);
                }
                $result = $this->{$method}(...$args);
                // 只有完整分页会执行总数查询，简单分页依靠额外探测行判断下一页。
                if ($method === 'paginate') {
                    $snapshot->total = $result->total();
                    // 空表时原生分页不会调用 getModels，此时已确认空结果，允许 force 缓存。
                    $snapshot->rows ??= [];
                }
                return $result;
            } finally {
                $this->snapshot = null;
            }
        });
    }

    /**
     * 在原生模型水合边界捕获或复放原始行，直接调用本方法不会创建缓存条目。
     * @param array|string $columns 数据库投影，允许省略主键
     * @return array<int,TModel> 本次新建且尚未加载关联的模型
     * @throws QueryException 数据库执行模型查询失败
     * @throws Throwable 模型自定义水合、集合构造或取行事件失败时传播原异常
     * @prompt 模型可能重写 hydrate 并修改原始行。先复制属性再交模型分派，确保冷热路径各执行一次转换。
     */
    public function getModels($columns = ['*'])
    {
        $this->options = null;
        $snapshot = $this->snapshot;
        // 未进入受管读取时沿用父类流程，避免普通 ORM 查询承担捕获成本。
        if (! $snapshot) {
            return parent::getModels($columns);
        }
        // retrieved 监听器可能重入查询或修改属性，先解除临时引用，再以事件前的行建立快照。
        $this->snapshot = null;
        // null 表示尚未取行；空列表已经是有效结果，不能因为没有元素而再次查询。
        if ($snapshot->rows === null) {
            // 先从底层查询取出原始行，防止模型转换和 retrieved 事件修改将要缓存的数据。
            $rows = $this->query->get($columns)->all();
            $snapshot->capture($rows);
        } else {
            // 让自定义水合在命中时仍收到首次取行的数组或普通对象。
            $rows = $snapshot->replay();
        }
        // 与父类 getModels 一样先交给模型，未定制 hydrate 时才由模型的 __call 转发。
        $hydrate = Closure::fromCallable([$this->model, 'hydrate']);
        // 自定义水合可返回模型集合，按 getModels 契约只取其中的模型，避免再次包装集合。
        return $hydrate($rows)->all();
    }

    /**
     * 显式读取缓存整个有序行集；嵌套调用交由父类组装模型集合。
     * @param array|string $columns 默认读取全部列，已有 select 优先
     * @return ModelCollection<int,TModel> 包括空集合在内的原生结果
     * @throws QueryCacheInvalidArgumentException 读取策略无效
     * @throws QueryCacheException 缓存契约无法满足
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws QueryException 数据库执行模型查询失败
     * @throws JsonException 查询快照编码失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 部分投影可以不含主键。验证返回集合的行序和缺失字段与原生查询一致。
     */
    public function get($columns = ['*'])
    {
        // 仅显式选项触发计划编译，保留实参以区分省略投影和自定义列集。
        return $this->options ? $this->readQuery(__FUNCTION__, func_get_args()) : parent::get($columns);
    }

    /**
     * 顶层读取按单行限制定位快照，内部调用沿用外层计划。
     * @param array|string $columns 首行投影
     * @return TModel|null 无匹配记录时返回 null，包括命中负缓存的情况
     * @throws QueryCacheInvalidArgumentException 读取策略无效
     * @throws QueryCacheException 缓存契约无法满足
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws QueryException 数据库执行模型查询失败
     * @throws JsonException 查询快照编码失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 首行限制会改变最终 SQL，不能直接复用不受限列表的指纹。
     */
    public function first($columns = ['*'])
    {
        // 在 first 入口消费选项，避免内部 get 把单行读取登记成集合查询。
        return $this->options ? $this->readQuery(__FUNCTION__, func_get_args()) : parent::first($columns);
    }

    /**
     * 独立于 first 定位必需查询，负缓存命中仍由父类抛出未找到异常。
     * @param array|string $columns 首行投影
     * @return TModel 第一条匹配记录
     * @throws ModelNotFoundException 无匹配记录
     * @throws QueryCacheInvalidArgumentException 读取策略无效
     * @throws QueryCacheException 缓存契约无法满足
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws QueryException 数据库执行模型查询失败
     * @throws JsonException 查询快照编码失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 负缓存保存空行而非异常，命中后仍由当前模型构造未找到异常。
     */
    public function firstOrFail($columns = ['*'])
    {
        // 在必需读取的外层处理缓存，空行命中也要由原生方法抛出缺行异常。
        return $this->options ? $this->readQuery(__FUNCTION__, func_get_args()) : parent::firstOrFail($columns);
    }

    /**
     * 按完整查询条件缓存，保留父类对单值和批量主键的分派。
     * @param mixed $id 原生主键或主键集合，无法安全编译时绕过缓存
     * @param array|string $columns 模型投影
     * @return ($id is (array|Arrayable) ? ModelCollection<int,TModel> : TModel|null) 批量返回集合，单条缺失返回 null
     * @throws QueryCacheInvalidArgumentException 读取策略无效
     * @throws QueryCacheException 缓存契约无法满足
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws QueryException 数据库执行模型查询失败
     * @throws JsonException 查询快照编码失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 同一主键的标量和单元素数组分别返回模型和集合，必须保留原生分派。
     */
    public function find($id, $columns = ['*'])
    {
        // 显式缓存时保留主键参数的标量或数组形态，避免集合读取被当成单行读取。
        return $this->options ? $this->readQuery(__FUNCTION__, func_get_args()) : parent::find($id, $columns);
    }

    /**
     * 批量主键查询作为一次完整读取，空输入保留父类的短路行为。
     * @param array|Arrayable $ids 要匹配的主键集合
     * @param array|string $columns 每条记录的投影
     * @return ModelCollection<int,TModel> 实际匹配的模型集合
     * @throws QueryCacheInvalidArgumentException 读取策略无效
     * @throws QueryCacheException 缓存契约无法满足
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws QueryException 数据库执行模型查询失败
     * @throws JsonException 查询快照编码失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 空主键列表由 ORM 短路；部分缺失时不能按输入次序合成不存在的模型。
     */
    public function findMany($ids, $columns = ['*'])
    {
        // 批查保留整组 ID 及投影作为查询输入，未指定缓存时沿用原生空集合处理。
        return $this->options ? $this->readQuery(__FUNCTION__, func_get_args()) : parent::findMany($ids, $columns);
    }

    /**
     * 复放后仍由原生方法核对请求主键，批量缺失不能作为单条负缓存发布。
     * @param mixed $id 必须存在的主键或主键集合
     * @param array|string $columns 结果投影
     * @return ($id is (array|Arrayable) ? ModelCollection<int,TModel> : TModel) 原生单条或集合结果
     * @throws ModelNotFoundException 单条缺失或主键数组未全部匹配
     * @throws QueryCacheInvalidArgumentException 读取策略无效
     * @throws QueryCacheException 缓存契约无法满足
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws QueryException 数据库执行模型查询失败
     * @throws JsonException 查询快照编码失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 对数组输入按原生唯一 ID 数检查完整性，部分缺失不得作为单条空结果发布。
     */
    public function findOrFail($id, $columns = ['*'])
    {
        // 必需主键查询需保留原始 ID，复放时才能报告缺失的主键。
        return $this->options ? $this->readQuery(__FUNCTION__, func_get_args()) : parent::findOrFail($id, $columns);
    }

    /**
     * 将当前页与总数一起缓存，命中时按当前请求重建分页器。
     * @param int|null $perPage 每页条数，省略时取模型设置
     * @param array $columns 当前页的字段投影
     * @param string $pageName 解析页码及生成链接的参数名
     * @param int|null $page 指定页码，省略时由分页器解析
     * @return LengthAwarePaginatorInterface 携带总数的当前页
     * @throws QueryCacheInvalidArgumentException 读取策略无效
     * @throws QueryCacheException 缓存契约无法满足
     * @throws RuntimeException 容器无法创建分页器
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws QueryException 数据库执行模型查询失败
     * @throws JsonException 查询快照编码失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 总数与页面行共享一个快照。验证零总数短路和总数非零的越界空页。
     */
    public function paginate(?int $perPage = null, array $columns = ['*'], string $pageName = 'page', ?int $page = null): LengthAwarePaginatorInterface
    {
        // 在计数和取行之前消费分页选项，保证总数与当前页共用同一个快照。
        return $this->options ? $this->readQuery(__FUNCTION__, func_get_args()) : parent::paginate($perPage, $columns, $pageName, $page);
    }

    /**
     * 快照保留额外的探测行，冷读和命中均交给父类判断下一页并裁剪。
     * @param int|null $perPage 每页可见记录数，不含探测行
     * @param array|string $columns 当前页投影，单列字符串沿用 get 的解析规则
     * @param string $pageName 页码参数名
     * @param int|null $page 指定页码，省略时动态解析
     * @return PaginatorInterface 无总数的原生分页结果
     * @throws QueryCacheInvalidArgumentException 读取策略无效
     * @throws QueryCacheException 缓存契约无法满足
     * @throws RuntimeException 容器无法创建分页器
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws QueryException 数据库执行模型查询失败
     * @throws JsonException 查询快照编码失败
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 下一页由额外一行决定；先触发全部水合事件，再交给原生分页器裁剪。
     */
    public function simplePaginate($perPage = null, $columns = ['*'], $pageName = 'page', $page = null)
    {
        // 简单分页要保留额外探测行，不能让内部 get 单独消费缓存选项。
        return $this->options ? $this->readQuery(__FUNCTION__, func_get_args()) : parent::simplePaginate($perPage, $columns, $pageName, $page);
    }

    /**
     * 转发终结操作前消费本次选项，普通条件构造继续保留选项。
     * @param string $name 框架动态分派的方法名
     * @param array<int|string, mixed> $arguments 原始位置参数或命名参数
     * @return mixed 保持父类对宏、作用域和底层查询的返回约定
     * @throws BadMethodCallException 框架无法解析动态方法时抛出
     * @throws QueryException 底层聚合或写操作执行失败
     * @throws Throwable 宏、作用域或动态转发的底层方法失败
     * @prompt 只调整选项生命周期。修改 passthru 本身会改变原生返回值和全局作用域执行路径。
     */
    public function __call(string $name, array $arguments): mixed
    {
        // 只调整选项生命周期。修改 passthru 本身会改变原生返回值和全局作用域执行路径。
        if ($this->options) {
            $method = strtolower($name);
            // 终结调用和自定义分派可能在内部重新查询，先清空选项；普通链式条件继续保留它们。
            if (
                // 转发给底层执行的操作会消费本次选项。
                in_array($method, self::FORWARDED_TERMINALS, true)
                // 框架声明的直通方法也会终结调用，统一大小写避免漏判。
                || in_array($method, array_map('strtolower', $this->passthru), true)
                // 实例宏可自行执行查询，不能遗留选项给下一次读取。
                || $this->hasMacro($name)
                // 全局宏也可能直接返回结果，进入前先隔离选项。
                || static::hasGlobalMacro($name)
                // 局部作用域由模型自行分派，不能假定它只追加约束。
                || method_exists($this->model, 'scope' . ucfirst($name))
            ) {
                $this->options = null;
            }
        }
        return parent::__call($name, $arguments);
    }

    /**
     * 实例化不读取数据库，消费选项以免影响后续查询。
     * @param array $attributes 模型初始属性
     * @return TModel 尚未保存的模型
     * @throws MassAssignmentException 初始属性违反模型赋值限制
     * @throws Throwable 模型初始化或属性转换失败
     * @prompt 新模型尚未持久化，构造属性时要清除未消费的读取选项。
     */
    public function make(array $attributes = [])
    {
        $this->options = null;
        return parent::make($attributes);
    }

    /**
     * 原始 SQL 不经过查询计划，直接交给父类执行和水合。
     * @param string $query 调用方提供的 SQL
     * @param array $bindings SQL 参数绑定
     * @return ModelCollection<int,TModel> 原始查询的模型集合
     * @throws QueryException 原始查询执行失败
     * @throws Throwable 自定义水合或模型事件失败
     * @prompt 原始 SQL 与当前构造器条件无关，不能用构造器的指纹保存其结果。
     */
    public function fromQuery($query, $bindings = [])
    {
        $this->options = null;
        return parent::fromQuery($query, $bindings);
    }

    /**
     * 外部传入的行没有可验证的查询身份，仅执行原生水合。
     * @param array $items 待转换的原始行
     * @return ModelCollection<int,TModel> 独立模型集合
     * @throws Throwable 模型初始化、水合事件或集合构造失败
     * @prompt 行由调用方传入，不能把这些属性发布成当前查询的快照。
     */
    public function hydrate(array $items)
    {
        $this->options = null;
        return parent::hydrate($items);
    }

    /**
     * 创建游标时即消费选项，保持流式读取而不物化全部记录。
     * @return Generator<int,TModel,TModel,void> 逐行水合的原生生成器
     * @throws QueryException 迭代时执行游标查询失败
     * @throws Throwable 作用域或逐行水合事件失败
     * @prompt 流式读取可能在下一次链式配置之后才开始，迭代时不能取走新配置。
     */
    public function cursor()
    {
        $this->options = null;
        return parent::cursor();
    }

    /**
     * 延迟分块查询不参与快照缓存，后续迭代也不能消费新设置的读取策略。
     * @param int $chunkSize 每次数据库读取的条数
     * @return LazyCollection 惰性模型序列
     * @throws InvalidArgumentException 分块大小小于一
     * @throws QueryException 迭代期间批次读取失败
     * @throws Throwable 排序约束、作用域或批次水合失败
     * @prompt 分页在迭代期间才执行，保留循环体内重新配置同一构造器的用例。
     */
    public function lazy(int $chunkSize = 1000): LazyCollection
    {
        $this->options = null;
        // 延迟集合实际取行发生在迭代阶段，包装父类生成器以隔离之后设置的新选项。
        return $this->isolateIteration(parent::lazy($chunkSize));
    }

    /**
     * 隔离按列推进的惰性读取，升降序均保留父类的边界处理。
     * @param int $chunkSize 每个批次的条数
     * @param string|null $column 推进列，省略时使用默认键
     * @param string|null $alias 读取上一批末行边界值的别名
     * @param bool $descending 是否从较大值向较小值推进
     * @return LazyCollection 迭代时按批查询的模型序列
     * @throws InvalidArgumentException 分块大小小于一
     * @throws RuntimeException 迭代时结果缺少推进列
     * @throws QueryException 迭代期间按主键取下一批失败
     * @throws Throwable 迭代期间模型水合或作用域失败
     * @prompt 每批边界依赖上一批末行，检查升降序都不会复用首批快照。
     */
    protected function orderedLazyById(int $chunkSize = 1000, ?string $column = null, ?string $alias = null, bool $descending = false): LazyCollection
    {
        $this->options = null;
        // 保留父类按主键推进的方向和别名，仅在取下一批时隔离构造器选项。
        return $this->isolateIteration(parent::orderedLazyById($chunkSize, $column, $alias, $descending));
    }

    /**
     * 将策略隔离限定在生成器实际执行查询的时间内。
     * @param LazyCollection $source 可能在稍后复用当前构造器的原生序列
     * @return LazyCollection 保留原键和值且不提前读取的包装序列
     * @prompt 首次 valid 也会启动生成器。必须在 yield 之前恢复新选项，调用方可能在循环体内复用构造器。
     */
    private function isolateIteration(LazyCollection $source): LazyCollection
    {
        // 首次 valid 也会启动生成器。必须在 yield 之前恢复新选项，调用方可能在循环体内复用构造器。
        return LazyCollection::make(function () use ($source) {
            $iterator = $source->getIterator();
            for ($first = true; ; $first = false) {
                $saved = $this->options;
                $this->options = null;
                try {
                    // 首次 valid 会启动生成器，提前 next 会跳过第一项。
                    if (! $first) {
                        $iterator->next();
                    }
                    // 耗尽后直接结束，仍由 finally 恢复调用方选项，避免产出无效的末项。
                    if (! $iterator->valid()) {
                        return;
                    }
                } finally {
                    $this->options = $saved;
                }
                yield $iterator->key() => $iterator->current();
            }
        });
    }

    /**
     * 游标边界不属于页码指纹，消费选项后由父类构造游标条件。
     * @param int|null $perPage 每页条数，省略时使用模型设置
     * @param array|string $columns 投影列
     * @param string $cursorName 游标参数名
     * @param Cursor|string|null $cursor 当前游标或待解析的编码值
     * @return CursorPaginator 携带前后游标的原生分页器
     * @throws QueryException 游标分页读取失败
     * @throws Throwable 游标解析、模型水合或分页器构造失败
     * @prompt 游标条件取决于上次边界，不能用页码分页的指纹替代。
     */
    public function cursorPaginate(?int $perPage = null, array|string $columns = ['*'], string $cursorName = 'cursor', null|Cursor|string $cursor = null): CursorPaginator
    {
        $this->options = null;
        return parent::cursorPaginate($perPage, $columns, $cursorName, $cursor);
    }

    /**
     * 分批读取前清除策略，避免只缓存第一批。
     * @param int $count 每批条数
     * @param callable(ModelCollection<int,TModel>,int):mixed $callback 接收当前批次和页码
     * @return bool 回调返回 false 提前停止时为假
     * @throws QueryException 分批查询执行失败
     * @throws Throwable 水合或用户批处理回调失败
     * @prompt 回调可主动终止遍历；保留父类的停止信号，不能缓存未读完的批次。
     */
    public function chunk($count, callable $callback)
    {
        $this->options = null;
        return parent::chunk($count, $callback);
    }

    /**
     * 递增分块查询依赖上一批末行，所有批次均绕过快照。
     * @param int $count 每批条数
     * @param callable(ModelCollection<int,TModel>,int):mixed $callback 当前批次及序号的处理函数
     * @param string|null $column 用于推进的列，省略时使用默认键
     * @param string|null $alias 推进列在结果中的名称
     * @return bool 回调主动中止时为假
     * @throws RuntimeException 无法从末行取得推进值
     * @throws QueryException 按主键分批读取失败
     * @throws Throwable 水合或用户批处理回调失败
     * @prompt 每批追踪主键游标，别名与原字段可能不同，内部读取必须使用当前游标。
     */
    public function chunkById($count, callable $callback, $column = null, $alias = null)
    {
        $this->options = null;
        return parent::chunkById($count, $callback, $column, $alias);
    }

    /**
     * 在父类克隆分块查询前消费策略，防止每份副本都继承刷新操作。
     * @param int $count 每批条数
     * @param callable(ModelCollection<int,TModel>,int):mixed $callback 当前批次及序号的处理函数
     * @param string|null $column 推进列，省略时使用默认键
     * @param string|null $alias 结果中用于读取边界值的列名
     * @param bool $descending 是否反向推进
     * @return bool 回调主动中止时为假
     * @throws RuntimeException 末行缺少推进列
     * @throws QueryException 有序批次查询失败
     * @throws Throwable 水合或用户批处理回调失败
     * @prompt 反向遍历使用相反的主键比较条件，不能让上一批留下的选项进入下一批。
     */
    public function orderedChunkById(int $count, callable $callback, ?string $column = null, ?string $alias = null, bool $descending = false): bool
    {
        $this->options = null;
        return parent::orderedChunkById($count, $callback, $column, $alias, $descending);
    }

    /**
     * 在内部 find 之前消费策略，避免陈旧结果改变是否调用回调的决定。
     * @template TValue
     * @param mixed $id 单个主键或主键集合
     * @param list<string>|string|(Closure():TValue) $columns 投影列或省略投影时的回调
     * @param (Closure():TValue)|null $callback 单条缺失时执行的回调
     * @return ($id is (array|Arrayable) ? ModelCollection<int,TModel> : TModel|TValue) 原生结果或回调值
     * @throws Error 单条未找到且没有提供可调用的回调
     * @throws QueryException 主键读取失败
     * @throws Throwable 模型水合或缺失回调失败
     * @prompt 回调是否执行由当前主键的真实存在性决定，旧负缓存不能触发补偿逻辑。
     */
    public function findOr(mixed $id, array|Closure|string $columns = ['*'], ?Closure $callback = null): mixed
    {
        $this->options = null;
        return parent::findOr($id, $columns, $callback);
    }

    /**
     * 跳过快照，按实际查询结果决定是否创建未保存实例。
     * @param mixed $id 单个主键或主键集合
     * @param array|string $columns 读取已有模型时的投影
     * @return ($id is (array|Arrayable) ? ModelCollection<int,TModel> : TModel) 批量返回集合，单条缺失返回新实例
     * @throws QueryException 主键读取失败
     * @throws Throwable 水合或缺失时创建模型失败
     * @prompt 未命中时需要独立的未持久化实例，不得把新实例作为负缓存或实体发布。
     */
    public function findOrNew($id, $columns = ['*'])
    {
        $this->options = null;
        return parent::findOrNew($id, $columns);
    }

    /**
     * 内部首行读取绕过快照，缺失时执行本次调用提供的回调。
     * @template TValue
     * @param array<string>|(Closure():TValue) $columns 投影列或缺失时的回调
     * @param (Closure():TValue)|null $callback 指定投影时单独传入的回调
     * @return TModel|TValue 首个模型或回调返回值
     * @throws TypeError 无匹配行且未提供可调用的回调
     * @throws QueryException 首行读取失败
     * @throws Throwable 水合或缺失回调失败
     * @prompt 查无记录时调用用户回调；保留将回调放在首参的原生调用方式。
     */
    public function firstOr($columns = ['*'], ?Closure $callback = null)
    {
        $this->options = null;
        return parent::firstOr($columns, $callback);
    }

    /**
     * 创建决策依赖当前数据库状态，禁止内部 first 使用负缓存。
     * @param array $attributes 查询条件及新模型的匹配属性
     * @param array $values 仅在创建时补充的属性
     * @return TModel 已匹配或新建的模型
     * @throws UniqueConstraintViolationException 唯一约束冲突后仍查不到匹配行
     * @throws MassAssignmentException 创建属性违反赋值限制
     * @throws QueryException 匹配查询或插入失败
     * @throws Throwable 水合或保存事件失败
     * @prompt 唯一键竞争后父类可能再次读取，必须看到并发插入的最新记录。
     */
    public function firstOrCreate(array $attributes, array $values = [])
    {
        $this->options = null;
        return parent::firstOrCreate($attributes, $values);
    }

    /**
     * 消费策略后按实时结果决定是否构造新实例，不缓存未保存的模型。
     * @param array $attributes 匹配条件及初始属性
     * @param array $values 仅用于补充新实例的属性
     * @return TModel 已存在的模型或未保存的新实例
     * @throws QueryException 匹配查询失败
     * @throws MassAssignmentException 新实例的初始属性违反赋值限制
     * @throws Throwable 模型水合或属性转换失败
     * @prompt 查询属性与新建属性的合并只适用于未命中分支，不能由旧快照决定。
     */
    public function firstOrNew(array $attributes, array $values = [])
    {
        $this->options = null;
        return parent::firstOrNew($attributes, $values);
    }

    /**
     * 创建操作消费读取策略，查询快照的失效时机仍由调用方决定。
     * @param array $attributes 按模型批量赋值规则处理的属性
     * @return TModel 父类执行保存后返回的实例
     * @throws MassAssignmentException 创建属性违反赋值限制
     * @throws QueryException 模型插入失败
     * @throws Throwable 模型初始化或保存事件失败
     * @prompt 保留父类的批量赋值规则与模型事件，创建后查询缓存由调用方显式清理。
     */
    public function create(array $attributes = [])
    {
        $this->options = null;
        return parent::create($attributes);
    }

    /**
     * 在进入父类的无保护赋值区间前清除查询策略。
     * @param array $attributes 跳过批量赋值保护的属性
     * @return TModel 新建模型，未作为查询结果发布
     * @throws QueryException 强制创建时插入失败
     * @throws Throwable 模型属性转换或保存事件失败
     * @prompt 绕过赋值保护只适用于本次创建，不能让缓存选项泄漏给后续链式读取。
     */
    public function forceCreate(array $attributes)
    {
        $this->options = null;
        return parent::forceCreate($attributes);
    }

    /**
     * 由父类读取并检查唯一性，不能复用只取首行的结果。
     * @param array|string $columns 唯一记录的投影
     * @return TModel 唯一匹配的模型
     * @throws ModelNotFoundException 未找到记录
     * @throws MultipleRecordsFoundException 存在多条匹配记录
     * @throws QueryException 唯一结果查询执行失败
     * @throws Throwable 作用域或水合事件失败
     * @prompt 父类需要区分零行和多行；复用只保留首行的快照会丢失多行异常。
     */
    public function sole(array|string $columns = ['*'])
    {
        $this->options = null;
        return parent::sole($columns);
    }

    /**
     * 标量读取在内部 first 前消费选项，避免建立单列模型快照。
     * @param string $column 要提取的列名
     * @return mixed 首行属性值，无行或字段为空时返回 null
     * @throws QueryException 首行读取失败
     * @throws Throwable 水合或属性访问器失败
     * @prompt 字段值为 null 和没有记录可能返回相同结果，不使用模型负缓存表达标量。
     */
    public function value($column)
    {
        $this->options = null;
        return parent::value($column);
    }

    /**
     * 必需标量读取沿用原生缺行判断，字段值为 null 仍可能是有效结果。
     * @param Expression|string $column 要读取的表达式或列名
     * @return mixed 首条记录的属性值
     * @throws QueryException 必需属性查询失败
     * @throws Throwable 水合或属性访问器失败
     * @throws ModelNotFoundException 没有匹配记录
     * @prompt 找不到行仍应抛出模型异常，不能把已有行的空字段当作缺失。
     */
    public function valueOrFail(Expression|string $column): mixed
    {
        $this->options = null;
        return parent::valueOrFail($column);
    }

    /**
     * 列提取不缓存模型快照，键映射及属性转换交由父类处理。
     * @param string $column 集合的值列
     * @param string|null $key 用作集合键的列，省略时按顺序编号
     * @return Collection<array-key,mixed> 提取出的列值集合
     * @throws QueryException 提取列值失败
     * @throws Throwable 作用域或列值转换失败
     * @prompt 按列收集可能使用自定义索引，不能用模型集合复放替代原生键值处理。
     */
    public function pluck($column, $key = null)
    {
        $this->options = null;
        return parent::pluck($column, $key);
    }

    /**
     * 批量更新前消费读取选项，不从更新条件推断需要失效的查询。
     * @param array $values 需要更新的字段及值
     * @return int 数据库报告的受影响行数
     * @throws QueryException 更新语句执行失败
     * @throws Throwable 作用域或时间戳转换失败
     * @prompt 更新可能改变筛选条件，调用方负责失效相关查询，内部写入不触发查询登记。
     */
    public function update(array $values)
    {
        $this->options = null;
        return parent::update($values);
    }

    /**
     * 在调用自定义删除处理器前清除读取策略，避免影响处理器的内部查询。
     * @return mixed 已注册处理器的返回值，默认是受影响行数
     * @throws QueryException 删除语句执行失败
     * @throws Throwable 自定义删除处理器或作用域失败
     * @prompt 应用可能注册软删除回调，委托父类执行并保留原回调返回值。
     */
    public function delete()
    {
        $this->options = null;
        return parent::delete();
    }

    /**
     * 增量写入只消费策略，不主动修改已缓存的投影或聚合关系。
     * @param string $column 待增加的数值列
     * @param int|float $amount 增量，默认一
     * @param array $extra 同次更新写入的其他字段
     * @return int 受影响的行数
     * @throws InvalidArgumentException 增量不是数值
     * @throws QueryException 递增语句执行失败
     * @throws Throwable 作用域或时间戳转换失败
     * @prompt 数值变化由数据库原子执行，禁止先读快照再计算写入值。
     */
    public function increment($column, $amount = 1, array $extra = [])
    {
        $this->options = null;
        return parent::increment($column, $amount, $extra);
    }

    /**
     * 递减操作结束本次读取策略，保留父类对更新时间字段的处理。
     * @param string $column 待减少的数值列
     * @param int|float $amount 减量，默认一
     * @param array $extra 同次更新写入的其他字段
     * @return int 受影响的行数
     * @throws InvalidArgumentException 减量不是数值
     * @throws QueryException 递减语句执行失败
     * @throws Throwable 作用域或时间戳转换失败
     * @prompt 同步更新的额外列也必须交给数据库，旧快照无法反映并发扣减。
     */
    public function decrement($column, $amount = 1, array $extra = [])
    {
        $this->options = null;
        return parent::decrement($column, $amount, $extra);
    }

    /**
     * 父类直接执行底层删除，不经过 delete，须在此单独消费策略。
     * @return int 底层删除影响的行数
     * @throws QueryException 物理删除执行失败
     * @prompt 强制删除遵循父类的物理删除路径，不能混用普通删除回调。
     */
    public function forceDelete()
    {
        $this->options = null;
        return parent::forceDelete();
    }

    /**
     * 即使模型未启用时间戳而提前返回，也不能保留此前设置的刷新策略。
     * @param string|null $column 要更新的时间列，省略时取模型默认列
     * @return false|int 没有可用默认时间列时为 false，否则为受影响行数
     * @throws QueryException 时间列更新失败
     * @throws Throwable 时间戳生成或作用域失败
     * @prompt 未启用时间戳时父类可以直接返回 false，该分支也必须消费缓存选项。
     */
    public function touch(?string $column = null): false|int
    {
        $this->options = null;
        return parent::touch($column);
    }
}
