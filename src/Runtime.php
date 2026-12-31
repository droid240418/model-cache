<?php

declare(strict_types=1);

namespace Hyperf\ModelCache;

use Hyperf\Database\Exception\QueryException;
use Hyperf\Database\Model\Model;
use Hyperf\ModelCache\Context\RequestScope;
use Hyperf\ModelCache\Contract\CacheScopeProvider;
use Hyperf\ModelCache\Handler\HandlerInterface;
use LogicException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\SimpleCache\InvalidArgumentException as CacheInvalidArgumentException;
use RedisException;
use RuntimeException;
use Throwable;

/**
 * 为显式入选的模型协调请求内合并、完整行回源和共享主键快照。
 * @prompt 授权范围与事务决定能否共享；不能用无范围缓存回答受限查询。
 */
final class Runtime
{
    /**
     * 绑定模型名单、完整行加载器及授权范围策略。
     * @param array $options 模型缓存配置项
     * @param CompleteRowLoader $loader 完整行加载器
     * @param CacheScopeProvider $scopes 判定读取授权范围的服务
     * @return void
     * @prompt 主键增强按模型选择，独立于显式查询开关；保留元数据和授权提供者的可替换性。
     */
    public function __construct(
        private array $options,
        private CompleteRowLoader $loader,
        private CacheScopeProvider $scopes,
    ) {
    }
    /**
     * 检查模型是否显式选择了增强主键路径。
     * @param class-string<Model> $class 目标模型类名
     * @return bool 模型类名在名单内时为真
     * @prompt 按完整类名精确选择模型，不能把未登记的子类自动纳入增强缓存。
     */
    public function supports(string $class): bool
    {
        // 未配置名单的应用沿用传统缓存，严格匹配类名，避免自动扩大到子类。
        return in_array($class, $this->options['models'] ?? [], true);
    }
    /**
     * 判断共享主键缓存开关。
     * @return bool 未配置时默认启用
     * @prompt 旧配置可能没有 redis 节；保留缺省行为与显式 false 的区别。
     */
    public function enabledRedis(): bool
    {
        // 保持旧应用默认使用 Redis 的行为，显式 false 才禁用共享层。
        return $this->options['redis']['enabled'] ?? true;
    }
    /**
     * 按事务和授权范围协调主键快照的批量读取与回填。
     * @param Model $model 提供表名、主键及连接信息的模型
     * @param array<int|string> $ids 要处理的模型主键集合
     * @param ?HandlerInterface $handler 可选的共享处理器，null 表示不访问共享层
     * @return array<array-key,array|null> 按主键对应的原始属性或缺失标记
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws LogicException 连接、列清单或属性类型不满足完整行要求
     * @throws RuntimeException 请求任务取消、等待超时或快照写入失败
     * @throws CacheInvalidArgumentException 缓存处理器拒绝生成的键
     * @throws RedisException Redis 命令执行失败或连接中断
     * @throws QueryException 数据库执行模型查询失败
     * @throws Throwable 自定义作用域、元数据或模型加载回调失败时保留原异常
     * @prompt 同一条 SQL 在不同租户可见的行不同，检查非空范围不会读到无范围共享行。
     */
    public function snapshots(Model $model, array $ids, ?HandlerInterface $handler): array
    {
        $scope = $this->scopes->scope($model);
        // Scoped rows are safe in the request bag but not in an unscoped shared Redis key.
        // 只有空字符串允许跨请求共享，私有范围与无法识别的范围都先断开共享处理器。
        if ($scope !== '') {
            $handler = null;
        }
        // 增强读取依赖完整行替换，普通 Hash 更新可能残留旧列，不能直接复用。
        if (
            // 请求层独立运行时不要求共享处理器。
            $handler
            // 接入共享层后必须支持完整快照，防止旧格式丢失列信息。
            && ! $handler instanceof \Hyperf\ModelCache\Handler\CompleteSnapshotHandler
        ) {
            throw new \LogicException('Enhanced Redis cache requires a CompleteSnapshotHandler.');
        }
        // 先统一主键的字符串表示再去重，重排索引后让批查按首次出现的顺序处理每条记录。
        $ids = array_values(array_unique(array_map(strval(...), $ids)));
        // 未知范围或事务视图不能复用旧行，撤销请求副本后直接从当前连接加载。
        if (
            // 无法确认访问范围时禁止跨上下文复用。
            $scope === null
            // 事务内必须看到当前连接的未提交修改。
            || $model->getConnection()->transactionLevel() > 0
        ) {
            RequestScope::invalidate();
            return $this->loader->loadMany($model, $ids);
        }
        $identity = [\Hyperf\ModelCache\Metadata\ModelConnection::config($model),
            $model->getTable(), $model::class, $model->getKeyName(), $scope];
        // 按固定顺序编码连接、表、模型和作用域，避免简单字符串拼接产生边界歧义。
        $prefix = hash('sha256', serialize($identity));
        $keys = [];
        foreach ($ids as $id) {
            $keys[$prefix . ':' . $id] = $id;
        }
        // 显式启用且当前请求已绑定状态才合并并发读取，缺省不创建跨请求状态。
        $state = ($this->options['context']['enabled'] ?? false) ? RequestScope::current() : null;
        $load = function (array $requested) use ($keys, $model, $scope, $handler, $state): array {
            $revision = $state?->revision();
            $result = [];
            $missing = [];
            $columns = $this->loader->columns($model);
            // 用表默认值填补缺列会掩盖过时的快照结构，增强模式直接拒绝。
            if (
                // 没有共享层时无需读取处理器配置。
                $handler
                // 启用默认值补齐会掩盖缺列，完整行路径需单独处理。
                && $handler->getConfig()->isUseDefaultValue()
            ) {
                throw new \LogicException('Enhanced entity cache rejects use_default_value.');
            }
            foreach ($requested as $key) {
                $id = $keys[$key];
                // 仅有共享处理器时才展开物理键；没有处理器时保留 null 进入批量回源。
                $value = $handler?->get($this->redisKey($model, $id, $handler->getConfig(), $scope));
                // 空数组是已确认缺行的标记，转成调用方的 null，避免反复查库。
                if ($value === []) {
                    $result[$key] = null;
                } elseif (
                    // 先确认拿到字段映射，才能比较键集合。
                    is_array($value)
                    // 缺失任一物理列都不能认作完整行。
                    && ! array_diff($columns, array_keys($value))
                    // 额外列也可能来自旧表结构，避免带入当前模型。
                    && ! array_diff(array_keys($value), $columns)
                ) {
                    // 双向比较列名，既排除缺失的新列也排除已删除的旧列，字段顺序无需相同。
                    $result[$key] = $value;
                } else {
                    // 未命中和列结构过期都要重读完整行，不能把残缺属性交给模型。
                    $missing[$key] = $id;
                }
            }
            // 全部命中时免去数据库往返，只把需要重建的主键合并成一批。
            if ($missing) {
                // 加载器需要主键值列表，保留原映射用于把加载结果放回请求键。
                $loaded = $this->loader->loadMany($model, array_values($missing));
                $state?->assertActive();
                foreach ($missing as $key => $id) {
                    $snapshot = $result[$key] = $loaded[$id];
                    // Do not publish a pre-invalidation load into Redis or the request scope.
                    // 请求内写入会推进版本，回源期间一旦失效就不能再向共享层发布旧数据。
                    if (
                        // 仅存在共享处理器时才有回填目标。
                        $handler
                        // 未建立请求状态时没有本地版本需要复核。
                        && (! $state
                            // 回源期间若发生失效，禁止旧结果写回共享层。
                            || $revision === $state->revision())
                    ) {
                        $config = $handler->getConfig();
                        // 缺行采用独立寿命；真实行优先采用模型指定值，未实现接口或返回 null 才继承连接配置。
                        $ttl = $snapshot === null
                            ? $config->getEmptyModelTtl()
                            // 真实记录只有实现缓存契约才能提供专属寿命。
                            : ($model instanceof CacheableInterface
                                // 模型返回 null 表示继承，不能用真假判断覆盖显式零值。
                                ? ($model->getCacheTTL() ?? $config->getTtl())
                                // 普通模型直接使用当前连接的默认配置。
                                : $config->getTtl());
                        // 将缺行转换为协议规定的空数组；处理器明确拒绝写入时终止，避免误报回填成功。
                        if (! $handler->set($this->redisKey($model, $id, $config, $scope), $snapshot ?? [], $ttl)) {
                            throw new \RuntimeException('Entity cache snapshot write failed.');
                        }
                    }
                }
            }
            return $result;
        };
        // 两条路径都传请求键列表，只有存在请求状态时才能合并在途任务并复用命中结果。
        $values = $state ? $state->rememberMany(array_keys($keys), $load) : $load(array_keys($keys));
        $result = [];
        foreach ($keys as $key => $id) {
            $result[$id] = $values[$key];
        }
        return $result;
    }
    /**
     * 按模型和可选隔离范围展开增强主键模板。
     * @param Model $model 提供表名、主键及连接信息的模型
     * @param string $id 主键值
     * @param Config $config 当前连接的缓存策略
     * @param ?string $scope 已确认的隔离范围，null 或空串沿用基础键
     * @return string 带必要范围摘要的物理键
     * @prompt 无额外隔离范围时须与既有删除路径生成相同键；自定义范围不能直接暴露租户标识。
     */
    public function redisKey(Model $model, string $id, Config $config, ?string $scope = null): string
    {
        // 删除入口可能未传作用域，按模型重新解析以便与读取路径使用相同规则。
        $scope ??= $this->scopes->scope($model);
        // 物理键按连接模板依次填入前缀、表、主键列和主键值，保证读取与失效定位一致。
        $base = sprintf($config->getCacheKey(), $config->getPrefix(), $model->getTable(), $model->getKeyName(), $id);
        // 只有非空私有范围追加模型与范围摘要，其他情况保留传统键形状；共享访问资格由调用方判断。
        return $scope === null
            // 空串表示公共范围，保留既有键名以兼容已经写入的记录。
            || $scope === '' ? $base : $base . ':scope:' . hash('sha256', $model::class . ':' . $scope);
    }
}
