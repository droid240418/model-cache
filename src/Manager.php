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

namespace Hyperf\ModelCache;

use DateInterval;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Database\Exception\QueryException;
use Hyperf\Database\Model\Collection;
use Hyperf\Database\Model\Model;
use Hyperf\DbConnection\Collector\TableCollector;
use Hyperf\ModelCache\Exception\CacheException;
use Hyperf\ModelCache\Exception\OperatorNotFoundException;
use Hyperf\ModelCache\Handler\DefaultValueInterface;
use Hyperf\ModelCache\Handler\HandlerInterface;
use Hyperf\ModelCache\Handler\RedisHandler;
use InvalidArgumentException;
use LogicException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\InvalidArgumentException as CacheInvalidArgumentException;
use RedisException;
use RuntimeException;
use Throwable;

use function Hyperf\Support\make;

/**
 * 在传统处理器与增强快照运行时之间分派主键读写，并按模型类型水合。
 * @prompt 未列入增强名单的模型仍依赖上游处理器；分别验证两条路径的负缓存。
 */
class Manager
{
    private ?Runtime $runtime = null;
    /**
     * @var HandlerInterface[]
     */
    protected array $handlers = [];

    protected LoggerInterface $logger;

    protected TableCollector $collector;

    /**
     * 解析模型名单与缓存开关并为适用连接创建处理器。
     * @param ContainerInterface $container 提供应用服务的依赖容器
     * @return void
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheException 主键缓存处理器不接受本次操作或数据格式
     * @throws InvalidArgumentException 缓存开关、模型名单或数据库配置无效
     * @prompt 不同数据库可选择不同处理器，关闭 Redis 或遇到不支持的驱动时不能实例化 Redis 客户端。
     */
    public function __construct(protected ContainerInterface $container)
    {
        $this->logger = $container->get(StdoutLoggerInterface::class);
        $this->collector = $container->get(TableCollector::class);

        $config = $container->get(ConfigInterface::class);
        $options = $config->get('model_cache', []);
        foreach (['context', 'redis'] as $layer) {
            // 字符串 'false' 在 PHP 中为真，拒绝非布尔开关，避免意外启用缓存层。
            if (
                // 未配置开关时沿用现有默认行为，不访问缺失下标。
                isset($options[$layer]['enabled'])
                // 显式开关只接受布尔值，避免字符串 false 被当成开启。
                && ! is_bool($options[$layer]['enabled'])
            ) {
                throw new InvalidArgumentException('model_cache.' . $layer . '.enabled must be a boolean.');
            }
        }
        // 旧配置没有增强名单，按空名单处理，保留传统处理器路径。
        foreach ($options['models'] ?? [] as $class) {
            // 运行时直接实例化模型并读取 ORM 元数据，错误的类名应在注册时暴露。
            if (
                // 先要求类名字符串，避免对象或数组进入继承检查。
                ! is_string($class)
                // 加载器依赖 ORM 元数据，不能接受普通 PHP 类。
                || ! is_subclass_of($class, Model::class)
            ) {
                throw new InvalidArgumentException('Cache models must be ORM model class names.');
            }
        }
        // 仅增强模型需要完整列清单和作用域判断，避免传统应用被迫安装这两项服务。
        if ($options['models'] ?? []) {
            // 默认按 MySQL 表结构核对快照，不能仅凭缓存中已有的字段判断完整性。
            $metadata = $container->get($options['metadata_provider'] ?? \Hyperf\ModelCache\Metadata\MySqlMetadataProvider::class);
            // 未指定隔离策略时采用保守判断，无法确定作用域的读取可绕过缓存。
            $scopes = $container->get($options['scope_provider'] ?? \Hyperf\ModelCache\Metadata\SafeScopeProvider::class);
            // 完整行加载器与隔离策略成对注入，确保快照来自已核对列结构的读取。
            $this->runtime = new Runtime($options, new CompleteRowLoader($metadata), $scopes);
        }
        // 处理器按连接注册，缺少整个数据库配置时直接报错，避免所有读取都静默回源。
        if (! $config->has('databases')) {
            throw new InvalidArgumentException('config databases is not exist!');
        }

        foreach ($config->get('databases') as $key => $item) {
            // 旧配置默认启用 Redis 并按 MySQL 处理。显式关闭或连接指向 Manticore 时跳过工厂，避免创建客户端。
            if (
                // 显式关闭共享层时不创建任何连接处理器。
                ($options['redis']['enabled'] ?? true) === false
                // 搜索连接不走关系模型主键缓存，缺省驱动沿用 MySQL。
                || ($item['driver'] ?? 'mysql') === 'manticore'
            ) {
                continue;
            }
            // 每个连接可独立替换处理器；未指定时沿用 Redis Hash 的存储格式。
            $handlerClass = $item['cache']['handler'] ?? RedisHandler::class;
            // 即使没有缓存配置，也要传入连接名，让默认键前缀区分不同数据库。
            $config = new Config($item['cache'] ?? [], $key);

            /** @var HandlerInterface $handler */
            $handler = make($handlerClass, ['config' => $config]);

            $this->handlers[$key] = $handler;
        }
    }

    /**
     * 按模型名单选择完整快照或传统主键处理器。
     * Fetch a model from cache.
     * @param int|string $id 主键值
     * @param class-string<Model> $class 目标模型类名
     * @return Model|null 水合后的目标模型，记录缺失时为 null
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws CacheException 主键缓存处理器不接受本次操作或数据格式
     * @throws QueryException 数据库执行模型查询失败
     * @throws LogicException 连接、列清单或属性类型不满足完整行要求
     * @throws RuntimeException 请求任务取消、等待超时或快照写入失败
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @prompt 首次未命中与已确认缺失都会得到空值。用连续两次查询的 SQL 次数区分这两条路径。
     */
    public function findFromCache($id, string $class): ?Model
    {
        // 名单内模型的单查也走批量快照入口，便于与同一请求中的批查共享加载结果。
        if ($this->runtime?->supports($class)) {
            $instance = new $class();
            $name = \Hyperf\ModelCache\Metadata\ModelConnection::name($instance);
            // 没有共享处理器时仍可使用请求缓存，由运行时判断作用域和事务是否允许复用。
            $data = $this->runtime->snapshots($instance, [$id], $this->handlers[$name] ?? null);
            // 运行时已处理未命中，null 表示查无此行。真实属性每次重新水合，避免调用方共享可变模型。
            return $data[(string) $id] === null ? null : $instance->newFromBuilder($data[(string) $id]);
        }
        $instance = new $class();
        $name = $instance->getConnectionName();
        $primaryKey = $instance->getKeyName();

        // 传统模型按连接选择处理器。没有注册时跳过缓存读写，直接走末尾的数据库查询。
        if ($handler = $this->handlers[$name] ?? null) {
            // 使用同一连接的模板展开物理键，避免相同表和主键跨连接命中。
            $key = $this->getCacheKey($id, $instance, $handler->getConfig());
            $data = $handler->get($key);
            // 非空属性表示已有记录，按连接配置补齐缺列后水合，保留缓存中显式写入的 null。
            if ($data) {
                // 补列必须发生在水合之前，让模型事件看到与读取契约一致的完整属性。
                return $instance->newFromBuilder(
                    $this->getAttributes($handler->getConfig(), $instance, $data)
                );
            }

            // Fetch it from database, because it not exists in cache handler.
            // 只有 null 表示键未命中。空数组是已确认缺行的标记，宽松判断会让不存在的主键反复查库。
            if ($data === null) {
                // 从模型创建新查询以保留作用域，按实际主键列只读取首条匹配记录。
                $model = $instance->newQuery()->where($primaryKey, '=', $id)->first();
                // 找到记录时按实体寿命回填原始属性，避免序列化过滤隐藏列或混入关联数据。
                if ($model) {
                    $ttl = $this->getCacheTTL($instance, $handler);
                    // 缓存保存原始属性，当前调用仍返回刚查到的模型，避免重复触发水合事件。
                    $handler->set($key, $this->formatModel($model), $ttl);
                } else {
                    // 缺行使用独立的负缓存寿命，限制重复回源，同时为后续插入的记录保留重新查询的机会。
                    $ttl = $handler->getConfig()->getEmptyModelTtl();
                    // 由处理器决定缺行标记是否携带主键，兼容后续批读识别。
                    $handler->set($key, $this->defaultValue($handler, $id), $ttl);
                }
                return $model;
            }

            // It not exists in cache handler and database.
            // 负缓存命中直接结束，既不构造空模型，也不因重复读取延长缺行标记的寿命。
            return null;
        }

        // 缺少处理器只影响缓存可用性，仍需查询数据库，不能把配置缺失当成记录不存在。
        $this->logger->alert('Cache handler not exist, fetch data from database.');
        // 直接返回 ORM 的可空结果，无处理器时也保留模型作用域。
        return $instance->newQuery()->where($primaryKey, '=', $id)->first();
    }

    /**
     * 合并缓存命中和批量回源的结果，忽略缺失主键。
     * Fetch many models from cache.
     * @param array<int|string> $ids 要处理的模型主键集合
     * @param class-string<Model> $class 目标模型类名
     * @return Collection<int, Model> 已水合的模型集合
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws CacheException 主键缓存处理器不接受本次操作或数据格式
     * @throws QueryException 数据库执行模型查询失败
     * @throws LogicException 连接、列清单或属性类型不满足完整行要求
     * @throws RuntimeException 请求任务取消、等待超时或快照写入失败
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws Throwable 自定义作用域、模型水合或事件监听器失败时传播原异常
     * @throws OperatorNotFoundException 批量读取或增量操作未注册对应的 Lua 操作器
     * @prompt 批量请求可能混有重复 ID 和缺失行。核对去重、返回顺序与负缓存，容器解析失败时不能返回空集合。
     */
    public function findManyFromCache(array $ids, string $class): Collection
    {
        // 增强路径按主键返回完整快照，不能再套用传统处理器的占位字段解析规则。
        if ($this->runtime?->supports($class)) {
            $instance = new $class();
            // 空输入仍保留模型自定义集合类型，同时省去连接解析与列清单查询。
            if (! $ids) {
                return $instance->newCollection();
            }
            $name = \Hyperf\ModelCache\Metadata\ModelConnection::name($instance);
            // 没有共享层时仍将整批交给运行时，以便合并请求内重复的主键读取。
            $data = $this->runtime->snapshots($instance, $ids, $this->handlers[$name] ?? null);
            $models = [];
            // 与运行时采用相同的字符串主键，按首次出现的顺序返回，1 和 '1' 只水合一次。
            foreach (array_unique(array_map(strval(...), $ids)) as $id) {
                // 缺行占位只供缓存判断使用，不应在模型集合中留下 null 元素。
                if ($data[$id] !== null) {
                    $models[] = $instance->newFromBuilder($data[$id]);
                }
            }
            return $instance->newCollection($models);
        }
        // 传统入口直接返回基础集合，避免实例化模型或向处理器发送空键列表。
        if (count($ids) === 0) {
            return new Collection([]);
        }

        $instance = new $class();
        $name = $instance->getConnectionName();
        $primaryKey = $instance->getKeyName();

        // 先批读当前连接的缓存，再合并查询遗漏的主键，避免逐条触发数据库往返。
        if ($handler = $this->handlers[$name] ?? null) {
            $keys = [];
            foreach ($ids as $id) {
                // 与单查复用键模板，保证批量读取能识别单条回填的结果。
                $keys[] = $this->getCacheKey($id, $instance, $handler->getConfig());
            }
            // 批读可能省略未命中的位置，不能用返回下标反推输入 ID。
            $data = $handler->getMultiple($keys);
            $items = [];
            // fetchIds 记录缓存已经回答的主键，包含已确认缺行的 ID；items 只收集真实记录。
            $fetchIds = [];
            foreach ($data as $item) {
                // 先识别负缓存，因为占位数据也可能携带主键，按普通行处理会生成不存在的模型。
                if (
                    // 先确认处理器提供负缓存识别方法。
                    $handler instanceof DefaultValueInterface
                    // 只有识别为缺行的占位才跳过模型水合。
                    && $handler->isDefaultValue($item)
                ) {
                    $fetchIds[] = $handler->getPrimaryValue($item);
                    continue;
                }

                // 无主键的结果无法对应到请求项，留给下方差集回源，避免把属性分配给错误模型。
                if (isset($item[$primaryKey])) {
                    // 支持占位协议的处理器也可能在正常行中加入内部字段，水合前必须剥离。
                    if ($handler instanceof DefaultValueInterface) {
                        $item = $handler->clearDefaultValue($item);
                    }
                    $items[] = $item;
                    $fetchIds[] = $item[$primaryKey];
                }
            }

            // Get ids that not exist in cache handler.
            $targetIds = array_diff($ids, $fetchIds);
            // 正负缓存已覆盖全部输入时跳过 SQL；其余主键共用一次 whereIn 查询。
            if ($targetIds) {
                // 差集中的主键一次取回，沿用模型作用域，不能为了补缓存绕过行过滤。
                /** @var Collection<int, Model> $models */
                $models = $instance->newQuery()->whereIn($primaryKey, $targetIds)->get();
                // SQL 结果不保证输入顺序，也不包含缺行。按主键建索引后才能逐个决定回填内容。
                $dictionary = $models->getDictionary();
                $ttl = $this->getCacheTTL($instance, $handler);
                // 一批可能同时包含存在和缺失的行，缺行使用处理器单独配置的期限。
                $emptyTtl = $handler->getConfig()->getEmptyModelTtl();
                foreach ($targetIds as $id) {
                    // 按目标主键生成键，不能按数据库返回位置写入，否则缺行会使后续记录错位。
                    $key = $this->getCacheKey($id, $instance, $handler->getConfig());
                    // 仅为数据库实际返回的模型写入原始属性并采用实体寿命。
                    if ($model = $dictionary[$id] ?? null) {
                        // 与单查使用相同的属性格式，保证本批回填的数据随后可由单查水合。
                        $handler->set($key, $this->formatModel($model), $ttl);
                    } else {
                        // 字典缺项表示这次回源没有该行，按处理器约定记录缺失，使用独立的空值寿命。
                        $handler->set($key, $this->defaultValue($handler, $id), $emptyTtl);
                    }
                }

                // 将回源模型还原为原始属性后再合并，让两种来源经过同一补列与排序流程。
                $items = array_merge($items, $this->formatModels($models));
            }
            // 缓存与数据库返回的行可能交错，统一补齐字段并按主键索引，消除两种来源的顺序差异。
            $map = [];
            foreach ($items as $item) {
                // 显式使用行内主键建索引，避免返回数组位置与请求顺序不一致。
                $map[$item[$primaryKey]] = $this->getAttributes($handler->getConfig(), $instance, $item);
            }

            $result = [];
            foreach ($ids as $id) {
                // 传统处理器路径按原输入逐项取值，保留重复 ID 的位置，只跳过没有对应记录的项。
                if (isset($map[$id])) {
                    $result[] = $map[$id];
                }
            }

            // 完成排序后统一交给模型查询水合，保留自定义集合和事件行为。
            return $instance->newQuery()->hydrate($result);
        }

        // 没有处理器时保留原生 whereIn 的集合和顺序语义，不经过上方按输入重排的步骤。
        $this->logger->alert('Cache handler not exist, fetch data from database.');
        // 原输入整体交给数据库筛选，重复主键和顺序遵循原生集合语义。
        return $instance->newQuery()->whereIn($primaryKey, $ids)->get();
    }

    /**
     * 撤销请求主键副本，并删除或推迟删除共享条目。
     * Destroy the models for the given IDs from cache.
     * @param iterable<int|string> $ids 需要撤销的主键序列
     * @param class-string<Model> $class 目标模型类名
     * @return bool 增强路径受理成功或传统处理器删除成功为真，无传统处理器时为假
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws RedisException Redis 命令执行失败或连接中断
     * @prompt 事务内直接删除允许其他请求回填未提交的旧行。检查按连接延迟处理和重复删除。
     */
    public function destroy(iterable $ids, string $class): bool
    {
        // 先撤销请求内旧副本，避免共享层延迟清理时同一请求继续读到写入前的数据。
        \Hyperf\ModelCache\Context\RequestScope::invalidate();
        // 增强模型的删除键必须与快照读取一致，并由事务状态决定何时清理共享层。
        if ($this->runtime?->supports($class)) {
            $instance = new $class();
            // 生成器只能遍历一次，先固定待删主键，延迟到提交时也能取得同一批目标。
            $ids = is_array($ids) ? $ids : iterator_to_array($ids);
            // 提交前删除会让其他请求从数据库读回旧值并重新缓存。此处返回成功只表示已登记。
            if ($instance->getConnection()->transactionLevel() > 0) {
                // 按解析后的连接名登记整批主键，使提交事件只消费自己连接的任务。
                TransactionState::defer(\Hyperf\ModelCache\Metadata\ModelConnection::name($instance), $class, $ids);
                return true;
            }
            // 仅启用请求层时可能没有共享处理器，不应借用其他连接执行删除。
            $handler = $this->handlers[\Hyperf\ModelCache\Metadata\ModelConnection::name($instance)] ?? null;
            // 请求副本已失效，缺少共享层或目标为空时无需发送删除命令。
            if (
                // 仅请求模式没有需要清理的共享处理器。
                ! $handler
                // 空主键列表无需向存储发送无目标的删除命令。
                || ! $ids
            ) {
                return true;
            }
            // 主键先与读取端统一为字符串，再按增强模板展开，防止失效定位到另一组键。
            $keys = array_map(fn ($id) => $this->runtime->redisKey($instance, (string) $id, $handler->getConfig()), $ids);
            // DEL=0 means already absent; cleanup is idempotently successful.
            // 重复清理可能删到零个键，增强路径不以删除数量判断成功；处理器抛出的异常仍向上传播。
            $handler->deleteMultiple($keys);
            return true;
        }
        $instance = new $class();
        $name = $instance->getConnectionName();

        // 传统路径沿用连接的键模板，并原样返回处理器的批删结果，避免改变调用方对 false 的判断。
        if ($handler = $this->handlers[$name] ?? null) {
            $keys = [];
            foreach ($ids as $id) {
                // 传统删除按各连接的键模板逐项展开，与单查和批查共用同一物理地址。
                $keys[] = $this->getCacheKey($id, $instance, $handler->getConfig());
            }

            return $handler->deleteMultiple($keys);
        }

        // 传统连接未注册处理器，无法确认共享键已清理。
        return false;
    }

    /**
     * 对传统缓存执行增量操作，增强快照则整体失效。
     * Increment a column's value by a given amount.
     * @param int|string $id 主键值
     * @param string $column 目标字段名
     * @param int|float $amount 数值变化量，允许负数
     * @param class-string<Model> $class 目标模型类名
     * @return bool 成功处理时为真，传统缓存缺失时为假
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws OperatorNotFoundException 批量读取或增量操作未注册对应的 Lua 操作器
     * @prompt 完整快照必须整体失效；传统处理器也不能为不存在的键创建只有一个数字字段的记录。
     */
    public function increment($id, $column, $amount, string $class): bool
    {
        // 单列增量无法证明其他字段仍与数据库一致，增强路径失效整行，并复用事务延迟清理。
        if ($this->runtime?->supports($class)) {
            return $this->destroy([$id], $class);
        }
        $instance = new $class();
        $name = $instance->getConnectionName();

        // 传统缓存的数值更新依赖连接自己的存储格式，只能交给对应处理器。
        if ($handler = $this->handlers[$name] ?? null) {
            // 先按模型和连接确定实体键，再检查存在性，避免误改其他表的同名字段。
            $key = $this->getCacheKey($id, $instance, $handler->getConfig());
            // 缺键时直接递增可能创建只有数值列的残缺记录，留给下一次读取从数据库重建。
            if ($handler->has($key)) {
                return $handler->incr($key, $column, $amount);
            }

            return false;
        }

        // 数据库更新由调用方负责，缓存处理器缺失时不能再执行一次 SQL 补偿。
        $this->logger->alert('Cache handler not exist, increment failed.');
        return false;
    }

    /**
     * 提取模型原始属性，保留对外隐藏字段。
     * @param Model $model 提供表名、主键及连接信息的模型
     * @return array 模型的底层属性映射
     * @prompt 隐藏字段、访问器与 JSON 转换属于展示层，使用底层属性保证后续模型能重新应用转换。
     */
    public function formatModel(Model $model): array
    {
        return $model->getAttributes();
    }

    /**
     * 按迭代顺序提取各模型的原始属性。
     * @param iterable<Model> $models 参与本次处理的模型集合
     * @return list<array> 每个模型对应一份属性映射
     * @prompt 隐藏字段、访问器与 JSON 转换属于展示层，使用底层属性保证后续模型能重新应用转换。
     */
    public function formatModels($models): array
    {
        $result = [];
        foreach ($models as $model) {
            $result[] = $this->formatModel($model);
        }

        return $result;
    }

    /**
     * 优先使用模型指定的寿命，省略时读取处理器配置。
     * @param Model $instance 用于解析寿命覆盖值的模型实例
     * @param HandlerInterface $handler 当前连接的缓存处理器
     * @return DateInterval|int 正常实体的缓存时间间隔或秒数
     * @prompt 模型可单独控制正常记录的寿命；只有 null 才回退至连接配置，缺失记录另有期限。
     */
    protected function getCacheTTL(Model $instance, HandlerInterface $handler): DateInterval|int
    {
        // 仅实现缓存契约的模型能单独指定寿命，普通模型统一采用连接配置。
        if ($instance instanceof CacheableInterface) {
            // null 表示继承默认值，显式返回的 0 仍应原样交给处理器。
            return $instance->getCacheTTL() ?? $handler->getConfig()->getTtl();
        }
        // 普通模型没有自定义寿命入口，直接采用所属连接的实体期限。
        return $handler->getConfig()->getTtl();
    }

    /**
     * 按前缀、表、主键列和主键值展开传统键模板。
     * @param int|string $id 主键值
     * @param Model $model 提供表名、主键及连接信息的模型
     * @param Config $config 当前连接的缓存策略
     * @return string 当前实体的物理缓存键
     * @prompt 一条记录的读取和删除必须展开完全相同的模板，保留前缀、表、主键列、值的顺序。
     */
    protected function getCacheKey($id, Model $model, Config $config): string
    {
        // mc:$prefix:m:$model:$pk:$id
        // 模板占位顺序同时约束读、写和清理，前缀与表名共同隔离同值主键。
        return sprintf(
            $config->getCacheKey(),
            $config->getPrefix(),
            $model->getTable(),
            $model->getKeyName(),
            $id
        );
    }

    /**
     * 按配置合并数据表默认值，以已缓存字段为准。
     * @param Config $config 当前连接的缓存策略
     * @param Model $model 提供表名、主键及连接信息的模型
     * @param array $data 处理器返回的原始字段或标记
     * @return array 可交给模型水合的属性
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @prompt 新列可用数据库默认值补齐，已有字段即使为 null 也不能被默认值覆盖。
     */
    protected function getAttributes(Config $config, Model $model, array $data)
    {
        // 未启用补列时保留缓存原貌，避免额外读取表结构或引入查询未返回的字段。
        if (! $config->isUseDefaultValue()) {
            return $data;
        }

        $connection = $model->getConnectionName();
        // 表结构按物理表名登记，先拼接连接前缀再取默认值，避免取到其他表的列定义。
        $defaultData = $this->collector->getDefaultValue(
            $connection,
            $this->getPrefix($connection) . $model->getTable()
        );
        // 默认值只填补缺少的列，已有列即使为 null 也要覆盖表默认值。
        return array_replace($defaultData, $data);
    }

    /**
     * 读取连接配置里的物理表前缀。
     * @param string $connection 配置中的数据库连接名
     * @return string 未配置时为空串
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @prompt 元数据查询使用数据库表前缀，不要将 Redis 键前缀拼进表名。
     */
    protected function getPrefix(string $connection): string
    {
        // 以模型实际连接读取表前缀，未配置时转为空串以保持逻辑表名。
        return (string) $this->container->get(ConfigInterface::class)->get('databases.' . $connection . '.prefix');
    }

    /**
     * 根据处理器能力选择负缓存表示。
     * @param mixed $handler 当前连接的缓存处理器
     * @param mixed $primaryValue 记录缺失的主键值
     * @return array 传统缺失标记或空数组
     * @prompt 完整快照使用空数组表示缺失，避免将旧处理器的内部占位列水合为真实实体。
     */
    protected function defaultValue(mixed $handler, mixed $primaryValue): array
    {
        // 完整快照协议固定用空数组表示缺行，即使同时支持传统占位接口也不能写入额外字段。
        if ($handler instanceof \Hyperf\ModelCache\Handler\CompleteSnapshotHandler) {
            return [];
        }
        // 传统批读靠占位中的主键识别哪些 ID 已经查过，避免把负缓存再次列入回源差集。
        if ($handler instanceof DefaultValueInterface) {
            return $handler->defaultValue($primaryValue);
        }

        // 其他处理器沿用空数组，单查时可与表示未命中的 null 区分。
        return [];
    }
}
