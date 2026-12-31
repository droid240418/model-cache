<?php

// 静态分析只在缺少根目录常量时补齐路径，避免覆盖宿主的启动环境。
defined('BASE_PATH')
    // 分析器单独运行时从本库解析测试夹具的相对路径。
    || define('BASE_PATH', dirname(__DIR__));
