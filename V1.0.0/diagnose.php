<?php
// diagnose.php - 系统诊断脚本


require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';


header('Content-Type: text/plain; charset=UTF-8');

echo "=== 系统诊断报告 ===\n\n";

// 1. PHP 信息
echo "PHP 版本: " . phpversion() . "\n";
echo "PHP 路径: " . PHP_BINARY . "\n\n";

// 2. 服务器信息
echo "服务器软件: " . ($_SERVER['SERVER_SOFTWARE'] ?? '未知') . "\n";
echo "服务器地址: " . ($_SERVER['SERVER_ADDR'] ?? '未知') . "\n";
echo "请求地址: " . ($_SERVER['HTTP_HOST'] ?? '未知') . "\n\n";

// 3. 目录权限
$rootDir = __DIR__;
echo "网站根目录: $rootDir\n";
echo "目录可读: " . (is_readable($rootDir) ? '✅' : '❌') . "\n";
echo "目录可写: " . (is_writable($rootDir) ? '✅' : '❌') . "\n\n";

// 4. 扩展检查
$required = ['pdo', 'pdo_mysql', 'mbstring', 'openssl', 'session'];
echo "必需扩展:\n";
foreach ($required as $ext) {
    echo "  $ext: " . (extension_loaded($ext) ? '✅' : '❌') . "\n";
}
echo "\n";

// 5. 配置文件检查
$configFiles = ['config.php', 'auth.php'];
echo "配置文件:\n";
foreach ($configFiles as $file) {
    $path = $rootDir . '/' . $file;
    echo "  $file: " . (file_exists($path) ? '✅ 存在' : '❌ 缺失') . "\n";
}
echo "\n";

// 6. 数据库测试
echo "数据库连接测试:\n";
try {
    if (file_exists($rootDir . '/config.php')) {
        require_once $rootDir . '/config.php';
        if (function_exists('getDB')) {
            $db = getDB();
            echo "  ✅ 连接成功\n";
        } else {
            echo "  ⚠️ getDB() 函数未定义\n";
        }
    } else {
        echo "  ❌ config.php 不存在\n";
    }
} catch (Exception $e) {
    echo "  ❌ 连接失败: " . $e->getMessage() . "\n";
}
?>