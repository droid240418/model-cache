<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query\Store;

use Closure;
use Hyperf\ModelCache\Exception\QueryCacheConfigurationException;
use Hyperf\ModelCache\Exception\QueryCacheInvalidArgumentException;
use Hyperf\ModelCache\Exception\QueryCacheKeyConflictException;
use Hyperf\ModelCache\Exception\QueryCacheSerializationException;
use Hyperf\ModelCache\Exception\QueryCacheStorageException;
use Random\RandomException;
use Redis;
use RedisCluster;
use Throwable;
use TypeError;

/**
 * Redis 8 原子适配器。每次脚本调用独占一个连接，等待、解码和数据库回源期间不占用连接。
 * @phpstan-type ScriptArgs array{token?:string,refresh?:bool,leaseMs?:int,validatedToken?:string,bindings?:array<string,string>,versions?:array<string,string>,ttl?:int}
 * @prompt 两次登记调用之间可能换代，校验后必须复核令牌，及时归还连接。
 */
final class RedisQueryCacheStore implements AtomicQueryCacheStore
{
    private readonly string $script;
    private bool $verified = false;

    /**
     * 预读随包发布的 Lua 源码，延迟到校验或执行时再借用客户端。
     * @param Closure(Closure):mixed $withClient 将独占的 Redis 或 RedisCluster 传给操作，原样返回结果并在 finally 归还连接
     * @return void
     * @throws TypeError 无法读取随包发布的脚本
     * @prompt 脚本随包发布，构造时读取源码；客户端必须按次借还，不能跨协程保存实例。
     */
    public function __construct(private readonly Closure $withClient)
    {
        $this->script = file_get_contents(__DIR__ . '/query.lua');
    }

    /**
     * 每个适配器实例首次使用时检查所有主节点，拓扑或策略变化后需重新构造实例。
     * @return void
     * @throws QueryCacheConfigurationException 无法核实版本、淘汰策略、命令权限或客户端选项
     * @prompt 每个主节点都可能持有目标槽。单机使用占位值执行一次无路由参数的检查。
     */
    public function verify(): void
    {
        // 已验证的适配器不重复扫描集群；每次借出的客户端选项仍由 execute 单独检查。
        if ($this->verified) {
            return;
        }
        try {
            $valid = ($this->withClient)(static function (Redis|RedisCluster $client): bool {
                // 每个主节点都可能持有目标槽。单机使用占位值执行一次无路由参数的检查。
                $nodes = $client instanceof RedisCluster ? $client->_masters() : [null];
                foreach ($nodes as $node) {
                    $args = ['CONFIG', 'GET', 'maxmemory-policy'];
                    // Cluster 的管理命令没有业务键可路由，显式指定主节点才能验证所有槽的运行条件。
                    if ($client instanceof RedisCluster) {
                        $policy = $client->rawCommand($node, ...$args);
                        $info = $client->info($node, 'server');
                    } else {
                        // 单机命令不接收路由参数，传入节点占位值会改变命令内容。
                        $policy = $client->rawCommand(...$args);
                        $info = $client->info('server');
                    }
                    // 淘汰整个范围会同时丢失在途许可；字段级期限和 HSETEX 还要求 Redis 8 以上。
                    if (
                        // 淘汰可能使在途许可和绑定一起消失，无法确认策略时也要拒绝。
                        ($policy[1] ?? null) !== 'noeviction'
                        // 字段到期写入依赖 Redis 8，版本缺失按不支持处理。
                        || version_compare($info['redis_version'] ?? '0', '8.0.0', '<')
                    ) {
                        return false;
                    }
                }
                // 至少验证过一个节点才检查客户端原始读写能力，空拓扑不能被当成全员通过。
                return $nodes !== []
                    // 节点策略合格后再检查客户端是否会隐式改写键或数据。
                    && self::raw($client);
            });
        } catch (Throwable) {
            // 借用失败和权限不足都意味着前提未被证实，统一报告配置错误，避免暴露连接信息。
            $valid = false;
        }
        // 只有明确通过才记住验证结果，连接失败或节点列表为空时禁止启用。
        if ($valid !== true) {
            throw new QueryCacheConfigurationException('model_cache.query.store requires raw Redis 8+, INFO, CONFIG GET and noeviction on every primary.');
        }
        $this->verified = true;
    }

    /**
     * 稳定命中直接读取；补登记先校验快照，再由脚本复核代次并合并关联。
     * @param QueryTarget $target 查询身份及请求的关联
     * @param bool $refresh 是否接管旧加载并强制重新读取
     * @param int $leaseMs 冷读预留的毫秒数
     * @return LoadDecision 命中、取得加载许可或竞争中需要重试
     * @throws QueryCacheKeyConflictException 名称已归属另一个指纹
     * @throws QueryCacheInvalidArgumentException 目标无效或关联超限
     * @throws QueryCacheSerializationException 候选快照未通过解码校验
     * @throws QueryCacheConfigurationException Redis 配置不满足协议
     * @throws QueryCacheStorageException 脚本失败、响应异常或元数据超限
     * @throws RandomException 系统无法为加载许可生成随机令牌
     * @prompt 稳定命中只需一次脚本；新增名称或标签时先解码候选，再以原令牌复核，避免并发刷新串代。
     */
    public function acquire(QueryTarget $target, bool $refresh, int $leaseMs): LoadDecision
    {
        // 将随机令牌转为固定长度文本，便于脚本在并发发布与释放时核对加载者身份。
        $token = bin2hex(random_bytes(16));
        $args = compact('token', 'refresh', 'leaseMs');
        $result = $this->execute('acquire', $target, $args);
        // 补登记前先验证候选快照，避免为不可复放的结果占用名称或标签。
        if ($result[0] === 'candidate') {
            // PHP 校验版本、字段和分页形状。两次借用之间允许其他请求刷新或删除。
            $target->validateRegistration($result[2]);
            $args['validatedToken'] = $result[1];
            $result = $this->execute('acquire', $target, $args);
        }
        return match ($result[0]) {
            // 在途许可属于其他加载者，由协调器决定等待期限，本次不能发布。
            'busy' => LoadDecision::busy(),
            // 固定预留时的关联版本；回源期间发生失效时，旧许可不能覆盖新状态。
            'load' => LoadDecision::load(new LoadPermit($target, $token, $result[1], $result[2], $leaseMs)),
            // 仅传回剩余寿命及已确认的关联，避免提升到请求层时续期或漏掉别名。
            'hit' => LoadDecision::hit(new StoredSnapshot($result[4], $result[3], array_keys($result[1]), array_keys($result[2]))),
            // 有效名称已归属其他指纹，禁止用本次 SQL 的结果抢占原绑定。
            'conflict' => throw new QueryCacheKeyConflictException('Query cache name already assigned to another query.'),
            // 两类关联都受单条配额约束，调用方必须减少关联数量后再试。
            'max_aliases', 'max_tags' => throw new QueryCacheInvalidArgumentException('Exceeded ' . $result[0] . '.'),
            // 后端元数据空间不足无法保证登记，和调用参数超限分开上报。
            'metadata_capacity' => throw new QueryCacheStorageException('acquire', 'metadata_capacity'),
            // 未知响应无法证明持有许可，不能按普通未命中回填。
            default => throw new QueryCacheStorageException('acquire', 'response'),
        };
    }

    /**
     * 把预留时的全部关联版本交给脚本核对，载荷以独立二进制参数传入。
     * @param LoadPermit $permit 本次回源取得的加载许可
     * @param string $payload 已编码的完整查询快照
     * @param int $ttlSeconds 从发布时开始计算的结果寿命（秒）
     * @return PublishResult 脚本确认的发布结果或明确的拒绝原因
     * @throws QueryCacheInvalidArgumentException 许可的范围或指纹格式错误
     * @throws QueryCacheConfigurationException 客户端或主节点配置不兼容
     * @throws QueryCacheStorageException 操作失败或响应无法识别
     * @prompt SQL 返回时许可可能已过期，只有令牌、名称和标签版本都匹配才允许发布。
     */
    public function publish(LoadPermit $permit, string $payload, int $ttlSeconds): PublishResult
    {
        $result = $this->execute('publish', $permit->target, [
            'token' => $permit->token, 'bindings' => $permit->bindings,
            'versions' => $permit->tagVersions, 'ttl' => $ttlSeconds,
        ], $payload);
        // 未知响应可能来自不同版本的脚本，不能当成未发布，也不能据此提升到请求层。
        foreach (PublishResult::cases() as $status) {
            // 只有协议枚举内的结果可交给协调器决定是否提升请求副本。
            if ($status->name === $result[0]) {
                return $status;
            }
        }
        throw new QueryCacheStorageException('publish', 'response');
    }

    /**
     * 按令牌幂等清理预留，脚本保留已发布或已接管的结果。
     * @param LoadPermit $permit 原加载者持有的许可
     * @return void
     * @throws QueryCacheInvalidArgumentException 许可的范围或指纹无效
     * @throws QueryCacheConfigurationException 借用的客户端配置不兼容
     * @throws QueryCacheStorageException 清理操作失败
     * @prompt 清理动作可能晚于租期，旧加载者只能释放自己的预留。
     */
    public function release(LoadPermit $permit): void
    {
        $this->execute('release', $permit->target, ['token' => $permit->token]);
    }

    /**
     * 按名称、指纹或标签执行失效，保留条件未匹配和目标不存在的区别。
     * @param ForgetTarget $target 已规范化的删除范围与过滤条件
     * @return ForgetResult 精确删除成功时包含实际删除的指纹
     * @throws QueryCacheInvalidArgumentException 隔离范围或指纹格式错误
     * @throws QueryCacheConfigurationException 客户端或主节点配置不兼容
     * @throws QueryCacheStorageException 删除失败或响应无法识别
     * @prompt 标签单独使用时按并集失效，与名称合用时仅过滤该名称对应的目标。
     */
    public function forget(ForgetTarget $target): ForgetResult
    {
        // 仅精确删除可以定位单个本地条目，组删除无需在 Redis 中枚举指纹。
        $result = $this->execute('forget', $target);
        return match ($result[0]) {
            // 名称可能在两次请求之间改绑，按脚本实际删除的指纹撤销副本。
            'Deleted' => ForgetResult::deleted($result[1]),
            // 无条件删除允许重复执行，条件删除则需要上层判断是否满足过滤要求。
            'Absent' => ForgetResult::absent(),
            // 目标仍在但标签不符，本次不得连带移除请求内的有效副本。
            'FilterMismatch' => ForgetResult::mismatch(),
            // 标签版本已切换，受影响的是整个并集，不能只返回某一条指纹。
            'TagsInvalidated' => ForgetResult::tagsInvalidated(),
            // 无法确认删除结果时报告故障，防止调用方误认为失效已生效。
            default => throw new QueryCacheStorageException('forget', 'response'),
        };
    }

    /**
     * 检查借出的连接不会改写脚本键、序列化参数或压缩原始载荷。
     * @param Redis|RedisCluster $client 本次调用实际使用的连接
     * @return bool 客户端未启用隐式转换时为真
     * @prompt 前缀、自动压缩或序列化都会改变 Lua 看到的键或载荷，连接复用前必须核对选项。
     */
    private static function raw(Redis|RedisCluster $client): bool
    {
        // 隐式前缀会改变路由，序列化和压缩会改写协议字节，任一选项不兼容都拒绝借用。
        return in_array($client->getOption(Redis::OPT_PREFIX), [null, false, ''], true)
            // PHP 自动序列化会改变 Lua 接收的协议字节。
            && $client->getOption(Redis::OPT_SERIALIZER) === Redis::SERIALIZER_NONE
            // 载荷需要按原字节校验，不能经过客户端透明压缩。
            && $client->getOption(Redis::OPT_COMPRESSION) === Redis::COMPRESSION_NONE;
    }

    /**
     * 调用单范围脚本，按响应标识解开关联映射，保留候选和命中载荷的原始字节。
     * @param string $operation acquire、publish、release 或 forget
     * @param QueryTarget|ForgetTarget $target 提供脚本唯一 Redis 键及目标元数据
     * @param ScriptArgs $args 随操作选择的预留、校验或发布参数
     * @param string $payload 仅发布时携带的编码结果
     * @return array{0:string,...} 首项为协议标识，后续字段由对应操作解释
     * @throws QueryCacheInvalidArgumentException 范围或指纹不符合摘要格式
     * @throws QueryCacheConfigurationException Redis 部署或客户端选项不兼容
     * @throws QueryCacheStorageException 借用、编解码或脚本调用失败，提交状态可能未知
     * @prompt 范围与指纹只接受 64/32 位小写十六进制，例如对应长度的全 a；大写 A 或尾随换行均拒绝。
     */
    private function execute(string $operation, QueryTarget|ForgetTarget $target, array $args = [], string $payload = ''): array
    {
        // 范围与指纹只接受 64/32 位小写十六进制，例如对应长度的全 a；大写 A 或尾随换行均拒绝。
        if (
            // 范围进入集群哈希标签，限制格式以固定路由边界。
            ! preg_match('/^[a-f0-9]{64}$/D', $target->scope)
            // 按名称或标签删除可以省略指纹。
            || ($target->fingerprint !== null
                // 提供指纹时必须符合脚本按固定宽度拆分的格式。
                && ! preg_match('/^[a-f0-9]{32}$/D', $target->fingerprint))
        ) {
            throw new QueryCacheInvalidArgumentException('Invalid query scope or fingerprint.');
        }
        $this->verify();
        // 同一范围的名称、标签与快照都在此 Hash 内，Cluster 不需要访问第二个槽。
        $key = 'mcq:v1:{' . $target->scope . '}';
        try {
            $params = [$key, $operation, json_encode($target, JSON_THROW_ON_ERROR), json_encode($args, JSON_THROW_ON_ERROR), $payload];
            $reply = ($this->withClient)(function (Redis|RedisCluster $client) use ($params) {
                // 连接池本次借出的实例可能与启动校验时不同。
                if (! self::raw($client)) {
                    throw new QueryCacheConfigurationException('Invalid model_cache.query.store client options.');
                }
                return $client->eval($this->script, $params, 1);
            });
            // phpredis 可能用 false 表示执行失败，只有带状态名的回复才能继续按协议解析。
            if (
                // 先确认脚本返回结构化结果，避免误读错误字符串。
                is_array($reply)
                // 首项必须有可识别的文本状态，后续才能按协议分派。
                && is_string($reply[0] ?? null)
            ) {
                // 仅命中和许可携带两组 JSON 关联；候选回复在相同位置存放令牌与二进制载荷。
                if (in_array($reply[0], ['hit', 'load'], true)) {
                    $reply[1] = json_decode($reply[1], true, 4, JSON_THROW_ON_ERROR);
                    $reply[2] = json_decode($reply[2], true, 4, JSON_THROW_ON_ERROR);
                }
                return $reply;
            }
        } catch (QueryCacheConfigurationException $error) {
            // 客户端选项不兼容需要修复部署配置，不能按短暂的存储错误降级。
            throw $error;
        } catch (Throwable) {
            // 在下方统一抛出脱敏异常，避免携带原始命令参数、载荷或服务器诊断。
        }
        throw new QueryCacheStorageException($operation, 'redis');
    }
}
