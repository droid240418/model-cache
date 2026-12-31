<?php

declare(strict_types=1);

// 复用宿主已定义的根目录，独立运行时才从测试目录推导自动加载路径。
defined('BASE_PATH')
    // 独立进程以本库为根，确保自动加载来自对应的开发依赖。
    || define('BASE_PATH', dirname(__DIR__));
require_once BASE_PATH . '/vendor/autoload.php';
date_default_timezone_set('UTC');
// 只有显式提供测试配置文件时才读取，避免默认扫描本地环境文件。
if ($file = getenv('MODEL_CACHE_TEST_CONFIG')) {
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        [$name, $value] = explode('=', $line, 2);
        // 只映射测试数据库连接所需的字段，避免将整份配置注入测试进程。
        if ($name === 'MYSQL_ROOT_PASSWORD') {
            putenv('MC_TEST_MYSQL_PASSWORD=' . $value);
        }
    }
}
// The split upstream repository referenced an internal monorepo test base.
class_alias(\Hyperf\DbConnection\Model\Model::class, 'HyperfTest\\Database\\Stubs\\Model\\Model');
// 初始化会写入数据库，必须有隔离集成测试开关才能执行。
if (getenv('MODEL_CACHE_INTEGRATION') === '1') {
    \HyperfTest\ModelCache\Support\Fixture::seed();
}
