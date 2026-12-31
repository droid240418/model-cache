<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Unit;

use JsonException;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * 验证普通 CLI 调用之间的请求状态隔离。
 * @prompt 无协程时静态上下文也必须在退出时清理。
 */
final class NonCoroutineTest extends TestCase
{
    /**
     * 验证非协程 CLI 范围退出后静态上下文无残留。
     * @return void
     * @throws JsonException 查询快照编码失败
     * @throws Throwable 请求回调或受管子任务的异常由测试调用方接收
     * @prompt 同一 CLI 进程连续建立两个范围，检查退出后静态上下文不再持有上次状态。
     */
    public function testExplicitCliScopesDoNotLeakViaNonCoroutineStaticContext(): void
    {
        // 把自动加载绝对路径转为 PHP 字面量，避免子进程依赖工作目录。
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . '$calls=0; for($i=0;$i<2;++$i){ \Hyperf\ModelCache\Context\RequestScope::run(function()use(&$calls){'
            . '$load=function()use(&$calls){++$calls;return ["id"=>1];};'
            . '\Hyperf\ModelCache\Context\RequestScope::current()->remember("x",$load);'
            . '\Hyperf\ModelCache\Context\RequestScope::current()->remember("x",$load);});}'
            . 'echo json_encode([$calls,\Hyperf\ModelCache\Context\RequestScope::current()]);';
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        // 先确认非协程进程正常退出，保留错误输出供定位。
        self::assertSame(0, proc_close($process), $error);
        // 严格解析返回值，核对加载次数及退出后的空上下文。
        self::assertSame([2, null], json_decode($output, true, flags: JSON_THROW_ON_ERROR));
    }
}
