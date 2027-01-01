<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query;

use Hyperf\Collection\Collection;
use Hyperf\Database\Connection;
use Hyperf\Database\Model\Collection as ModelCollection;
use Hyperf\Database\Model\Model;
use Hyperf\Database\MySqlConnection;
use Hyperf\DbConnection\Model\Model as DbModel;
use Hyperf\ModelCache\Exception\QueryCacheSerializationException;
use Hyperf\ModelCache\Query\Store\RegistrationValidator;
use Hyperf\Paginator\LengthAwarePaginator;
use Hyperf\Paginator\Paginator;
use JsonException;
use ReflectionClass;
use ReflectionException;
use ReflectionReference;
use SplObjectStorage;
use stdClass;
use Throwable;

/**
 * 编解码闭包最终结果，禁止从载荷取得类名、表名和连接。
 * @internal
 * @phpstan-type Node list<mixed>
 * @prompt 模板仅属于本次操作，请求缓存只保存编码结果。
 */
final class CallbackCodec implements RegistrationValidator
{
    private const CAPACITY = 1;

    /** @var array<string,Model> 本地准备的持久化空模板 */
    private array $templates = [];

    /** @var array<string,string> 只接受完全匹配的类 */
    private array $types = [];

    /** @var array<string,string> 本地模型定义校验值 */
    private array $definitions = [];

    /**
     * 建立本地类型索引，未出现的模型不解析连接。
     * @param array<string,Model|string> $models 调用实例及可信的固定类型映射
     * @param string $verification 本次读取的身份摘要
     * @param string|null $path 显式分页路径，缺省只在出现分页节点时解析
     * @param int $depth 最大业务深度
     * @param int $nodes 最大业务节点数
     * @param int $limit 最大载荷字节数
     * @return void
     * @throws QueryCacheSerializationException 本地类型名非法
     * @prompt 同一模型既是发起者又在配置中登记时优先使用 self。
     */
    public function __construct(
        private readonly array $models,
        private readonly string $verification,
        private readonly ?string $path = null,
        private readonly int $depth = 32,
        private readonly int $nodes = 16384,
        private readonly int $limit = 1048576,
    ) {
        foreach ($models as $type => $model) {
            // 短名只允许本地 ASCII 标识，不能携带命名空间或 JSON 转义。
            self::ensure(is_string($type));
            self::ensure($type !== '');
            // 例如 other.v1 可用，other/type 不可用。
            self::ensure(strspn($type, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789._-') === strlen($type));
            // 索引仅来自应用配置，不从共享字节解析类名。
            $class = is_string($model) ? ltrim($model, '\\') : $model::class;
            // 调用模型先登记，后续别名不能替换 self。
            $this->types[strtolower($class)] ??= $type;
        }
    }

    /**
     * 校验本地模型的恢复路径，从类声明的默认属性创建无事件模板。
     * @param string $type 已登记的模型短名
     * @return void
     * @throws QueryCacheSerializationException 类型、路由或模型实现不兼容
     * @prompt 不能调用用户构造、克隆或自定义水合逻辑，防止热读执行 SQL。
     */
    private function prepare(string $type): void
    {
        // 每种类型每次操作只检查一次。
        if (isset($this->templates[$type])) {
            return;
        }
        self::ensure(isset($this->models[$type]));
        $source = $this->models[$type];
        // 真实类名只能来自调用方和本地配置。
        $class = is_string($source) ? ltrim($source, '\\') : $source::class;
        // 拒绝用其他别名访问同一个模板。
        self::ensure($this->types[strtolower($class)] === $type);
        try {
            // 仅允许 ORM 模型，不信任同名业务方法。
            self::ensure(is_subclass_of($class, Model::class));
            $reflection = new ReflectionClass($class);
            // 抽象类及不可实例化的模型不能作为复放目标。
            self::ensure($reflection->isInstantiable());
            // 克隆发生在每行恢复时，不能执行用户钩子。
            self::ensure(! $reflection->hasMethod('__clone'));
            // 模板释放也不能触发用户回调。
            self::ensure(! $reflection->hasMethod('__destruct'));
            foreach (['__construct', 'newInstance', 'newFromBuilder', 'setRawAttributes', 'syncOriginal', 'getAttributes',
                'getTable', 'setTable', 'setConnection', 'getConnectionName', 'getConnection', 'getContainer'] as $method) {
                // 禁止从模型子类调用有副作用的访问器和路由方法。
                $owner = $reflection->getMethod($method)->getDeclaringClass()->getName();
                // 仅信任已核对的框架声明。
                self::ensure(in_array($owner, [Model::class, DbModel::class], true));
            }
            $template = $reflection->newInstanceWithoutConstructor();
            // 调用实例保留动态表，其他类别使用本地默认表和连接。
            $model = is_string($source) ? $template : $source;
            // 禁止根据载荷中的文本切换目标表。
            $template->setTable($model->getTable());
            $connection = $model->getConnection();
            // 代理无法提供稳定的实际读路由。
            self::ensure(in_array($connection::class, [Connection::class, MySqlConnection::class], true));
            // 目前只验证 MySQL 路径。
            self::ensure($connection->getConfig('driver') === 'mysql');
            // 写后读可能改变实际目标。
            self::ensure(! $connection->getConfig('sticky'));
            // 附加模型也不能恢复事务中的数据。
            self::ensure($connection->transactionLevel() === 0);
            // 上游水合以实际连接名为准。
            $template->setConnection($connection->getName());
            // 空连接名经过默认解析后必须仍指向同一实际连接。
            self::ensure($template->getConnection() === $connection);
            $template->exists = true;
            // 模板只含声明默认值与本地路由，不能把用户对象交给序列化钩子。
            $route = [$connection->getDatabaseName(), $connection->getTablePrefix(), $connection->getConfig('host'),
                $connection->getConfig('port'), $connection->getConfig('read')];
            // 只有相同定义和相同路由才能恢复原始列。
            $this->definitions[$type] = hash('sha256', serialize([$class, (array) $template, $route]));
            $this->templates[$type] = $template;
        } catch (Throwable) {
            // 无法证明可复放时整份跳过，不泄露模型、连接或业务属性。
            throw new QueryCacheSerializationException('Unsupported callback model.');
        }
    }

    /**
     * 只对已知容器检查顶层空结果，不能执行未知 Countable 的用户代码。
     * @param mixed $value 闭包返回值
     * @return bool 需要显式 force 才可发布时为真
     * @prompt 分页根据当前页判断，不能使用查询总数。
     */
    public static function emptyResult(mixed $value): bool
    {
        // 顶层空数组和空值跳过，零及空字符串仍可缓存。
        if (in_array($value, [null, []], true)) {
            return true;
        }
        $kind = get_debug_type($value);
        // 分页只检查已加载集合，禁止委托给自定义集合计数。
        if (in_array($kind, [Paginator::class, LengthAwarePaginator::class], true)) {
            $value = $value->getCollection();
            $kind = $value::class;
        }
        // 仅精确匹配的标准集合可以安全执行空值检查。
        return in_array($kind, [Collection::class, ModelCollection::class], true)
            // 自定义子类留给编码器统一拒绝。
            && $value->isEmpty();
    }

    /**
     * 将整个结果编码为独立字节串，任一成员不兼容时整体跳过。
     * @param mixed $result 用户闭包返回值
     * @param int|null $available 扣除关联及其他条目后的可用字节
     * @return string|null 完整载荷；null 表示不可缓存，合法空值另有编码
     * @prompt 对象身份表和节点计数仅属于本次编码，失败后不得保留用户引用。
     */
    public function encode(mixed $result, ?int $available = null): ?string
    {
        try {
            $remaining = $this->nodes;
            // 本次请求余额不能放宽单条限制。
            $limit = min($available ?? $this->limit, $this->limit);
            $bytes = $limit - strlen('["callback-query",1,"' . $this->verification . '",]');
            self::budget($bytes >= 0);
            // 身份表跨分支共享，拒绝无法保持别名的重复对象。
            $root = $this->capture($result, new SplObjectStorage(), 1, $remaining, $bytes);
            $payload = json_encode(['callback-query', 1, $this->verification, $root], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES, 100);
            CallbackShape::check($payload, $this->verification, $this->nodes, $this->depth, $limit);
            // 每个节点只扣除自身开销，最终以真实长度核对计费公式。
            self::ensure(strlen($payload) === $limit - $bytes);
            // 冷读也必须满足读回约束，禁止发布只能编码却无法恢复的结果。
            $this->read($root, false);
            return $payload;
        } catch (QueryCacheSerializationException|JsonException|ReflectionException $error) {
            // 只按内部预算错误码区分拒绝原因，不记录异常文本或业务值。
            $capacity = $error instanceof QueryCacheSerializationException
                // 其他异常的错误码不能解释为编码预算。
                && $error->getCode() === self::CAPACITY;
            // 计费不足可调整配额，不支持的成员则需改变结果结构。
            QueryCacheManager::record($capacity ? 'callback_capacity' : 'callback_unsupported');
            // 仅返回不可发布信号，调用者继续使用原始结果。
            return null;
        }
    }

    /**
     * 绑定存储目标与本地快照上下文，候选校验不构造结果对象。
     * @param string $payload 已检查外层字节上限的候选
     * @param string $verification 存储目标上的身份摘要
     * @return void
     * @throws QueryCacheSerializationException 校验器与目标不匹配或载荷不可恢复
     * @prompt 错误复用其他查询的校验器也必须在绑定前失败。
     */
    public function validate(string $payload, string $verification): void
    {
        self::ensure($verification === $this->verification);
        $this->validatedRoot($payload);
    }

    /**
     * 验证全部成员后才允许构造模型、集合和分页器。
     * @param string $payload 完整候选快照
     * @return mixed 全新的结果树，包含合法的 null
     * @throws QueryCacheSerializationException 结构、类型或模型定义不兼容
     * @prompt 前半棵树合法时也不得在发现后半棵树损坏前实例化业务对象。
     */
    public function restore(string $payload): mixed
    {
        // 两阶段共用同一棵已检查的树，不重新解析 JSON。
        return $this->read($this->validatedRoot($payload), true);
    }

    /**
     * 在补登记之前完整核对候选，保留无业务对象的节点树。
     * @param string $payload 共享存储中的候选字节
     * @return Node 通过结构和语义检查的根节点
     * @throws QueryCacheSerializationException 候选无法安全复放
     * @prompt 只有最终消费方需要构造对象，补登记直接丢弃返回值。
     */
    public function validatedRoot(string $payload): array
    {
        CallbackShape::check($payload, $this->verification, $this->nodes, $this->depth, $this->limit);
        try {
            // 预检限制包装层和宽度，JSON 只解出普通数组与标量。
            $root = json_decode($payload, true, 100, JSON_THROW_ON_ERROR)[3];
        } catch (JsonException) {
            // 不向外暴露解码器或原始数据的细节。
            throw new QueryCacheSerializationException('Invalid callback JSON.');
        }
        $this->read($root, false);
        return $root;
    }

    /**
     * 递归记录键、值与容器，限制树深和节点数。
     * @param mixed $value 当前原始成员
     * @param SplObjectStorage<object,null> $seen 本次已访问对象
     * @param int $depth 根为一的业务深度
     * @param int $remaining 尚可编码的节点数，按引用跨兄弟分支累计
     * @param int $bytes 扣除外壳及已遍历节点后的剩余字节数
     * @return Node 协议位置数组
     * @throws QueryCacheSerializationException 类型、状态或预算不可接受
     * @throws ReflectionException 成员键无法用于 PHP 引用检查
     * @prompt 在未知对象上不能调用迭代器、序列化方法或访问器。
     */
    private function capture(mixed $value, SplObjectStorage $seen, int $depth, int &$remaining, int &$bytes): array
    {
        self::budget($depth <= $this->depth);
        self::budget(--$remaining >= 0);
        // 每个实际对象只能出现一次，循环与共享身份都拒绝。
        if (is_object($value)) {
            self::ensure(! isset($seen[$value]));
            $seen[$value] = null;
        }
        // 用闭包统一所有子节点的深度递增和全树预算。
        $child = function (mixed $item) use ($seen, $depth, &$remaining, &$bytes): array {
            return $this->capture($item, $seen, $depth + 1, $remaining, $bytes);
        };
        // 先按填充后的长度扣费，超限字符串不生成 Base64 副本。
        if (is_string($value)) {
            // 每三个原始字节形成一组四字节文本，尾组向上取整。
            $bytes -= strlen('["s",""]') + 4 * intdiv(strlen($value) + 2, 3);
            self::budget($bytes >= 0);
            return ['s', base64_encode($value)];
        }
        $kind = get_debug_type($value);
        // 仅允许精确的 stdClass，按键值对保存遍历顺序。
        if (
            // 数组保留原生整数键。
            is_array($value)
            // 对象的数字属性名须按字符串恢复。
            || $kind === stdClass::class
        ) {
            $pairs = [];
            $members = (array) $value;
            // 每个成员至少需要键和值两个节点，超限时不展开任何子树。
            self::budget(count($members) <= intdiv($remaining, 2));
            // 每对占两个括号及一个内部逗号，相邻对之间再加一个逗号。
            $bytes -= strlen('["a",[]]') + max(0, 4 * count($members) - 1);
            self::budget($bytes >= 0);
            foreach ($members as $key => $item) {
                // 必须在递归前拒绝 PHP 引用，不能展开循环引用。
                self::ensure(ReflectionReference::fromArrayElement($members, $key) === null);
                // 对象属性名即使全为数字也不能编码成整数。
                $pairs[] = [$child(is_array($value) ? $key : (string) $key), $child($item)];
            }
            // 空数组与空对象使用独立标记。
            return [is_array($value) ? 'a' : 'o', $pairs];
        }
        // 先匹配本地白名单再碰模型方法，未登记子类整体绕过。
        if ($value instanceof Model) {
            $key = strtolower($value::class);
            self::ensure(isset($this->types[$key]));
            $type = $this->types[$key];
            $this->prepare($type);
            $bytes -= strlen('["m","","",]') + strlen($type) + strlen($this->definitions[$type]);
            self::budget($bytes >= 0);
            // 直接检查原始列，避免 getAttributes 合并自定义转换缓存并修改源模型。
            $attributes = ((array) $value)["\0*\0attributes"];
            // 在逐列检查前排除必定超出节点预算的投影。
            self::budget(count($attributes) <= intdiv($remaining, 2));
            self::columns($attributes);
            // 与仅填入原始列的标准实例比较所有实例状态，包含原值、关联和可见性。
            $expected = clone $this->templates[$type];
            $expected->setRawAttributes($attributes, true);
            self::ensure((array) $expected === (array) $value);
            return ['m', $type, $this->definitions[$type], $child($attributes)];
        }
        // 自定义集合、惰性集合不能退化为普通集合。
        if (in_array($kind, [Collection::class, ModelCollection::class], true)) {
            // 保留具体集合种类，成员键由数组节点承担。
            $type = $kind === Collection::class ? 'base' : 'orm';
            $bytes -= strlen('["c","",]') + strlen($type);
            self::budget($bytes >= 0);
            // all 保留原始键，避免 toArray 提前转换模型。
            $items = $value->all();
            // 额外属性或运行时字符串转义策略无法用集合节点表示。
            self::ensure((array) $value === (array) new $kind($items));
            return ['c', $type, $child($items)];
        }
        // 只读取标准分页器的已加载条目，拒绝自定义路径和隐含链接状态。
        if (in_array($kind, [Paginator::class, LengthAwarePaginator::class], true)) {
            $state = (array) $value;
            // 不允许把业务自定义链接静默改成请求地址。
            self::ensure($state["\0*\0path"] === ($this->path ?? Paginator::resolveCurrentPath()));
            self::ensure($state["\0*\0query"] === []);
            self::ensure($state["\0*\0fragment"] === null);
            self::ensure($value->onEachSide === 3);
            // 附加选项不能静默丢失，也不能交给下一请求的构造器。
            self::ensure(array_diff_key($value->getOptions(), ['path' => true, 'pageName' => true]) === []);
            $length = $kind === LengthAwarePaginator::class;
            // 总数与探测结果不可互推，必须按实际分页类型分别保存。
            $tail = $length ? $value->total() : $value->hasMorePages();
            // 两种分页标签等长，页名和集合分别由子节点计费。
            $bytes -= strlen('["p","simple",,,,,]') + strlen((string) $value->currentPage()) + strlen((string) $value->perPage()) + strlen(json_encode($tail));
            self::budget($bytes >= 0);
            // 简单分页仍保留截断后的集合，不重发探测查询。
            return ['p', $length ? 'length' : 'simple', $value->currentPage(), $value->perPage(), $child($value->getPageName()), $tail, $child($value->getCollection())];
        }
        // 对标量只做无损转换，资源和任意其他类型一律拒绝。
        $node = match (true) {
            // null 独立于缓存未命中。
            $value === null => ['n'],
            // 保留 false 与数字零的区别。
            is_bool($value) => ['b', $value],
            // 避免大整数被 JSON 数字转换。
            is_int($value) => ['i', (string) $value],
            // 网络字节序保留负零。
            is_float($value)
                // 非有限值不参与复放。
                && is_finite($value) => ['f', base64_encode(pack('E', $value))],
            // 不隐式访问未知对象。
            default => throw new QueryCacheSerializationException('Unsupported callback value.'),
        };
        // 剩余标量均是固定大小或平台整数，编码长度有界。
        $bytes -= strlen(json_encode($node, JSON_UNESCAPED_SLASHES));
        self::budget($bytes >= 0);
        return $node;
    }

    /**
     * 两遍共用同一类型判断；验证阶段容器仅返回已校验成员。
     * @param Node $node 已通过结构预检的节点
     * @param bool $build 是否已完成整树验证，可以恢复对象
     * @return mixed 业务值或供父节点验证的临时值
     * @throws QueryCacheSerializationException 非规范数据、非法键或模型定义改变
     * @prompt 所有类选择由本地固定映射决定，不能按载荷触发自动加载。
     */
    private function read(array $node, bool $build): mixed
    {
        $tag = $node[0];
        // 标量在两遍中都须按相同规则恢复，供键和模型列验证。
        if (in_array($tag, ['n', 'b', 'i', 's', 'f'], true)) {
            return self::scalar($node);
        }
        // 数组与对象按插入顺序恢复，每个键在插入前完成类型及冲突检查。
        if (in_array($tag, ['a', 'o'], true)) {
            $items = [];
            foreach ($node[1] as [$keyNode, $item]) {
                // 容器和布尔值不能用作键。
                self::ensure(in_array($keyNode[0], ['i', 's'], true));
                $key = self::scalar($keyNode);
                // PHP 数组会强转规范数字字符串，伪造的字符串键必须拒绝。
                if ($tag === 'a') {
                    // 比较插入前后的真实 PHP 键，禁止字符串变成整数。
                    self::ensure(array_key_first([$key => true]) === $key);
                } else {
                    // stdClass 不能表示带有可见性前缀的属性名。
                    self::ensure(is_string($key));
                    // NUL 前缀会产生非公开属性语义。
                    self::ensure(! str_starts_with($key, "\0"));
                }
                // 即使已有值是 null，也不能被同名字段覆盖。
                self::ensure(! array_key_exists($key, $items));
                $items[$key] = $this->read($item, $build);
            }
            // 只在整树校验后把属性映射转换为普通对象。
            if (
                // 验证阶段始终保留数组。
                $build
                // 数组节点不改变原始类型。
                && $tag === 'o'
            ) {
                return (object) $items;
            }
            return $items;
        }
        // 模型节点只能使用可信模板和标准列。
        if ($tag === 'm') {
            // 未登记的类型不能加载或构造。
            $this->prepare($node[1]);
            // 新部署变更表名或可见性后，旧载荷立即不可用。
            self::ensure($this->definitions[$node[1]] === $node[2]);
            // 属性只能使用有序数组节点。
            self::ensure($node[3][0] === 'a');
            // 在读回前检查每列原始标签，防止对象通过临时值伪装标量。
            foreach ($node[3][1] as [, $column]) {
                // 验证阶段容器可能返回临时值，必须直接限制原始列标签。
                self::ensure(in_array($column[0], ['n', 'b', 'i', 's', 'f'], true));
            }
            $columns = $this->read($node[3], $build);
            self::columns($columns);
            // 不在候选验证期间构造实例。
            if (! $build) {
                return null;
            }
            // 克隆本地已知空模板，不发 retrieved 事件。
            return (clone $this->templates[$node[1]])->setRawAttributes($columns, true);
        }
        // 恢复标准集合，未知类型不得猜测为普通集合。
        if ($tag === 'c') {
            // 只接受本地已知的两种精确类别。
            self::ensure(in_array($node[1], ['base', 'orm'], true));
            // 集合构造器不应收到可执行的迭代器。
            self::ensure($node[2][0] === 'a');
            $items = $this->read($node[2], $build);
            // 分页父节点在验证阶段只需要成员数量。
            if (! $build) {
                return $items;
            }
            // 标记决定集合具体类型，不能按首个元素推断。
            return $node[1] === 'orm' ? new ModelCollection($items) : new Collection($items);
        }
        self::ensure($tag === 'p');
        // 只有分页节点需要可选分页包。
        self::ensure(class_exists(Paginator::class));
        // 总数分页器也必须可用，禁止降级为普通分页。
        self::ensure(class_exists(LengthAwarePaginator::class));
        // 不允许分页器类名参与分派。
        self::ensure(in_array($node[1], ['length', 'simple'], true));
        // 超出当前平台范围的页码可能已被解析为浮点数。
        self::ensure(is_int($node[2]));
        // 页大小也必须能无损进入整数构造参数。
        self::ensure(is_int($node[3]));
        self::ensure($node[2] > 0);
        self::ensure($node[3] > 0);
        // 后续计算分页偏移时不得发生乘法溢出。
        self::ensure($node[2] <= intdiv(PHP_INT_MAX, $node[3]));
        // 只从字符串节点恢复页名。
        self::ensure($node[4][0] === 's');
        // 页条目必须携带原集合类型。
        self::ensure($node[6][0] === 'c');
        $name = self::scalar($node[4]);
        $items = $this->read($node[6], $build);
        // 防止分页器再次切片时静默丢失额外条目。
        self::ensure(count($items) <= $node[3]);
        // 总数与简单分页的下一页标志必须严格区分。
        if ($node[1] === 'length') {
            // 非整数总数不能用于末页计算。
            self::ensure(is_int($node[5]));
            self::ensure($node[5] >= 0);
        } else {
            // 不能把数字零解释为没有下一页。
            self::ensure(is_bool($node[5]));
        }
        // 所有节点验证成功后才能使用当前请求的路径。
        if (! $build) {
            return null;
        }
        // 只在复放阶段解析本次请求路径。
        $options = ['path' => $this->path ?? Paginator::resolveCurrentPath(), 'pageName' => $name];
        // 简单分页必须使用快照中的探测结果，不能按已截断的条数猜测。
        return $node[1] === 'length'
            ? new LengthAwarePaginator($items, $node[5], $node[3], $node[2], $options)
            : (new Paginator($items, $node[3], $node[2], $options))->hasMorePagesWhen($node[5]);
    }

    /**
     * 严格还原标量节点。
     * @param Node $node 结构已验证的标量
     * @return scalar|null 原始标量及合法空值
     * @throws QueryCacheSerializationException 非规范编码或超出平台范围
     * @prompt 浮点必须按字节往返，整数拒绝溢出、前导零及负零文本。
     */
    private static function scalar(array $node): mixed
    {
        // 空值和布尔值已由结构检查限制字面量。
        if (in_array($node[0], ['n', 'b'], true)) {
            // 只有 null 节点没有第二项。
            return $node[1] ?? null;
        }
        // 通过规范十进制往返识别平台溢出。
        if ($node[0] === 'i') {
            $integer = (int) $node[1];
            self::ensure((string) $integer === $node[1]);
            return $integer;
        }
        $bytes = base64_decode($node[1], true);
        self::ensure($bytes !== false);
        // 严格解码仍可接受缺少填充的输入，须重新编码比对。
        self::ensure(base64_encode($bytes) === $node[1]);
        // 字节串无需进一步解释。
        if ($node[0] === 's') {
            return $bytes;
        }
        // 长度已核对才允许读取大端双精度值。
        self::ensure(strlen($bytes) === 8);
        $number = unpack('E', $bytes)[1];
        // 损坏的载荷也不能引入编码端拒绝的非有限浮点数。
        self::ensure(is_finite($number));
        return $number;
    }

    /**
     * 限制模型原始属性为字符串列名和无副作用的标量。
     * @param array $attributes 已投影的原始列
     * @return void
     * @throws QueryCacheSerializationException 非标准列或复杂值
     * @prompt 保留 SQL 别名和无主键投影，禁止把关联对象冒充原始列。
     */
    private static function columns(array $attributes): void
    {
        foreach ($attributes as $name => $value) {
            // 数字下标不代表可信的原始列名。
            self::ensure(is_string($name));
            // 空值也允许作为列值，其余只接受标量。
            self::ensure($value === null
                // 非空时不允许持有对象、资源或数组。
                || is_scalar($value));
        }
    }

    /**
     * 标记捕获过程中首次耗尽的结构或字节预算。
     * @param bool $fits 当前节点是否仍在预算内
     * @return void
     * @throws QueryCacheSerializationException 预算已耗尽
     * @prompt 由编码入口统一计数，禁止在每层递归重复计费。
     */
    private static function budget(bool $fits): void
    {
        // 及时终止，避免继续分配后续子节点。
        if (! $fits) {
            throw new QueryCacheSerializationException('Callback budget exceeded.', self::CAPACITY);
        }
    }

    /**
     * 将协议不变量失败转换为同一类无业务信息的异常。
     * @param bool $valid 当前约束是否成立
     * @return void
     * @throws QueryCacheSerializationException 当前快照不适用
     * @prompt 不使用可被关闭的 PHP assert，避免生产与测试语义不同。
     */
    private static function ensure(bool $valid): void
    {
        // 任一节点无效都终止整个结果的处理。
        if (! $valid) {
            throw new QueryCacheSerializationException('Incompatible callback result.');
        }
    }
}
