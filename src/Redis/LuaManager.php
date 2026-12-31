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

namespace Hyperf\ModelCache\Redis;

use Hyperf\ModelCache\Config;
use Hyperf\ModelCache\Exception\OperatorNotFoundException;
use Hyperf\Redis\RedisProxy;
use RedisException;

use function Hyperf\Support\make;

/**
 * 管理传统 Hash 操作器、脚本摘要及缓存失效后的脚本回退。
 * @prompt Redis 重启后旧摘要可能失效，核对 EVALSHA 回退和键参数数量。
 */
class LuaManager
{
    /**
     * @var array<string, OperatorInterface>
     */
    protected array $operators = [];

    /**
     * @var array<string, string>
     */
    protected array $luaShas = [];

    protected RedisProxy $redis;

    /**
     * 绑定 Redis 代理并登记批量读取和字段增量操作器。
     * @param Config $config 当前连接的缓存策略
     * @return void
     * @prompt 池配置决定脚本实际执行的 Redis 实例，脚本加载与调用必须使用同一池。
     */
    public function __construct(protected Config $config)
    {
        // 脚本与主键读写使用相同连接池，否则脚本可能在没有目标键的实例执行。
        $this->redis = make(RedisProxy::class, ['pool' => $config->getPool()]);
        $this->operators[HashGetMultiple::class] = new HashGetMultiple();
        $this->operators[HashIncr::class] = new HashIncr();
    }

    /**
     * 解析操作器并按配置执行脚本，摘要执行失败时回退到源码。
     * @param string $key 已注册的操作器标识
     * @param array $keys 依次排列的 Redis 键与脚本参数
     * @param ?int $num 参数列表中属于 Redis 键的数量，默认全部为键
     * @return mixed 操作器解析后的结果
     * @throws OperatorNotFoundException 脚本操作器未注册或类型无效
     * @throws RedisException Redis 命令执行失败或连接中断
     * @prompt 传入的键和普通参数共用数组，检查 EVAL 与 EVALSHA 的键数量一致。
     */
    public function handle(string $key, array $keys, ?int $num = null)
    {
        $operator = $this->getOperator($key);

        // 未传键数量时按全键列表处理，显式零表示参数中没有键，不能被覆盖。
        if ($num === null) {
            $num = count($keys);
        }

        // 预加载模式优先发送脚本摘要以减少传输，服务器仍可能已清空脚本缓存。
        if ($this->config->isLoadScript()) {
            $sha = $this->getLuaSha($key);
            $luaData = $this->redis->evalSha($sha, $keys, $num);
            // 摘要执行返回 false 时丢弃本地记录并用脚本文本执行，避免继续复用失效摘要。
            if ($luaData === false) {
                $this->flushLuaSha($key);
                $script = $operator->getScript();
                $luaData = $this->redis->eval($script, $keys, $num);
            }
        } else {
            // 关闭脚本预加载时直接发送脚本内容，无需维护本地摘要状态。
            $script = $operator->getScript();
            $luaData = $this->redis->eval($script, $keys, $num);
        }

        return $operator->parseResponse($luaData);
    }

    /**
     * 查找已注册的脚本操作器并校验接口。
     * @param string $key 已注册的操作器标识
     * @return OperatorInterface 对应的脚本提供者与响应解析器
     * @throws OperatorNotFoundException 脚本操作器未注册或类型无效
     * @prompt 未注册的操作名必须拒绝，禁止把不匹配的脚本交给其他解析器。
     */
    public function getOperator(string $key): OperatorInterface
    {
        // 未注册的操作没有可执行脚本，读取映射前先报告错误。
        if (! isset($this->operators[$key])) {
            // 错误包含操作标识，便于定位遗漏的注册项而不输出脚本实参。
            throw new OperatorNotFoundException(sprintf('The operator %s is not found.', $key));
        }

        // 映射存在也必须实现约定接口，否则无法成对提供脚本与响应解析器。
        if (! $this->operators[$key] instanceof OperatorInterface) {
            // 区分错误实现与操作缺失，便于修正对应的容器绑定。
            throw new OperatorNotFoundException(sprintf('The operator %s is not instanceof OperatorInterface.', $key));
        }

        return $this->operators[$key];
    }

    /**
     * 按需加载脚本并保存服务端返回的摘要。
     * @param string $key 已注册的操作器标识
     * @return string 当前脚本的 Redis 摘要
     * @throws OperatorNotFoundException 脚本操作器未注册或类型无效
     * @throws RedisException Redis 命令执行失败或连接中断
     * @prompt 脚本摘要只在 Redis 持有相应脚本时有效，验证清空脚本缓存后的恢复路径。
     */
    public function getLuaSha(string $key): string
    {
        // 仅首次调用或摘要被撤销后重新加载，避免每次操作都发送完整脚本。
        if (empty($this->luaShas[$key])) {
            // 加载已校验操作器提供的脚本，按操作标识保存服务器返回的摘要。
            $this->luaShas[$key] = $this->redis->script('load', $this->getOperator($key)->getScript());
        }
        return $this->luaShas[$key];
    }

    /**
     * 移除本地脚本摘要以便下次重新加载。
     * @param string $key 已注册的操作器标识
     * @return void
     * @prompt 脚本摘要只在 Redis 持有相应脚本时有效，验证清空脚本缓存后的恢复路径。
     */
    public function flushLuaSha(string $key): void
    {
        unset($this->luaShas[$key]);
    }
}
