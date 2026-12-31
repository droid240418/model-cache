<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query;

use DateTimeInterface;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Database\Connection;
use Hyperf\Database\Model\Builder;
use Hyperf\Database\Query\Builder as QueryBuilder;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Contract\CacheScopeProvider;
use Hyperf\ModelCache\Exception\QueryCacheConfigurationException;
use Hyperf\ModelCache\Exception\QueryCacheInvalidArgumentException as InvalidArgumentException;
use Hyperf\ModelCache\Metadata\ModelConnection;
use Hyperf\ModelCache\Metadata\SafeScopeProvider;
use Hyperf\Paginator\Paginator;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Throwable;

/**
 * 读取与精确删除共用同一编译过程，只生成查询身份，不执行数据查询。
 * @internal
 * @phpstan-import-type QueryConfig from QuerySettings
 * @prompt 名称与标签不改变查询身份，投影、绑定和页码必须参与区分。
 */
final readonly class QueryPlan
{
    private const FIND = ['find', 'findOrFail', 'findMany'];
    private const PAGES = ['paginate', 'simplePaginate'];

    /**
     * 固定本次操作的身份及复放要求，避免命中后再次解析动态分页参数。
     * @param QueryCacheManager $manager 当前隔离范围允许使用的缓存层
     * @param string $scope 模型、连接及应用隔离条件的摘要
     * @param string $fingerprint 用于条目定位的 MD5 摘要
     * @param string $verification 命中时独立核对查询身份的 SHA-256 摘要
     * @param QueryConfig $config 当前操作的已校验配置
     * @param bool $negativeException 单条必需查询是否允许先处理空结果再抛出未找到异常
     * @param bool $paginated 是否要求快照携带总数，仅 paginate 需要
     * @return void
     * @prompt 读取和删除复用同一计划，不能在删除时重新解析当前页或拼接名称来猜测指纹。
     */
    private function __construct(
        public QueryCacheManager $manager,
        public string $scope,
        public string $fingerprint,
        public string $verification,
        public array $config,
        public bool $negativeException,
        public bool $paginated,
    ) {
    }

    /**
     * 校验公开入口的原始选项，避免无效输入因缓存绕过而被静默接受。
     * @param string|null $key 可省略的查询名称
     * @param int|null $ttl 自定义寿命（秒），null 使用配置值
     * @param array<array-key,mixed> $tags 尚未验证元素及索引的标签数组
     * @return void
     * @throws InvalidArgumentException 名称为空白、寿命无效或标签不是非空字符串列表
     * @prompt 寿命会转换成纳秒并加到当前单调时钟上，必须为加法保留整数范围。
     */
    public static function validateOptions(?string $key, ?int $ttl, array $tags): void
    {
        // 寿命会转换成纳秒并加到当前单调时钟上，必须为加法保留整数范围。
        if (
            // 匿名请求无需检查名称文本。
            ($key !== null
                // 纯空白不能作为可区分的名称，字符串零仍有效。
                && trim($key) === '')
            // 未指定寿命时交由配置提供默认值。
            || ($ttl !== null
                // 非正寿命无法建立可复用的快照。
                && ($ttl < 1
                    // 换算为纳秒并加上当前时间后必须仍能用整数表示。
                    || $ttl > intdiv(PHP_INT_MAX - hrtime(true), 1000000000)))
            // 标签按位置传递，拒绝会丢失键含义的关联数组。
            || ! array_is_list($tags)
        ) {
            throw new InvalidArgumentException('Invalid query cache key, TTL or tag list.');
        }
        foreach ($tags as $tag) {
            // 标签参与后续精确过滤，拒绝非字符串和空白值，避免登记无法辨认的分组。
            if (
                // 先拒绝非字符串，避免清理空白时发生隐式转换。
                ! is_string($tag)
                // 纯空白无法标识分组，不能让无意义标签占用配额。
                || trim($tag) === ''
            ) {
                throw new InvalidArgumentException('Query cache tags must be non-empty strings.');
            }
        }
    }

    /**
     * 精确删除不实际调用 ORM，需在编译前单独检查终结方法及位置参数。
     * @param string $method 预期复现的读取方法
     * @param array<array-key,mixed> $args 尚未校验的参数列表
     * @return void
     * @throws InvalidArgumentException 方法不支持、参数数量错误或投影、主键、分页参数无效
     * @prompt 分页最多四项，主键查询最多两项，其余只有投影。先检查必填主键才可读取下标 0。
     */
    public static function validateTarget(string $method, array $args): void
    {
        $find = in_array($method, self::FIND, true);
        $page = in_array($method, self::PAGES, true);
        // 分页最多四项，主键查询最多两项，其余只有投影。先检查必填主键才可读取下标 0。
        if (
            // 后续按位置取参，先排除命名参数和下标不连续的列表。
            ! array_is_list($args)
            // 主键入口已有独立签名，无需再查普通读取名单。
            || (! $find
                // 分页入口使用自己的四个参数位置，也跳过普通名单。
                && ! $page
                // 其余只允许能从投影还原查询的读取入口，拒绝写入和未知方法。
                && ! in_array($method, ['get', 'first', 'firstOrFail'], true))
            // 分页最多四项，主键加投影最多两项，普通读取只接受投影，拒绝被忽略的尾参。
            || count($args) > ($page ? 4
                // 非分页入口只有主键查询允许在投影之外再传一个 ID 参数。
                : ($find ? 2 : 1))
            // 只有主键入口必须显式提供首参。
            || ($find
                // 缺参时立即拒绝，保证下方读取下标零不会越界。
                && ! $args)
            // 仅 findMany 强制要求主键列表，其他主键入口还允许单值。
            || ($method === 'findMany'
                // 拒绝把标量当作批量目标，以免删除不同形态的查询。
                && ! is_array($args[0]))
            // 只有分页入口才把首参解释成页大小，避免误校验主键。
            || ($page
                // 显式页大小必须为整数，缺省或 null 用正数占位，实际值由分页器决定。
                && ((! is_int($args[0] ?? 1))
                    // 类型确认后再拒绝非正页大小，防止生成无效偏移。
                    || ($args[0] ?? 1) < 1
                    // 页名用于解析当前页，先以默认名称检查类型，显式 null 在下方另行拒绝。
                    || ! is_string($args[2] ?? 'page')
                    // 页码必须为整数，省略时只用占位值通过类型检查。
                    || ! is_int($args[3] ?? 1)
                    // 页码从一开始，零和负数无法定位有效页面。
                    || ($args[3] ?? 1) < 1))
        ) {
            throw new InvalidArgumentException('Invalid query cache eviction target.');
        }
        // 主键或每页条数占用首位；仅当投影被省略时才使用全部列，显式 null 必须拒绝。
        $index = $find
            // 分页也要跳过首位的每页条数，普通入口才从下标零取投影。
            || $page ? 1 : 0;
        // 只有省略投影时才补全列，显式 null 应留给下方参数校验拒绝。
        $columns = array_key_exists($index, $args) ? $args[$index] : ['*'];
        // 简单分页将投影交给 get，只有完整分页的原生签名强制要求列数组。
        if (
            // 数组投影适用于全部入口，其他形态才需要额外判断。
            (! is_array($columns)
                // 完整分页不能用单列字符串发起读取，精确删除也拒绝这种目标。
                && ($method === 'paginate'
                    // 其他入口还允许单列字符串，其他类型不能还原投影。
                    || ! is_string($columns)))
            // 只有分页把第三个位置解释为页名。
            || ($page
                // 区分省略与显式传入 null，省略时使用默认页名。
                && array_key_exists(2, $args)
                // 显式页名必须是字符串，不能因前面的缺省回退而放行 null。
                && ! is_string($args[2]))
        ) {
            throw new InvalidArgumentException('Invalid projection.');
        }
        // 单个主键和批量主键都只接受标量；不能按真假过滤，否则会漏掉非法的 null。
        if (
            // 首参仅在主键入口表示记录标识。
            $find
            // 数组交给后面的逐项校验，其他输入先按单值检查。
            && (! is_array($args[0])
                // 非标量单值无法作为普通主键绑定。
                && ! is_scalar($args[0])
                // 把单值和列表统一逐项检查，任一复合元素都使整个删除目标无效。
                || array_filter((array) $args[0], static fn ($id) => ! is_scalar($id)))
        ) {
            throw new InvalidArgumentException('Invalid query cache ID.');
        }
    }

    /**
     * 解析读取和按名称删除共用的隔离范围，无法确认连接或授权边界时绕过。
     * @param Builder $builder 提供模型和最终数据库连接的构造器
     * @return array{QueryCacheManager,string,QueryConfig}|null 协调器、范围摘要和配置，无可用层时为空
     * @throws QueryCacheConfigurationException 已启用的配置或存储不兼容
     * @throws ContainerExceptionInterface 容器无法解析配置或作用域提供者
     * @throws Throwable 自定义作用域或模型连接解析失败时保留原异常
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @prompt SQL 不能表达全部租户和读写路由状态；对事务、sticky 和未授权范围采用保守绕过。
     */
    public static function context(Builder $builder): ?array
    {
        $request = RequestScope::current();
        // 容器尚未安装时无法确定缓存配置，保留原生查询能力。
        if (! ApplicationContext::hasContainer()) {
            QueryCacheManager::record('bypass_container');
            return null;
        }
        $container = ApplicationContext::getContainer();
        $config = QuerySettings::resolve($container);
        // 显式关闭时跳过连接和存储解析，避免触发可选依赖初始化。
        if (! $config) {
            QueryCacheManager::record('bypass_disabled');
            return null;
        }
        $settings = $container->get(ConfigInterface::class);
        $model = $builder->getModel();
        // 以即将执行 SQL 的底层连接为准，才能发现模型与构造器指向不同数据库的情况。
        $connection = $builder->getQuery()->getConnection();
        // 事务可见性和临时切换的连接无法仅由 SQL 及绑定描述。
        if (
            // 事务内可能读到尚未提交的数据，禁止共享。
            $connection->transactionLevel() > 0
            // 模型与查询连接不一致时无法确认隔离范围。
            || $model->getConnection() !== $connection
        ) {
            QueryCacheManager::record('bypass_connection');
            return null;
        }
        $name = ModelConnection::name($model);
        $db = $settings->get('databases.' . $name, []);
        // 直连实例可能在运行时切换库名或表前缀，优先采用实际值，再用配置补缺。
        if ($connection instanceof Connection) {
            $db = ['database' => $connection->getDatabaseName(), 'prefix' => $connection->getTablePrefix()] + $connection->getConfig() + $db;
        } elseif (! $connection instanceof \Hyperf\DbConnection\Connection) {
            // 未知代理的实际路由无法从当前配置可靠还原，绕过缓存以免跨库命中。
            QueryCacheManager::record('bypass_connection');
            return null;
        }
        // sticky 会随同一请求内的写入改变读路由，当前身份不能区分这种切换。
        if (
            // 目前只验证了 MySQL 的查询编译和绑定规则。
            ($db['driver'] ?? null) !== 'mysql'
            // 缺少数据库名时无法隔离同表查询。
            || empty($db['database'])
            // 粘性连接可能切到写库，复放会绕过写后读保证。
            || ! empty($db['sticky'])
        ) {
            QueryCacheManager::record('bypass_routing');
            return null;
        }
        // 从配置中解析作用域服务，未指定时使用保守策略判断模型能否共享。
        $provider = $container->get($settings->get('model_cache.scope_provider', SafeScopeProvider::class));
        // 先检查服务契约再调用；无法给出安全范围时连请求层也必须绕过。
        if (
            // 先确认提供者实现范围契约，再调用其解析方法。
            ! $provider instanceof CacheScopeProvider
            // 提供者返回空范围表示无法保证隔离，保留原生查询。
            || ($scope = $provider->scope($model)) === null
        ) {
            QueryCacheManager::record('bypass_scope');
            return null;
        }
        // null 已在上方完全绕过。非空范围只允许按请求隔离，只有空字符串授权跨请求复用。
        $local = $config['context'] ? $request?->queries() : null;
        // 非空作用域只能在当前请求内使用，跳过共享服务解析，防止跨请求复用。
        $store = $scope === '' ? QuerySettings::store($container, $config) : null;
        // 当前请求没有可用层时直接查库，避免构造无法读取或发布的计划。
        if (
            // 当前请求没有可用的本地缓存时再检查共享能力。
            ! $local
            // 两层都不可用时跳过计划，避免无效的指纹计算。
            && ! $store
        ) {
            QueryCacheManager::record('no_active_scope');
            return null;
        }
        // 把部署、模型和读路由共同纳入隔离范围，缺省路由字段使用稳定的空值占位。
        $identity = ['mcq:' . QuerySnapshot::VERSION, $config['namespace'], $config['mode'], $config['store'], $model::class, $model->getTable(), $scope, $name,
            $db['driver'], $db['database'], $db['prefix'] ?? '', $db['host'] ?? '', $db['port'] ?? '', $db['read'] ?? []];
        // 按固定字段顺序序列化再取摘要，使存储键无需暴露连接详情。
        return [new QueryCacheManager($local, $store, $config), hash('sha256', serialize($identity)), $config];
    }

    /**
     * 在副本上重建终结操作追加的限制，保证读取与删除使用同一最终 SQL 和绑定。
     * @param Builder $builder 尚未执行终结操作的模型查询
     * @param string $method 已选择的读取入口，区分结果类型和异常语义
     * @param array<int,mixed> $args 原始参数，分页时按引用写回已解析的页码与每页条数
     * @return self|null 可复放的查询计划，无法可靠模拟原生行为时为空
     * @throws QueryCacheConfigurationException 存储或配置无效
     * @throws ContainerExceptionInterface 无法解析隔离范围依赖
     * @throws Throwable 自定义作用域、页码解析器或连接编译查询失败
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @prompt 自动定位依赖最终 SQL 和绑定，克隆后再追加终结条件，核对投影、批量主键与分页探测行。
     */
    public static function compile(Builder $builder, string $method, array &$args): ?self
    {
        $query = $builder->getQuery();
        // 自定义构造器和替换表可能改变终结行为，不能用标准模型的执行规则推断身份。
        if (
            // 自定义底层构造器可能改变 SQL 编译或返回结构。
            $query::class !== QueryBuilder::class
            // 表别名或替换表会改变模型列的归属。
            || $query->from !== $builder->getModel()->getTable()
            // 其余查询结构逐项检查，超出可复放范围就绕过。
            || ! self::simple($query)
        ) {
            QueryCacheManager::record('bypass_query');
            return null;
        }
        $context = self::context($builder);
        // 上下文无法隔离查询时停止编译，后续读取和删除都不能猜测默认范围。
        if (! $context) {
            return null;
        }
        [$manager, $scope, $config] = $context;
        // 编译不能提前污染调用方的 where、limit 或 offset，否则真正执行时会重复追加。
        $copy = clone $builder;
        $query = $copy->getQuery();
        $find = in_array($method, self::FIND, true);
        $paged = in_array($method, self::PAGES, true);
        $columns = $query->columns;
        // 已选列优先。主键与分页方法的投影在第二位，其余在首位，省略时与 ORM 一样读取全部列。
        if (is_null($columns)) {
            // 主键和分页入口的首参已有用途，按方法签名定位投影以免把 ID 当作列名。
            $index = $find
                // 页大小不参与列名校验，分页与主键入口都从第二个位置取列。
                || $paged ? 1 : 0;
            // 未传投影才使用全部字段，保留显式传入的值供后续判断。
            $columns = array_key_exists($index, $args) ? $args[$index] : ['*'];
        }
        // 单列字符串临时包装用于检查，保留传给 select 的原始形态。
        foreach (is_array($columns) ? $columns : [$columns] as $column) {
            // 表达式列可能包含无法稳定复现的行为，交回 ORM 处理而不生成指纹。
            if (! is_string($column)) {
                QueryCacheManager::record('bypass_projection');
                return null;
            }
        }
        $query->select($columns);
        // 普通 get 与分页保留多行结果，主键入口还要根据 ID 形态修正单行限制。
        $single = $method !== 'get'
            // 即使页大小为一，也要保留分页集合和探测行语义。
            && ! $paged;
        // 主键条件由终结方法追加，编译时也要补入，否则不同 ID 会共用指纹。
        if ($find) {
            $id = $args[0];
            // 空列表可能直接返回，非标量和不合签名的批量参数也不能按普通主键 SQL 推导。
            if (
                // 空主键列表可能直接返回，无法据此捕获真实查询。
                $id === []
                // 普通单值可直接绑定，无需再按列表检查。
                || (! is_scalar($id)
                    // 仅额外接受数组形式，拒绝隐含自定义转换的对象。
                    && ! is_array($id))
                // 批量专用入口要求列表语义。
                || ($method === 'findMany'
                    // 即使是合法单值也不能当作 findMany 的列表。
                    && ! is_array($id))
            ) {
                QueryCacheManager::record('bypass_id');
                return null;
            }
            foreach ((array) $id as $value) {
                // 批量主键逐个校验，避免嵌套值被隐式转换成相同绑定。
                if (! is_scalar($value)) {
                    QueryCacheManager::record('bypass_id');
                    return null;
                }
            }
            // 交由模型处理主键类型和限定列名；即使数组只有一个 ID，也必须保持集合语义。
            $copy->whereKey($id);
            $single = ! is_array($id);
        }
        $pageInfo = null;
        // 页码和每页条数共同决定取行范围，必须在编译指纹前解析。
        if ($paged) {
            // 沿用原生假值回退规则，并把解析值写回参数，避免执行时再次调用动态页码解析器。
            $size = ($args[0] ?? null) ?: $builder->getModel()->getPerPage();
            // 未自定义页码名时沿用框架的 page 参数，让解析和生成链接使用同一名称。
            $name = $args[2] ?? 'page';
            // 显式页码优先，缺省或假值只解析一次当前请求，避免执行阶段读到不同页码。
            $page = ($args[3] ?? null) ?: Paginator::resolveCurrentPage($name);
            // 将已解析的参数传回实际调用，省略投影时补齐位置，保证页码不发生错位。
            $args = [$size, $args[1] ?? ['*'], $name, $page];
            // 非正整数无法安全推导偏移量，交回原方法处理以保留原生边界行为。
            if (
                // 页大小参与偏移计算，拒绝隐式数值转换。
                ! is_int($size)
                // 解析出的页码也必须具有明确整数类型。
                || ! is_int($page)
                // 每页至少一行才有可定位的分页窗口。
                || $size < 1
                // 第一页从一开始，非正页码会产生错误偏移。
                || $page < 1
            ) {
                QueryCacheManager::record('bypass_page');
                return null;
            }
            $pageInfo = [$page, $size];
            // 在副本上复现分页窗口，确保指纹包含实际偏移和简单分页的额外探测行。
            $query
                // 以当前页的首条记录作为起点。
                ->offset(($page - 1) * $size)
                // 简单分页多取一行判断是否还有下一页，裁剪交给原生分页器。
                ->limit($size + (int) ($method === 'simplePaginate'));
        } elseif ($single) {
            // 单条查询只读取首行，集合即使只含一个主键也不能通过此分支截断。
            $query->take(1);
        }
        $bindings = $query->getBindings();
        // 使用执行连接的预处理规则，确保日期和布尔值与最终数据库绑定一致。
        $prepared = $query->getConnection()->prepareBindings($bindings);
        foreach ($prepared as $index => $value) {
            // 浮点数不能依赖进程的十进制精度设置，改用可稳定复现的字节表示。
            if (is_float($value)) {
                // 固定双精度字节序，避免 serialize_precision 较低时不同小数得到同一指纹。
                $prepared[$index] = pack('E', $value);
            } elseif (
                // SQL NULL 有明确绑定语义，可以保留。
                $value !== null
                // 其他值只接受可稳定编码的标量。
                && ! is_scalar($value)
            ) {
                // 预处理后仍为复合值时无法确认数据库最终绑定，跳过本次缓存。
                QueryCacheManager::record('bypass_binding');
                return null;
            }
        }
        // 预处理可能合并布尔值和整数等类型，故同时保留原始类型。名称、标签和寿命不改变查询身份。
        $identity = serialize([$scope, $method, $single, $pageInfo, $query->toSql(), array_map('get_debug_type', $bindings), $prepared]);
        // 同一身份分别生成定位与校验摘要；仅单条必需读取可把缺行异常当作负缓存候选。
        return new self($manager, $scope, md5($identity), hash('sha256', $identity), $config,
            $single
                // 单行入口中仅必需读取可把缺行异常识别为已确认的空结果。
                && in_array($method, ['firstOrFail', 'findOrFail'], true), $method === 'paginate');
    }

    /**
     * 递归检查当前编译器支持的单表查询结构。
     * @param QueryBuilder $query 顶层查询或嵌套条件组
     * @return bool 读路由、排序、条件及绑定均在已支持范围内时为真
     * @prompt 锁和写连接要求实际访问数据库；其他结构会改变行集、统计或查询计划。
     */
    private static function simple(QueryBuilder $query): bool
    {
        // 锁和写连接要求实际访问数据库；其他结构会改变行集、统计或查询计划。
        if (
            // 锁定读取必须到数据库取得锁。
            $query->lock !== null
            // 显式写库读取要求最新可见值。
            || $query->useWritePdo
            // 分组会改变原始行和分页统计的对应关系。
            || $query->groups
            // 连接查询可能引入其他表的列及同名字段。
            || $query->joins
            // 联合查询还包含独立子查询和绑定。
            || $query->unions
            // 分组后过滤不能按普通行过滤复放。
            || $query->havings
            // 独立聚合返回统计值，不走模型行快照。
            || $query->aggregate
            // 去重会影响行数及计数查询的编译。
            || $query->distinct
            // 索引提示要求数据库按指定计划执行。
            || $query->indexHint
        ) {
            return false;
        }
        foreach ((array) $query->orders as $order) {
            // 只接受可解析的列排序，原始排序片段可能引入额外表达式或依赖。
            if (
                // 排序列必须能按普通列名编译，缺失也要绕过。
                ! is_string($order['column'] ?? null)
                // 原始排序可能另带表达式和绑定，不能只看列名。
                || isset($order['sql'])
            ) {
                return false;
            }
        }
        foreach ($query->wheres as $where) {
            // 分组条件的实际约束藏在子查询对象中，不能仅检查外层类型。
            if ($where['type'] === 'Nested') {
                // 内层任一条件不受支持就放弃整个计划，防止只用部分约束生成指纹。
                if (! self::simple($where['query'])) {
                    return false;
                }
                continue;
            }
            // 按 Hyperf 内部记录的类型精确匹配，其中范围条件使用小写 between。
            if (
                // 只接受已核对参数结构的条件类型。
                ! in_array($where['type'], ['Basic', 'In', 'NotIn', 'Null', 'NotNull', 'between'], true)
                // 普通条件也必须指向明确列名，表达式交给数据库处理。
                || ! is_string($where['column'] ?? null)
            ) {
                return false;
            }
            // 列表条件逐项检查，普通条件包装成单项；无值的空判断用 null 占位。
            foreach ($where['values']
                // 普通比较只有单值，也包装成列表以复用绑定检查。
                ?? [$where['value']
                    // 空值判断没有绑定参数，使用可接受的 null 占位。
                    ?? null] as $value) {
                // 日期由连接规范化，其他复杂绑定无法保证稳定转换，拒绝整个条件组。
                if (
                    // 空值有独立的 SQL 语义，不需要对象转换。
                    $value !== null
                    // 普通标量可以稳定参与绑定。
                    && ! is_scalar($value)
                    // 日期时间由连接按驱动格式转换，其他对象没有统一编码约定。
                    && ! $value instanceof DateTimeInterface
                ) {
                    return false;
                }
            }
        }
        return true;
    }
}
