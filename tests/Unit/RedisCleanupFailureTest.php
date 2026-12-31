<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Unit;

use Hyperf\ModelCache\Invalidation\RedisTableCacheInvalidator;
use PHPUnit\Framework\TestCase;
use RedisClusterException;

/**
 * 用原生客户端替身验证清理失败不会被报告为成功。
 * @prompt 游标归零也可能有错误，不能仅根据空结果判定成功。
 */
#[\PHPUnit\Framework\Attributes\RequiresPhpExtension('redis')]
final class RedisCleanupFailureTest extends TestCase
{
    /**
     * 构造用于清理故障测试的限定目标。
     * @return array 部署清理清单
     * @prompt 游标归零也可能有错误，不能仅根据空结果判定成功。
     */
    private function manifest(): array
    {
        return ['version' => 1, 'tables' => [['pool' => 'test', 'template' => '%s:%s:%s:%s', 'prefix' => 'project', 'table' => 'entities', 'primary_key' => 'id']]];
    }

    /**
     * 验证未连接的客户端不能报告清理成功。
     * @return void
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 未连接客户端无法证明目标为空，不能将连接失败转换为删除数零。
     */
    public function testDisconnectedNativeClientCannotConfirmCleanup(): void
    {
        $this->expectException(\RedisException::class);
        $this->expectExceptionMessage('not connected');
        // 原生客户端未连接时不能把扫描失败报告成零键。
        (new RedisTableCacheInvalidator())->invalidate($this->manifest(), ['test' => new \Redis()], true);
    }

    /**
     * 验证零游标与错误同时出现时必须报告扫描失败。
     * @return void
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 复核用例时注意：与无匹配键的场景保持相同返回值，只有最后错误能揭示权限不足。
     */
    public function testFalseScanWithErrorAndZeroCursorIsNotAnEmptySuccess(): void
    {
        // 与无匹配键的场景保持相同返回值，只有最后错误能揭示权限不足。
        $client = new /**
             * 模拟游标归零但 SCAN 权限不足。
             * @prompt 游标归零也可能有错误，不能仅根据空结果判定成功。
             */
            class extends \Redis {
            /**
             * 模拟客户端已连接，使测试进入扫描分支。
             * @return bool 固定为真
             * @prompt 模拟游标归零但 SCAN 权限不足。
             */
            public function isConnected(): bool { return true; }
            /**
             * 模拟清空上次命令错误。
             * @return bool 固定为真
             * @prompt 模拟游标归零但 SCAN 权限不足。
             */
            public function clearLastError(): bool { return true; }

            /**
             * 模拟权限不足时原生扩展结束扫描。
             * @param string|int|null $iterator 引用传递的扫描游标
             * @param-out int $iterator
             * @param string|null $pattern 匹配模式，不影响故障注入
             * @param int $count 扫描提示数量
             * @param string|null $type 可选键类型过滤
             * @return array|false 固定返回 false，错误由 getLastError 提供
             * @prompt 模拟游标归零但 SCAN 权限不足。
             */
            public function scan(string|int|null &$iterator, ?string $pattern = null, int $count = 0, ?string $type = null): array|false
            {
                $iterator = 0;
                return false;
            }

            /**
             * 暴露本次扫描的权限错误。
             * @return string Redis 拒绝执行命令的原因
             * @prompt 模拟游标归零但 SCAN 权限不足。
             */
            public function getLastError(): string { return 'NOPERM SCAN denied'; }
        };
        $this->expectException(\RedisException::class);
        $this->expectExceptionMessage('SCAN failed');
        // 保留游标归零但注入权限错误，要求向外报告扫描失败。
        (new RedisTableCacheInvalidator())->invalidate($this->manifest(), ['test' => $client], true);
    }

    /**
     * 验证没有错误的空扫描可正常结束。
     * @return void
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 复核用例时注意：保持零游标和 false，但清空错误，清理计数应为零。
     */
    public function testEmptyScanWithoutErrorRemainsSuccessful(): void
    {
        // 保持零游标和 false，但清空错误，清理计数应为零。
        $client = new /**
             * 模拟正常结束且没有匹配键的扫描。
             * @prompt 游标归零也可能有错误，不能仅根据空结果判定成功。
             */
            class extends \Redis {
            /**
             * 模拟客户端已连接，使测试进入扫描分支。
             * @return bool 固定为真
             * @prompt 模拟正常结束且没有匹配键的扫描。
             */
            public function isConnected(): bool { return true; }
            /**
             * 模拟清空上次命令错误。
             * @return bool 固定为真
             * @prompt 模拟正常结束且没有匹配键的扫描。
             */
            public function clearLastError(): bool { return true; }

            /**
             * 模拟正常结束且没有匹配键的最后一页。
             * @param string|int|null $iterator 扫描结束时归零的游标
             * @param-out int $iterator
             * @param string|null $pattern 无匹配项的模式
             * @param int $count 扫描提示数量
             * @param string|null $type 可选键类型过滤
             * @return array|false 固定返回 false，客户端没有错误
             * @prompt 模拟正常结束且没有匹配键的扫描。
             */
            public function scan(string|int|null &$iterator, ?string $pattern = null, int $count = 0, ?string $type = null): array|false
            {
                $iterator = 0;
                return false;
            }

            /**
             * 报告正常空扫描结束。
             * @return ?string 无错误时返回 null
             * @prompt 模拟正常结束且没有匹配键的扫描。
             */
            public function getLastError(): ?string { return null; }
        };
        // 没有服务器错误时相同的空响应才表示正常完成。
        self::assertSame(0, (new RedisTableCacheInvalidator())->invalidate($this->manifest(), ['test' => $client], true));
    }

    /**
     * 验证隐式前缀在扫描前被拒绝。
     * @return void
     * @throws RedisClusterException 集群客户端连接或命令执行失败
     * @prompt 客户端附加前缀会改变 SCAN 与删除的实际目标，必须在首次扫描前拒绝。
     */
    public function testImplicitClientPrefixIsRejectedBeforeScanning(): void
    {
        $client = new /**
             * 模拟带隐式键前缀的客户端。
             * @prompt 游标归零也可能有错误，不能仅根据空结果判定成功。
             */
            class extends \Redis {
            /**
             * 模拟 Redis 客户端启用了隐式前缀。
             * @param int $option 模拟读取的客户端选项
             * @return mixed 固定的测试前缀
             * @prompt 模拟带隐式键前缀的客户端。
             */
            public function getOption($option): mixed { return 'application:'; }
        };
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('without OPT_PREFIX');
        // 隐式前缀改变物理键名，必须在扫描前拒绝。
        (new RedisTableCacheInvalidator())->invalidate($this->manifest(), ['test' => $client], true);
    }
}
