<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query;

use Hyperf\Contract\ConfigInterface;
use Hyperf\ModelCache\Exception\QueryCacheConfigurationException;
use Hyperf\ModelCache\Query\Store\AtomicQueryCacheStore;
use Hyperf\ModelCache\Query\Store\CallbackQueryStore;
use Hyperf\ModelCache\Query\Store\QueryCacheStore;
use Hyperf\ModelCache\Query\Store\RedisQueryCacheStore;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Throwable;

/**
 * 统一解析查询缓存配置；只有选定共享存储后才检查其运行环境。
 * @internal
 * @phpstan-type QueryConfig array{
 *     enabled: true, context: bool, store: string|null, mode: 'basic'|'atomic', namespace: string,
 *     ttl: positive-int, metadata_wait_ms: positive-int, load_lease_ms: positive-int,
 *     max_result_bytes: positive-int, max_context_bytes: positive-int,
 *     max_aliases: positive-int, max_tags: positive-int
 * }
 * @phpstan-type CallbackConfig array{query: QueryConfig, max_depth: positive-int, max_nodes: positive-int, model_types: array<string,string>}
 * @prompt 基础模式只支持匿名无标签查询，不能默默忽略调用者的关联要求。
 */
final class QuerySettings
{
    /**
     * 合并发布默认值并校验运行时配置，不将字符串开关或小数期限隐式转换。
     * @param ContainerInterface $container 应用配置所在的容器
     * @return QueryConfig|null 未注册配置或功能关闭时返回 null
     * @throws QueryCacheConfigurationException 启用参数无效、存在未知配置或没有可用缓存层
     * @throws ContainerExceptionInterface 容器中已注册的配置服务无法实例化
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @prompt 常驻进程只复用库内默认值，各应用覆盖项和请求层开关每次重新读取。
     */
    public static function resolve(ContainerInterface $container): ?array
    {
        // 旧应用可能只安装主键缓存；没有配置服务时不启用显式查询缓存。
        if (! $container->has(ConfigInterface::class)) {
            return null;
        }
        $settings = $container->get(ConfigInterface::class);
        return self::policy($settings, false);
    }

    /**
     * 独立解析闭包开关和快照限制，复用 ORM 的存储策略。
     * @param ContainerInterface $container 当前应用容器
     * @return CallbackConfig|null 开启后的策略，未配置或关闭时为空
     * @throws QueryCacheConfigurationException 开关、容量、映射或共享策略无效
     * @throws ContainerExceptionInterface 配置服务初始化失败
     * @throws NotFoundExceptionInterface 配置服务不可用
     * @phpstan-impure
     * @prompt 同一容器的运行时开关可变。关闭时不解析可选后端，类型登记不能触发模型自动加载。
     */
    public static function resolveCallback(ContainerInterface $container): ?array
    {
        // 无配置服务时沿用默认关闭行为。
        if (! $container->has(ConfigInterface::class)) {
            return null;
        }
        $settings = $container->get(ConfigInterface::class);
        $options = $settings->get('model_cache.callback_query', []);
        // 非数组不能合并发布默认值。
        if (! is_array($options)) {
            throw new QueryCacheConfigurationException('Invalid model_cache.callback_query.');
        }
        static $defaults;
        // 只缓存包内默认值，应用选项每次重新读取。
        $defaults ??= (require dirname(__DIR__, 2) . '/publish/model_cache.php')['callback_query'];
        $options += $defaults;
        // 显式 null 和字符串开关都不能被当成关闭或启用。
        if (! is_bool($options['enabled'])) {
            throw new QueryCacheConfigurationException('Invalid model_cache.callback_query.enabled.');
        }
        // 不影响只配置了 ORM 的旧应用。
        if (! $options['enabled']) {
            return null;
        }
        // 未知键往往是拼写错误，不能静默忽略预算设置。
        if (array_diff_key($options, $defaults)) {
            throw new QueryCacheConfigurationException('Unknown model_cache.callback_query option.');
        }
        foreach (['max_depth', 'max_nodes'] as $key) {
            // 允许缩小预算，不能突破已验证的解析器上限。
            if (
                // 排除数字字符串和浮点数。
                ! is_int($options[$key])
                // 至少要能表示根节点。
                || $options[$key] < 1
                // 更深或更宽的树需重新校准内存与解析深度。
                || $options[$key] > $defaults[$key]
            ) {
                throw new QueryCacheConfigurationException("Invalid model_cache.callback_query.$key.");
            }
        }
        $types = $options['model_types'];
        // 只接受本地静态映射，不能调用用户提供的迭代器。
        if (! is_array($types)) {
            throw new QueryCacheConfigurationException('Invalid model_cache.callback_query.model_types.');
        }
        $seen = [];
        foreach ($types as $type => $class) {
            // 短名仅用于查表，真实类型和连接在使用对应节点时再核实。
            if (
                // 数字索引不能作为协议短名。
                ! is_string($type)
                // 空标识不能定位模型。
                || $type === ''
                // 调用者模型固定使用 self。
                || $type === 'self'
                // 允许 item.v1，拒绝路径或命名空间分隔符。
                || strspn($type, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789._-') !== strlen($type)
                // 禁止通过实例或工厂注入模型。
                || ! is_string($class)
                // 排除仅由空白或分隔符组成的类名。
                || trim($class, " \t\r\n\0\x0B\\") === ''
            ) {
                throw new QueryCacheConfigurationException('Invalid model_cache.callback_query.model_types.');
            }
            // PHP 类名大小写不敏感，前导命名空间分隔符也不产生新类型。
            $name = strtolower(ltrim($class, '\\'));
            // 同一类不能对应两种编码。
            if (isset($seen[$name])) {
                throw new QueryCacheConfigurationException('Duplicate model_cache.callback_query.model_types.');
            }
            $seen[$name] = true;
        }
        $query = self::policy($settings, true);
        return ['query' => $query, 'max_depth' => $options['max_depth'], 'max_nodes' => $options['max_nodes'], 'model_types' => $types];
    }

    /**
     * 合并两种查询共享的存储、寿命和容量配置。
     * @param ConfigInterface $settings 当前应用配置
     * @param bool $callback 是否已经通过独立闭包开关检查
     * @return ($callback is true ? QueryConfig : QueryConfig|null) 生效的策略或关闭的 ORM 路径
     * @throws QueryCacheConfigurationException 共享策略无效或没有可用缓存层
     * @prompt 只修改局部数组，禁止在常驻进程中临时切换全局 ORM 开关。
     */
    private static function policy(ConfigInterface $settings, bool $callback): ?array
    {
        $query = $settings->get('model_cache.query', []);
        // 先校验开关类型，避免字符串 false 按 PHP 真值规则意外开启共享读取。
        if (
            // 先确认配置容器可按键访问，避免读取非法下标。
            ! is_array($query)
            // 缺省开关沿用默认值，显式 null 也需校验。
            || (array_key_exists('enabled', $query)
                // 只接受布尔开关，避免字符串误开启缓存。
                && ! is_bool($query['enabled']))
        ) {
            throw new QueryCacheConfigurationException('Invalid model_cache.query.enabled.');
        }
        // 闭包调用已经验证自身开关，只在局部策略中标为生效。
        if ($callback) {
            $query['enabled'] = true;
        }
        // 缺省和显式关闭都不解析可选后端，未配置 Redis 时仍能使用原生 ORM。
        if (! ($query['enabled'] ?? false)) {
            return null;
        }
        // 常驻进程只复用库内默认值，各应用覆盖项和请求层开关每次重新读取。
        static $defaults;
        // 只在首次启用时载入库内默认表，避免把某个应用的运行时覆盖值固化到进程。
        $defaults ??= (require dirname(__DIR__, 2) . '/publish/model_cache.php')['query'];
        $query += $defaults;
        foreach ($query as $key => $value) {
            $valid = match ($key) {
                // 已通过布尔检查且关闭路径已返回，不能再套用正整数限制。
                'enabled' => true,
                // 后续按模式选择存储契约，拼写错误不能静默回退到基础模式。
                'mode' => in_array($value, ['basic', 'atomic'], true),
                // 空命名空间无法表达部署隔离意图，防止多个应用意外共用条目。
                'namespace' => is_string($value)
                    // 先确认类型再剔除纯空白，字符串零仍是可用标识。
                    && trim($value) !== '',
                // null 表示仅请求层；指定共享层时必须提供可交给容器解析的服务名。
                'store' => $value === null
                    // 容器只按服务名解析，不能直接传入对象。
                    || (is_string($value)
                        // 空白名称不能被误当成关闭共享层。
                        && trim($value) !== ''),
                // 秒数换算成纳秒后还要加上当前单调时钟，提前拒绝溢出的截止时间。
                'ttl' => is_int($value)
                    // 结果需要有可复用的正寿命。
                    && $value > 0
                    // 预留当前时间占用的整数空间，再按秒计算上限。
                    && $value <= intdiv(PHP_INT_MAX - hrtime(true), 1000000000),
                // 租期和等待时间都以毫秒配置，沿用秒级倍率会错误缩小可用范围。
                'load_lease_ms', 'metadata_wait_ms' => is_int($value)
                    // 零或负数会令预留或等待立即结束。
                    && $value > 0
                    // 毫秒转为纳秒后仍要容纳绝对截止时间。
                    && $value <= intdiv(PHP_INT_MAX - hrtime(true), 1000000),
                // 剩余配置是容量上限，只允许默认表中已有的键，避免拼错限额后继续运行。
                default => isset($defaults[$key])
                    // 字节数与关联个数不能接受小数或数字字符串。
                    && is_int($value)
                    // 容量至少允许一个单位，关闭功能应使用显式开关。
                    && $value > 0,
            };
            // 报错只定位配置项，服务名等部署信息不应出现在异常消息中。
            if (! $valid) {
                throw new QueryCacheConfigurationException("Invalid model_cache.query.{$key}.");
            }
        }
        $query['context'] = $settings->get('model_cache.context.enabled', false);
        // 开启查询缓存至少需要一个实际可写的层，否则成功读取会掩盖配置失效。
        if (
            // 请求层必须明确开启或关闭。
            ! is_bool($query['context'])
            // 关闭本地缓存后还需核对是否存在共享层。
            || (! $query['context']
                // 两层同时缺失会让已启用的查询缓存无法存储结果。
                && $query['store'] === null)
        ) {
            throw new QueryCacheConfigurationException('Check model_cache.context.enabled and model_cache.query.store.');
        }
        return $query;
    }

    /**
     * 为闭包查询选择后端，原子模式要求显式声明支持不透明快照。
     * @param ContainerInterface $container 当前应用容器
     * @param QueryConfig $config 已校验的查询配置
     * @return QueryCacheStore|CallbackQueryStore|null 基础后端、兼容的原子后端或仅请求层
     * @throws QueryCacheConfigurationException 服务不兼容或环境不满足要求
     * @throws NotFoundExceptionInterface 缺少 Redis 配置服务
     * @throws ContainerExceptionInterface 容器无法提供 Redis 配置
     * @prompt 双接口适配器按配置模式判定，旧 ORM 后端无需实现新契约。
     */
    public static function callbackStore(ContainerInterface $container, array $config): QueryCacheStore|CallbackQueryStore|null
    {
        $store = self::store($container, $config);
        // 只有实际选择原子模式时才检查补登记能力，不向旧后端探测写入。
        if (
            // 仅请求层没有共享适配器。
            $store !== null
            // 基础后端只需原样读写字节。
            && $config['mode'] === 'atomic'
            // 未声明能力的适配器继续只服务旧 ORM 路径。
            && ! $store instanceof CallbackQueryStore
        ) {
            throw new QueryCacheConfigurationException('Callback queries require a CallbackQueryStore in atomic mode.');
        }
        return $store;
    }

    /**
     * 按声明模式校验适配器能力，避免原子操作被静默降级成普通读写。
     * @param ContainerInterface $container 提供适配器及 Redis 总开关的容器
     * @param QueryConfig $config 已经 resolve 校验的配置
     * @return QueryCacheStore|AtomicQueryCacheStore|null 仅请求缓存时无需共享后端
     * @throws QueryCacheConfigurationException 服务解析失败、接口不兼容或 Redis 环境不满足要求
     * @throws NotFoundExceptionInterface 校验 Redis 开关时缺少配置服务
     * @throws ContainerExceptionInterface 校验 Redis 开关时配置服务无法实例化
     * @prompt 第三方工厂可抛出不同类型的异常，统一报告配置路径，避免暴露连接信息。
     */
    public static function store(ContainerInterface $container, array $config): QueryCacheStore|AtomicQueryCacheStore|null
    {
        // 仅请求层无需共享连接，不能因为未注册适配器而阻止应用启动。
        if ($config['store'] === null) {
            return null;
        }
        // 第三方工厂可抛出不同类型的异常，统一报告配置路径，避免暴露连接信息。
        try {
            $store = $container->get($config['store']);
        } catch (Throwable) {
            // 工厂异常可能包含连接信息，统一转换后只保留可操作的配置路径。
            throw new QueryCacheConfigurationException('Cannot resolve model_cache.query.store.');
        }
        // 两个接口彼此独立，按显式模式选择需要检查的契约。
        if ($config['mode'] === 'atomic' ? ! $store instanceof AtomicQueryCacheStore : ! $store instanceof QueryCacheStore) {
            throw new QueryCacheConfigurationException('Incompatible model_cache.query.store and model_cache.query.mode.');
        }
        // 只有 Redis 实现依赖服务器版本、客户端选项和淘汰策略，其他后端有自己的契约。
        if ($store instanceof RedisQueryCacheStore) {
            // 全局禁用 Redis 时先拒绝配置，避免能力探测本身建立连接。
            if ($container->get(ConfigInterface::class)->get('model_cache.redis.enabled', true) !== true) {
                throw new QueryCacheConfigurationException('Redis model_cache.query.store requires model_cache.redis.enabled=true.');
            }
            $store->verify();
        }
        return $store;
    }
}
