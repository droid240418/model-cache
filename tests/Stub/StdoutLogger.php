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

namespace HyperfTest\ModelCache\Stub;

use Hyperf\Contract\StdoutLoggerInterface;
use Stringable;

/**
 * 为测试容器提供丢弃日志的标准输出接口实现。
 * @prompt 保持各日志级别静默，防止测试数据进入输出。
 */
class StdoutLogger implements StdoutLoggerInterface
{
    /**
     * 接收并丢弃emergency 日志。
     * @param string|Stringable $message 日志内容，测试中丢弃
     * @param array $context 日志附加信息
     * @return void
     * @prompt 保持各日志级别静默，防止测试数据进入输出。
     */
    public function emergency($message, array $context = []): void
    {
    }

    /**
     * 接收并丢弃alert 日志。
     * @param string|Stringable $message 日志内容，测试中丢弃
     * @param array $context 日志附加信息
     * @return void
     * @prompt 保持各日志级别静默，防止测试数据进入输出。
     */
    public function alert($message, array $context = []): void
    {
    }

    /**
     * 接收并丢弃critical 日志。
     * @param string|Stringable $message 日志内容，测试中丢弃
     * @param array $context 日志附加信息
     * @return void
     * @prompt 保持各日志级别静默，防止测试数据进入输出。
     */
    public function critical($message, array $context = []): void
    {
    }

    /**
     * 接收并丢弃error 日志。
     * @param string|Stringable $message 日志内容，测试中丢弃
     * @param array $context 日志附加信息
     * @return void
     * @prompt 保持各日志级别静默，防止测试数据进入输出。
     */
    public function error($message, array $context = []): void
    {
    }

    /**
     * 接收并丢弃warning 日志。
     * @param string|Stringable $message 日志内容，测试中丢弃
     * @param array $context 日志附加信息
     * @return void
     * @prompt 保持各日志级别静默，防止测试数据进入输出。
     */
    public function warning($message, array $context = []): void
    {
    }

    /**
     * 接收并丢弃notice 日志。
     * @param string|Stringable $message 日志内容，测试中丢弃
     * @param array $context 日志附加信息
     * @return void
     * @prompt 保持各日志级别静默，防止测试数据进入输出。
     */
    public function notice($message, array $context = []): void
    {
    }

    /**
     * 接收并丢弃info 日志。
     * @param string|Stringable $message 日志内容，测试中丢弃
     * @param array $context 日志附加信息
     * @return void
     * @prompt 保持各日志级别静默，防止测试数据进入输出。
     */
    public function info($message, array $context = []): void
    {
    }

    /**
     * 接收并丢弃debug 日志。
     * @param string|Stringable $message 日志内容，测试中丢弃
     * @param array $context 日志附加信息
     * @return void
     * @prompt 保持各日志级别静默，防止测试数据进入输出。
     */
    public function debug($message, array $context = []): void
    {
    }

    /**
     * 接收并丢弃指定级别 日志。
     * @param mixed $level 日志级别
     * @param string|Stringable $message 日志内容，测试中丢弃
     * @param array $context 日志附加信息
     * @return void
     * @prompt 保持各日志级别静默，防止测试数据进入输出。
     */
    public function log($level, $message, array $context = []): void
    {
    }
}
