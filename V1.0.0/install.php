<?php
/**
 * 润知云业务系统 - 安装向导
 * 兼容：PHP 7.4+ | MySQL 5.5~8.0
 * 安全提示：安装完成后请立即删除此文件
 */

session_start();

$install_complete = false;
$error = '';
$success = '';
$env_checks = [];
$mysql_check = null;

// === 已安装检测 ===
if (file_exists('config.php')) {
    include 'config.php';
    if (defined('DB_HOST') && defined('DB_NAME')) {
        try {
            $test_pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4"
            ]);
            $tables = $test_pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
            $required_tables = ['users', 'products', 'announcements', 'settings', 'points_log'];
            if (count(array_intersect($required_tables, $tables)) >= count($required_tables)) {
                header('Location: index.php');
                exit();
            }
        } catch (Exception $e) {
            // 继续显示安装界面
        }
    }
}

// === 🔍 环境检测函数 ===
function checkEnvironment() {
    $results = [];
    
    // 1. PHP 版本 (>= 7.4)
    $php_version = PHP_VERSION;
    $php_ok = version_compare($php_version, '7.4.0', '>=');
    $results['php'] = [
        'name' => 'PHP 版本',
        'required' => '>= 7.4.0',
        'current' => $php_version,
        'pass' => $php_ok,
        'tip' => $php_ok ? '✓ 符合要求' : '✗ 请升级至 PHP 7.4+'
    ];
    
    // 2. sg11 扩展
    $sg11_loaded = extension_loaded('sourceguardian') || extension_loaded('sourceguardian11');
    $results['sg11'] = [
        'name' => 'SourceGuardian (sg11) 扩展',
        'required' => '已安装',
        'current' => $sg11_loaded ? '已加载' : '未加载',
        'pass' => $sg11_loaded,
        'tip' => $sg11_loaded ? '✓ 扩展正常' : '✗ 请安装 SourceGuardian loader'
    ];
    
    // 3. 必需扩展
    $required_extensions = ['pdo', 'pdo_mysql', 'mbstring', 'openssl', 'json', 'curl', 'fileinfo'];
    $ext_results = [];
    foreach ($required_extensions as $ext) {
        $loaded = extension_loaded($ext);
        $ext_results[] = [
            'name' => "PHP 扩展：$ext",
            'pass' => $loaded,
            'tip' => $loaded ? '✓ 已启用' : "✗ 请启用 $ext 扩展"
        ];
    }
    $results['extensions'] = $ext_results;
    
    // 4. 目录权限
    $writable_dirs = [
        __DIR__ => '安装目录',
        __DIR__ . '/runtime' => 'runtime 目录',
        __DIR__ . '/runtime/log' => 'runtime/log 目录',
        __DIR__ . '/public/uploads' => 'public/uploads 目录',
        __DIR__ . '/config' => 'config 目录'
    ];
    $perm_results = [];
    foreach ($writable_dirs as $dir => $label) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $writable = is_writable($dir);
        $perm_results[] = [
            'name' => "目录权限：$label",
            'pass' => $writable,
            'tip' => $writable ? '✓ 可写' : "✗ 请设置可写"
        ];
    }
    $results['permissions'] = $perm_results;
    
    // 5. 磁盘空间 (>= 512MB)
    $disk_free = disk_free_space(__DIR__);
    $disk_total = disk_total_space(__DIR__);
    $disk_free_gb = round($disk_free / 1024 / 1024 / 1024, 2);
    $disk_total_gb = round($disk_total / 1024 / 1024 / 1024, 2);
    $disk_ok = $disk_free >= 512 * 1024 * 1024;
    $results['disk'] = [
        'name' => '磁盘可用空间',
        'required' => '>= 512 MB',
        'current' => "{$disk_free_gb} GB / {$disk_total_gb} GB",
        'pass' => $disk_ok,
        'tip' => $disk_ok ? '✓ 空间充足' : '✗ 剩余空间不足'
    ];
    
    return $results;
}

// === 🔍 MySQL 版本检测 ===
function checkMySQLVersion($pdo) {
    try {
        $stmt = $pdo->query("SELECT VERSION()");
        $full_version = $stmt->fetchColumn();
        if (preg_match('/^([\d.]+)/', $full_version, $matches)) {
            $version = $matches[1];
        } else {
            $version = $full_version;
        }
        $min_ok = version_compare($version, '5.5.0', '>=');
        $max_ok = version_compare($version, '8.1.0', '<');
        $pass = $min_ok && $max_ok;
        
        $db_type = 'MySQL';
        if (stripos($full_version, 'mariadb') !== false) {
            $db_type = 'MariaDB';
        } elseif (stripos($full_version, 'percona') !== false) {
            $db_type = 'Percona';
        }
        
        return [
            'full_version' => $full_version,
            'version' => $version,
            'db_type' => $db_type,
            'pass' => $pass,
            'required' => '5.5.0 ~ 8.0.x',
            'tip' => $pass ? "✓ {$db_type} {$version} 符合要求" : "✗ {$db_type} {$version} 不兼容"
        ];
    } catch (PDOException $e) {
        return [
            'full_version' => '无法获取',
            'version' => '未知',
            'db_type' => 'Unknown',
            'pass' => false,
            'required' => '5.5.0 ~ 8.0.x',
            'tip' => '✗ 数据库连接失败：' . $e->getMessage()
        ];
    }
}

// === 🔍 检查数据库表结构 ===
function checkDatabaseTables($pdo) {
    try {
        $required_tables = [
            'users', 'products', 'announcements', 'download_files',
            'discount_codes', 'homepage_hero', 'navigation_links',
            'site_pages', 'settings', 'points_log', 'sign_ins', 'orders'
        ];
        $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
        $missing = array_diff($required_tables, $tables);
        return [
            'pass' => empty($missing),
            'missing' => $missing,
            'found' => count($required_tables) - count($missing),
            'total' => count($required_tables)
        ];
    } catch (Exception $e) {
        return ['pass' => false, 'missing' => [], 'found' => 0, 'total' => 0, 'error' => $e->getMessage()];
    }
}

// 执行前置环境检测
$env_checks = checkEnvironment();

// 计算前置检测是否通过
$pre_checks_pass = true;
foreach ($env_checks as $key => $check) {
    if ($key === 'extensions' || $key === 'permissions') {
        foreach ($check as $item) {
            if (!$item['pass']) {
                $pre_checks_pass = false;
            }
        }
    } else {
        if (!$check['pass']) {
            $pre_checks_pass = false;
        }
    }
}

// === 处理安装表单 ===
if ($_POST && !isset($_POST['_delete'])) {
    $db_host = trim($_POST['db_host'] ?? 'localhost');
    $db_name = trim($_POST['db_name'] ?? '');
    $db_user = trim($_POST['db_user'] ?? '');
    $db_pass = $_POST['db_pass'] ?? '';
    $website_name = trim($_POST['website_name'] ?? '润知云业务系统');
    $site_url = trim($_POST['site_url'] ?? (isset($_SERVER['HTTPS']) ? 'https://' : 'http://') . $_SERVER['HTTP_HOST']);
    
    $admin_username = trim($_POST['admin_username'] ?? 'admin');
    $admin_email = trim($_POST['admin_email'] ?? 'admin@example.com');
    $admin_password = $_POST['admin_password'] ?? '';
    $confirm_admin_password = $_POST['confirm_admin_password'] ?? '';
    $operation_password = $_POST['operation_password'] ?? '';
    $confirm_operation_password = $_POST['confirm_operation_password'] ?? '';
    
    $smtp_host = trim($_POST['smtp_host'] ?? 'smtp.qq.com');
    $smtp_port = (int)($_POST['smtp_port'] ?? 587);
    $smtp_username = trim($_POST['smtp_username'] ?? '');
    $smtp_password = $_POST['smtp_password'] ?? '';
    $smtp_from_name = trim($_POST['smtp_from_name'] ?? '润知云业务系统');
    $smtp_from_email = trim($_POST['smtp_from_email'] ?? $admin_email);
    $smtp_encryption = $_POST['smtp_encryption'] ?? 'tls';
    $smtp_debug = !empty($_POST['smtp_debug']);

    // === 基础验证 ===
    if (empty($db_name) || empty($db_user)) {
        $error = "请填写所有必填字段！";
    } elseif ($admin_password !== $confirm_admin_password) {
        $error = "管理员密码两次输入不一致！";
    } elseif ($operation_password !== $confirm_operation_password) {
        $error = "操作密码两次输入不一致！";
    } elseif (strlen($admin_password) < 8) {
        $error = "管理员密码长度至少 8 位！";
    } elseif (strlen($operation_password) < 8) {
        $error = "操作密码长度至少 8 位！";
    } elseif (!filter_var($admin_email, FILTER_VALIDATE_EMAIL)) {
        $error = "管理员邮箱格式不正确！";
    } elseif (!$pre_checks_pass) {
        $error = "❌ 前置环境检测未通过，请先修复上方标红项目！";
    } elseif (!file_exists(__DIR__ . '/install.sql')) {
        $error = "❌ 找不到 install.sql 文件！";
    } else {
        try {
            // 🔗 数据库连接测试
            $pdo = new PDO("mysql:host=$db_host", $db_user, $db_pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4"
            ]);

            // 🔍 检测 MySQL 版本
            $mysql_check = checkMySQLVersion($pdo);
            if (!$mysql_check['pass']) {
                throw new Exception($mysql_check['tip']);
            }

            // 🔍 检查表结构
            $table_check = checkDatabaseTables($pdo);
            
            // 创建数据库
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `$db_name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo->exec("USE `$db_name`");

            // 📦 如果表不完整，执行 install.sql
            if (!$table_check['pass']) {
                $now = date('Y-m-d H:i:s');
                
                $schema_sql = file_get_contents(__DIR__ . '/install.sql');
                if ($schema_sql === false) {
                    throw new Exception("无法读取 install.sql 文件");
                }
                
                $parts = explode(';', $schema_sql);
                foreach ($parts as $part) {
                    $sql = trim($part);
                    if (!empty($sql) && strpos($sql, '--') !== 0 && strpos($sql, '/*') !== 0) {
                        $pdo->exec($sql);
                    }
                }
                
                // 插入默认主页配置
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM homepage_hero");
                $stmt->execute();
                if ($stmt->fetchColumn() == 0) {
                    $stmt = $pdo->prepare("INSERT INTO homepage_hero (title, subtitle, button_text, button_link, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$website_name, '提供极致体验的企业上云服务，拥有安全有效的解决方案，为您云上旅程保驾护航', '立即体验', '#products', $now, $now]);
                }

                // 创建管理员账户
                $hashedPassword = password_hash($admin_password, PASSWORD_DEFAULT, ['cost' => 12]);
                $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ? OR email = ?");
                $stmt->execute([$admin_username, $admin_email]);
                if ($stmt->rowCount() == 0) {
                    $stmt = $pdo->prepare("INSERT INTO users (username, email, password, points, is_admin, created_at) VALUES (?, ?, ?, 10000, 1, ?)");
                    $stmt->execute([$admin_username, $admin_email, $hashedPassword, $now]);
                }

                // 默认导航
                $navs = [
                    ['首页', '/', 1],
                    ['下载中心', 'downloads.php', 2],
                    ['公告中心', 'announcements.php', 3]
                ];
                foreach ($navs as $n) {
                    $stmt = $pdo->prepare("SELECT id FROM navigation_links WHERE url = ?");
                    $stmt->execute([$n[1]]);
                    if ($stmt->rowCount() == 0) {
                        $stmt = $pdo->prepare("INSERT INTO navigation_links (label, url, sort_order, is_active, created_at, updated_at) VALUES (?, ?, ?, 1, ?, ?)");
                        $stmt->execute([$n[0], $n[1], $n[2], $now, $now]);
                    }
                }

                // 默认设置（ICP + 操作密码）
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM settings WHERE setting_key = 'icp_number'");
                $stmt->execute();
                if ($stmt->fetchColumn() == 0) {
                    $stmt = $pdo->prepare("INSERT INTO settings (setting_key, setting_value, description, updated_at) VALUES ('icp_number', '京 ICP 备 xxxxxxxx 号 -1', '网站 ICP 备案号', ?)");
                    $stmt->execute([$now]);
                    
                    $opHash = password_hash($operation_password, PASSWORD_DEFAULT, ['cost' => 12]);
                    $stmt = $pdo->prepare("INSERT INTO settings (setting_key, setting_value, description, updated_at) VALUES ('operation_password', ?, '操作密码（安装时设置）', ?)");
                    $stmt->execute([$opHash, $now]);
                }
            }

            // 📝 生成 config.php
            $configContent = "<?php\n";
            $configContent .= "/**\n * 润知云业务系统 - 核心配置文件\n * 生成时间：" . date('Y-m-d H:i:s') . "\n * ⚠️ 安全提示：请设置此文件权限为 444 (只读)\n */\n\n";
            $configContent .= "define('WEBSITE_NAME', '" . addslashes($website_name) . "');\n";
            $configContent .= "define('APP_PATH', __DIR__ . '/application/');\n";
            $configContent .= "define('RUNTIME_PATH', __DIR__ . '/runtime/');\n\n";
            $configContent .= "define('SIGN_IN_POINTS', 10);\n";
            $configContent .= "define('MAX_CONSECUTIVE_DAYS', 7);\n";
            $configContent .= "define('CONSECUTIVE_BONUS', 5);\n\n";
            $configContent .= "if (session_status() === PHP_SESSION_NONE) { session_start(); }\n\n";
            $configContent .= "define('DB_HOST', '" . addslashes($db_host) . "');\n";
            $configContent .= "define('DB_NAME', '" . addslashes($db_name) . "');\n";
            $configContent .= "define('DB_USER', '" . addslashes($db_user) . "');\n";
            $configContent .= "define('DB_PASS', '" . addslashes($db_pass) . "');\n";
            $configContent .= "define('DB_CHARSET', 'utf8mb4');\n\n";
            $configContent .= "define('SMTP_HOST', '" . addslashes($smtp_host) . "');\n";
            $configContent .= "define('SMTP_PORT', $smtp_port);\n";
            $configContent .= "define('SMTP_USERNAME', '" . addslashes($smtp_username) . "');\n";
            $configContent .= "define('SMTP_PASSWORD', '" . addslashes($smtp_password) . "');\n";
            $configContent .= "define('SMTP_FROM_NAME', '" . addslashes($smtp_from_name) . "');\n";
            $configContent .= "define('SMTP_FROM_EMAIL', '" . addslashes($smtp_from_email) . "');\n";
            $configContent .= "define('SMTP_ENCRYPTION', '" . addslashes($smtp_encryption) . "');\n";
            $configContent .= "define('SMTP_DEBUG', " . ($smtp_debug ? 'true' : 'false') . ");\n";
            $configContent .= "define('SITE_URL', '" . addslashes($site_url) . "');\n\n";
            $configContent .= "function getDB() {\n";
            $configContent .= "    static \$pdo = null;\n";
            $configContent .= "    if (\$pdo === null) {\n";
            $configContent .= "        try {\n";
            $configContent .= "            \$dsn = \"mysql:host=\" . DB_HOST . \";dbname=\" . DB_NAME . \";charset=\" . DB_CHARSET;\n";
            $configContent .= "            \$options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false];\n";
            $configContent .= "            \$pdo = new PDO(\$dsn, DB_USER, DB_PASS, \$options);\n";
            $configContent .= "        } catch (PDOException \$e) { error_log('数据库连接失败：'.\$e->getMessage()); die(\"数据库连接失败\"); }\n";
            $configContent .= "    }\n";
            $configContent .= "    return \$pdo;\n";
            $configContent .= "}\n\n";
            $configContent .= "function hashPassword(\$password) { return password_hash(\$password, PASSWORD_DEFAULT, ['cost'=>12]); }\n";
            $configContent .= "function verifyPassword(\$password, \$hash) { return password_verify(\$password, \$hash); }\n";
            $configContent .= "function checkLogin() { if (!isset(\$_SESSION['user_id'])) { header('Location: /login'); exit(); } }\n";
            $configContent .= "function checkAdmin() { checkLogin(); try { \$db=getDB(); \$stmt=\$db->prepare(\"SELECT is_admin,is_banned FROM users WHERE id=?\"); \$stmt->execute([\$_SESSION['user_id']]); \$user=\$stmt->fetch(); if(!\$user||!\$user['is_admin']){header('Location:/');exit();} if(\$user['is_banned']){session_destroy();header('Location:/login?error=banned');exit();} } catch(Exception \$e){header('Location:/?error=system');exit();} }\n";
            $configContent .= "function logPoints(\$userId,\$points,\$reason) { try { \$db=getDB(); \$db->prepare(\"INSERT INTO points_log(user_id,points_change,reason,created_at)VALUES(?,?,?,NOW())\")->execute([\$userId,\$points,\$reason]); \$db->prepare(\"UPDATE users SET points=points+? WHERE id=?\")->execute([\$points,\$userId]); return true; } catch(Exception \$e){return false;} }\n";
            $configContent .= "function verifyOperationPassword(\$input) { try { \$db=getDB(); \$stmt=\$db->prepare(\"SELECT setting_value FROM settings WHERE setting_key='operation_password'\"); \$stmt->execute(); \$hash=\$stmt->fetchColumn(); return \$hash&&password_verify(\$input,\$hash); } catch(Exception \$e){return false;} }\n";
            $configContent .= "function e(\$str){return htmlspecialchars(\$str,ENT_QUOTES,'UTF-8');}\n";
            $configContent .= "function getUserIP(){return \$_SERVER['HTTP_CLIENT_IP']??\$_SERVER['HTTP_X_FORWARDED_FOR']??\$_SERVER['REMOTE_ADDR']??'0.0.0.0';}\n";
            $configContent .= "error_reporting(E_ALL); ini_set('display_errors',0); ini_set('log_errors',1); ini_set('error_log',__DIR__.'/runtime/log/error.log');\n";
            $configContent .= "date_default_timezone_set('Asia/Shanghai');\n";
            $configContent .= "define('SYSTEM_VERSION','2.0.0');\n";
            $configContent .= "define('ACCESS_ALLOWED',true);\n";
            $configContent .= "?>";

            if (file_put_contents('config.php', $configContent)) {
                $success = "✅ 安装成功！";
                $install_complete = true;
                $_SESSION['install_info'] = [
                    'admin_username' => $admin_username,
                    'admin_password' => $admin_password,
                    'admin_email' => $admin_email,
                    'front_url' => $site_url,
                    'admin_url' => rtrim($site_url, '/') . '/admin.php'
                ];
            } else {
                $error = "❌ 无法创建 config.php 文件！";
            }

        } catch (PDOException $e) {
            $error = "❌ 数据库错误：" . htmlspecialchars($e->getMessage());
            error_log('Install PDO Error: ' . $e->getMessage());
        } catch (Exception $e) {
            $error = "❌ 安装错误：" . htmlspecialchars($e->getMessage());
            error_log('Install Error: ' . $e->getMessage());
        }
    }
}

// === 删除 install.php 请求 ===
if (isset($_POST['_delete']) && $_POST['_delete'] === '1') {
    if (file_exists(__FILE__)) {
        @unlink(__FILE__);
        @unlink(__DIR__ . '/install.sql');
    }
    echo json_encode(['success' => true]);
    exit();
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>🚀 系统安装向导</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { box-sizing: border-box; }
        body { 
            background: linear-gradient(135deg, #f0f9ff 0%, #e6f7ff 100%); 
            min-height: 100vh; 
            display: flex; 
            align-items: center; 
            padding: 20px; 
            font-family: 'Segoe UI', system-ui, sans-serif;
            margin: 0;
        }
        .install-card { 
            max-width: 850px; 
            margin: 0 auto; 
            border: none; 
            border-radius: 20px; 
            box-shadow: 0 12px 30px rgba(0,0,0,0.08); 
            overflow: hidden; 
            background: white;
            position: relative;
            z-index: 1;
        }
        .install-header { 
            background: linear-gradient(135deg, #1e40af 0%, #1d4ed8 100%); 
            color: white; 
            padding: 2rem; 
            text-align: center; 
            position: relative; 
        }
        .install-header::after { 
            content:''; 
            position:absolute; 
            bottom:0; 
            left:0; 
            width:100%; 
            height:4px; 
            background:linear-gradient(90deg,transparent,#fbbf24,transparent); 
        }
        .install-body { 
            padding: 2rem; 
            background: white;
            position: relative;
            z-index: 2;
        }
        .env-check-item { 
            display:flex; 
            justify-content:space-between; 
            align-items:center; 
            padding:0.6rem 1rem; 
            margin:0.3rem 0; 
            border-radius:8px; 
            background:#f8fafc; 
            border-left:4px solid #cbd5e1;
        }
        .env-check-item.pass { 
            border-left-color:#22c55e; 
            background:#f0fdf4; 
        }
        .env-check-item.fail { 
            border-left-color:#ef4444; 
            background:#fef2f2; 
        }
        .env-section { 
            margin:1.2rem 0; 
            padding:1rem; 
            border-radius:12px; 
            background:#f8fafc; 
        }
        .btn-install { 
            background:linear-gradient(135deg,#1e40af,#1d4ed8); 
            color:white; 
            padding:12px; 
            border-radius:12px; 
            font-weight:600; 
            width:100%; 
            margin-top:1rem; 
            border:none; 
            font-size:1.05rem; 
            position: relative; 
            overflow: hidden;
            cursor: pointer;
            z-index: 10;
        }
        .btn-install:hover:not(:disabled) { 
            transform:translateY(-2px); 
            box-shadow:0 6px 15px rgba(30,64,175,0.4); 
        }
        .btn-install:disabled { 
            opacity: 0.7; 
            cursor: not-allowed; 
        }
        .btn-install .spinner { 
            display: none; 
            width: 20px; 
            height: 20px; 
            border: 3px solid rgba(255,255,255,0.3); 
            border-radius: 50%; 
            border-top-color: #fff; 
            animation: spin 1s ease-in-out infinite; 
            margin-right: 8px; 
        }
        @keyframes spin { 
            to { transform: rotate(360deg); } 
        }
        .btn-install.loading .spinner { 
            display: inline-block; 
        }
        .alert-custom { 
            border-radius:12px; 
            padding:1rem; 
            margin-bottom:1.5rem; 
            display:flex; 
            align-items:center; 
            gap:0.8rem; 
        }
        .form-label { 
            font-weight:600; 
            color:#495057;
            display: block;
            margin-bottom: 0.5rem;
        }
        .form-control { 
            border-radius:12px; 
            padding:10px 15px; 
            border:2px solid #e9ecef;
            width: 100%;
            font-size: 1rem;
        }
        .form-control:focus { 
            border-color:#3b82f6; 
            box-shadow:0 0 0 0.25rem rgba(59,130,246,0.15);
            outline: none;
        }
        .section-title { 
            margin:1.5rem 0 1rem; 
            padding-bottom:0.5rem; 
            border-bottom:2px solid #f1f5f9; 
            color:#1e293b; 
            font-size:1.2rem; 
        }
        .all-pass-badge { 
            background:#22c55e; 
            color:white; 
            padding:0.3rem 0.8rem; 
            border-radius:20px; 
            font-size:0.85rem; 
            font-weight:600; 
        }
        .all-fail-badge { 
            background:#ef4444; 
            color:white; 
            padding:0.3rem 0.8rem; 
            border-radius:20px; 
            font-size:0.85rem; 
            font-weight:600; 
        }
        .success-card { 
            background:linear-gradient(135deg,#dcfce7,#bbf7d0); 
            border:2px solid #22c55e; 
            border-radius:16px; 
            padding:1.5rem; 
            margin:1rem 0; 
        }
        .info-item { 
            display:flex; 
            justify-content:space-between; 
            padding:0.8rem 1rem; 
            background:white; 
            border-radius:8px; 
            margin:0.5rem 0; 
            align-items: center; 
        }
        .info-label { 
            font-weight:600; 
            color:#64748b; 
        }
        .info-value { 
            font-weight:500; 
            color:#1e293b; 
            word-break:break-all; 
            text-align: right; 
        }
        .copy-btn { 
            background:#3b82f6; 
            color:white; 
            border:none; 
            padding:0.3rem 0.8rem; 
            border-radius:6px; 
            font-size:0.85rem; 
            cursor:pointer; 
            margin-left:0.5rem; 
        }
        .copy-btn:hover { 
            background:#2563eb; 
        }
        .smtp-section { 
            background:#fffbeb; 
            border:1px solid #fcd34d; 
            border-radius:12px; 
            padding:1rem; 
            margin:1rem 0; 
        }
        .password-strength { 
            margin-top:5px; 
            font-size:0.85rem; 
        }
        .strength-weak { color:#dc3545; }
        .strength-medium { color:#fd7e14; }
        .strength-strong { color:#28a745; }
        
        /* 确认弹窗样式 */
        .confirm-modal { 
            display: none; 
            position: fixed; 
            top: 0; 
            left: 0; 
            width: 100%; 
            height: 100%; 
            background: rgba(0,0,0,0.5); 
            z-index: 9999; 
            justify-content: center; 
            align-items: center; 
        }
        .confirm-modal.show { 
            display: flex; 
        }
        .confirm-box { 
            background: white; 
            border-radius: 16px; 
            padding: 2rem; 
            max-width: 500px; 
            width: 90%; 
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
            position: relative;
            z-index: 10000;
        }
        .confirm-box h5 { 
            color: #1e40af; 
            margin-bottom: 1rem; 
        }
        .confirm-box ul { 
            margin: 1rem 0; 
            padding-left: 1.5rem; 
        }
        .confirm-box li { 
            margin: 0.5rem 0; 
            color: #475569; 
        }
        .confirm-btns { 
            display: flex; 
            gap: 1rem; 
            margin-top: 1.5rem; 
        }
        .confirm-btns button { 
            flex: 1; 
            padding: 0.8rem; 
            border-radius: 8px; 
            border: none; 
            font-weight: 600; 
            cursor: pointer; 
        }
        .btn-confirm { 
            background: linear-gradient(135deg, #1e40af, #1d4ed8); 
            color: white; 
        }
        .btn-cancel { 
            background: #e2e8f0; 
            color: #475569; 
        }
        
        /* 表单行样式 */
        .form-row {
            display: flex;
            gap: 1rem;
            margin-bottom: 1rem;
        }
        .form-row .form-group {
            flex: 1;
        }
        
        @media (max-width: 576px) { 
            .install-header h1 { font-size:1.5rem; } 
            .install-body { padding:1.5rem; }
            .form-row { flex-direction: column; gap: 0.5rem; }
        }
    </style>
</head>
<body>
    <div class="install-card">
        <div class="install-header">
            <h1><i class="fas fa-shield-alt me-2"></i>系统安装向导</h1>
            <p>环境检测 · 数据库配置 · SMTP 设置</p>
        </div>
        
        <div class="install-body">
            <?php if ($error): ?>
                <div class="alert alert-danger alert-custom">
                    <i class="fas fa-exclamation-circle fa-lg"></i>
                    <div><?php echo $error; ?></div>
                </div>
            <?php endif; ?>
            
            <?php if ($success && $install_complete): ?>
                <div class="success-card">
                    <h4 class="mb-3">
                        <i class="fas fa-check-circle text-success me-2"></i>🎉 安装成功！
                    </h4>
                    <div class="info-item">
                        <span class="info-label">管理员用户名</span>
                        <span class="info-value"><?php echo htmlspecialchars($_SESSION['install_info']['admin_username']); ?></span>
                    </div>
                    <div class="info-item">
                        <span class="info-label">管理员密码</span>
                        <span class="info-value">
                            <?php echo htmlspecialchars($_SESSION['install_info']['admin_password']); ?>
                            <button class="copy-btn" onclick="copyText('<?php echo addslashes($_SESSION['install_info']['admin_password']); ?>')">
                                <i class="fas fa-copy"></i>
                            </button>
                        </span>
                    </div>
                    <div class="info-item">
                        <span class="info-label">管理员邮箱</span>
                        <span class="info-value"><?php echo htmlspecialchars($_SESSION['install_info']['admin_email']); ?></span>
                    </div>
                    <hr>
                    <div class="info-item">
                        <span class="info-label">🌐 前台地址</span>
                        <span class="info-value">
                            <a href="<?php echo htmlspecialchars($_SESSION['install_info']['front_url']); ?>" target="_blank">
                                <?php echo htmlspecialchars($_SESSION['install_info']['front_url']); ?>
                            </a>
                            <button class="copy-btn" onclick="copyText('<?php echo addslashes($_SESSION['install_info']['front_url']); ?>')">
                                <i class="fas fa-copy"></i>
                            </button>
                        </span>
                    </div>
                    <div class="info-item">
                        <span class="info-label">⚙️ 后台地址</span>
                        <span class="info-value">
                            <a href="<?php echo htmlspecialchars($_SESSION['install_info']['admin_url']); ?>" target="_blank">
                                <?php echo htmlspecialchars($_SESSION['install_info']['admin_url']); ?>
                            </a>
                            <button class="copy-btn" onclick="copyText('<?php echo addslashes($_SESSION['install_info']['admin_url']); ?>')">
                                <i class="fas fa-copy"></i>
                            </button>
                        </span>
                    </div>
                    <div class="alert alert-warning mt-3 small mb-0">
                        <i class="fas fa-lightbulb me-1"></i>
                        <strong>安全提醒：</strong><br>
                        • 立即登录后台修改密码 • 删除 install.php 和 install.sql • 设置 config.php 为 444 只读
                    </div>
                    <div class="mt-3">
                        <a href="<?php echo htmlspecialchars($_SESSION['install_info']['admin_url']); ?>" class="btn btn-primary w-100">
                            <i class="fas fa-sign-in-alt me-2"></i>前往管理后台
                        </a>
                    </div>
                </div>
                <script>
                setTimeout(function() {
                    if(confirm('安装完成，是否删除 install.php 和 install.sql？')) {
                        fetch('install.php', {
                            method: 'POST',
                            body: new URLSearchParams({'_delete': '1'})
                        }).then(function() {
                            location.href = '<?php echo htmlspecialchars($_SESSION['install_info']['front_url']); ?>';
                        });
                    }
                }, 3000);
                </script>
                
            <?php elseif (!$install_complete): ?>
                
                <!-- 环境检测 -->
                <div class="env-section">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="fw-bold">
                            <i class="fas fa-server me-2"></i>服务器环境检测
                        </span>
                        <span class="<?php echo $pre_checks_pass ? 'all-pass-badge' : 'all-fail-badge'; ?>">
                            <?php echo $pre_checks_pass ? '✓ 通过' : '✗ 有待修复'; ?>
                        </span>
                    </div>
                    
                    <div class="env-check-item <?php echo $env_checks['php']['pass']?'pass':'fail'; ?>">
                        <span>PHP 版本</span>
                        <div class="text-end">
                            <small class="status"><?php echo $env_checks['php']['pass']?'✓':'✗'; ?></small><br>
                            <small class="text-muted"><?php echo $env_checks['php']['current']; ?></small>
                        </div>
                    </div>
                    <div class="env-check-item <?php echo $env_checks['sg11']['pass']?'pass':'fail'; ?>">
                        <span>sg11 扩展</span>
                        <div class="text-end">
                            <small class="status"><?php echo $env_checks['sg11']['pass']?'✓':'✗'; ?></small><br>
                            <small class="text-muted"><?php echo $env_checks['sg11']['current']; ?></small>
                        </div>
                    </div>
                    <div class="env-check-item <?php echo $env_checks['disk']['pass']?'pass':'fail'; ?>">
                        <span>磁盘空间</span>
                        <div class="text-end">
                            <small class="status"><?php echo $env_checks['disk']['pass']?'✓':'✗'; ?></small><br>
                            <small class="text-muted"><?php echo $env_checks['disk']['current']; ?></small>
                        </div>
                    </div>
                    
                    <div class="mt-3">
                        <small class="text-muted fw-bold">必需扩展:</small>
                        <?php foreach ($env_checks['extensions'] as $ext): ?>
                            <div class="env-check-item <?php echo $ext['pass'] ? 'pass' : 'fail'; ?> py-1">
                                <span><?php echo $ext['name']; ?></span>
                                <span class="status"><?php echo $ext['pass'] ? '✓' : '✗'; ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    
                    <div class="mt-2">
                        <small class="text-muted fw-bold">目录权限:</small>
                        <?php foreach ($env_checks['permissions'] as $perm): ?>
                            <div class="env-check-item <?php echo $perm['pass'] ? 'pass' : 'fail'; ?> py-1">
                                <span><?php echo $perm['name']; ?></span>
                                <span class="status"><?php echo $perm['pass'] ? '✓' : '✗'; ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                
                <!-- 安装表单 -->
                <form id="installForm" method="POST" action="">
                    
                    <h5 class="section-title">
                        <i class="fas fa-database me-2"></i>数据库配置
                    </h5>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">数据库主机 *</label>
                            <input type="text" class="form-control" name="db_host" value="<?php echo htmlspecialchars($_POST['db_host'] ?? 'localhost'); ?>" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">数据库名称 *</label>
                            <input type="text" class="form-control" name="db_name" value="<?php echo htmlspecialchars($_POST['db_name'] ?? ''); ?>" required>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">数据库用户名 *</label>
                            <input type="text" class="form-control" name="db_user" value="<?php echo htmlspecialchars($_POST['db_user'] ?? ''); ?>" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">数据库密码</label>
                            <input type="password" class="form-control" name="db_pass" value="<?php echo htmlspecialchars($_POST['db_pass'] ?? ''); ?>">
                        </div>
                    </div>
                    
                    <h5 class="section-title">
                        <i class="fas fa-globe me-2"></i>网站配置
                    </h5>
                    <div class="mb-3">
                        <label class="form-label">网站名称 *</label>
                        <input type="text" class="form-control" name="website_name" value="<?php echo htmlspecialchars($_POST['website_name'] ?? '润知云业务系统'); ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">网站地址 *</label>
                        <input type="url" class="form-control" name="site_url" value="<?php echo htmlspecialchars($_POST['site_url'] ?? (isset($_SERVER['HTTPS']) ? 'https://' : 'http://') . $_SERVER['HTTP_HOST']); ?>" placeholder="https://example.com" required>
                    </div>
                    
                    <h5 class="section-title">
                        <i class="fas fa-user-shield me-2"></i>管理员账户
                    </h5>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">用户名 *</label>
                            <input type="text" class="form-control" name="admin_username" value="<?php echo htmlspecialchars($_POST['admin_username'] ?? 'admin'); ?>" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">邮箱 *</label>
                            <input type="email" class="form-control" name="admin_email" value="<?php echo htmlspecialchars($_POST['admin_email'] ?? ''); ?>" required>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">密码 * (≥8 位)</label>
                            <input type="password" class="form-control" name="admin_password" required minlength="8">
                            <div class="password-strength"></div>
                        </div>
                        <div class="form-group">
                            <label class="form-label">确认密码 *</label>
                            <input type="password" class="form-control" name="confirm_admin_password" required minlength="8">
                        </div>
                    </div>
                    
                    <h5 class="section-title">
                        <i class="fas fa-key me-2"></i>操作密码 (敏感操作验证)
                    </h5>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">操作密码 * (≥8 位)</label>
                            <input type="password" class="form-control" name="operation_password" required minlength="8">
                            <div class="password-strength"></div>
                        </div>
                        <div class="form-group">
                            <label class="form-label">确认操作密码 *</label>
                            <input type="password" class="form-control" name="confirm_operation_password" required minlength="8">
                        </div>
                    </div>
                    
                    <div class="smtp-section">
                        <h5 class="section-title mb-3">
                            <i class="fas fa-envelope me-2"></i>SMTP 邮件配置 (可选)
                        </h5>
                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label">SMTP 服务器</label>
                                <input type="text" class="form-control" name="smtp_host" value="<?php echo htmlspecialchars($_POST['smtp_host'] ?? 'smtp.qq.com'); ?>">
                            </div>
                            <div class="form-group">
                                <label class="form-label">端口</label>
                                <input type="number" class="form-control" name="smtp_port" value="<?php echo htmlspecialchars($_POST['smtp_port'] ?? 587); ?>">
                            </div>
                            <div class="form-group">
                                <label class="form-label">加密</label>
                                <select class="form-control" name="smtp_encryption">
                                    <option value="tls" <?php echo ($_POST['smtp_encryption'] ?? 'tls') == 'tls' ? 'selected' : ''; ?>>TLS</option>
                                    <option value="ssl" <?php echo ($_POST['smtp_encryption'] ?? 'tls') == 'ssl' ? 'selected' : ''; ?>>SSL</option>
                                    <option value="none">无</option>
                                </select>
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label">SMTP 用户名</label>
                                <input type="email" class="form-control" name="smtp_username" value="<?php echo htmlspecialchars($_POST['smtp_username'] ?? ''); ?>">
                            </div>
                            <div class="form-group">
                                <label class="form-label">SMTP 密码/授权码</label>
                                <input type="password" class="form-control" name="smtp_password" value="<?php echo htmlspecialchars($_POST['smtp_password'] ?? ''); ?>">
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label">发件人名称</label>
                                <input type="text" class="form-control" name="smtp_from_name" value="<?php echo htmlspecialchars($_POST['smtp_from_name'] ?? '润知云业务系统'); ?>">
                            </div>
                            <div class="form-group">
                                <label class="form-label">发件人邮箱</label>
                                <input type="email" class="form-control" name="smtp_from_email" value="<?php echo htmlspecialchars($_POST['smtp_from_email'] ?? ''); ?>">
                            </div>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="smtp_debug" id="smtpDebug" <?php echo !empty($_POST['smtp_debug']) ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="smtpDebug">开启调试 (仅开发)</label>
                        </div>
                        <small class="text-muted">
                            <i class="fas fa-info-circle me-1"></i>
                            QQ 邮箱：邮箱设置 → 账户 → 开启 POP3/SMTP → 获取授权码
                        </small>
                    </div>
                    
                    <button type="button" id="installBtn" class="btn btn-install" <?php echo $pre_checks_pass ? '' : 'disabled'; ?>>
                        <span class="spinner"></span>
                        <span class="btn-text">
                            <i class="fas fa-cogs me-2"></i>
                            <?php echo $pre_checks_pass ? '下一步 开始安装' : '请先修复环境检测项'; ?>
                        </span>
                    </button>
                </form>
                
            <?php endif; ?>
        </div>
    </div>
    
    <!-- 确认安装弹窗 -->
    <div id="confirmModal" class="confirm-modal">
        <div class="confirm-box">
            <h5>
                <i class="fas fa-exclamation-triangle me-2"></i>确认开始安装？
            </h5>
            <p>请确认以下信息无误后继续：</p>
            <ul>
                <li>✅ 环境检测已通过</li>
                <li>✅ 数据库信息已填写</li>
                <li>✅ 管理员密码已设置（≥8 位）</li>
                <li>✅ 操作密码已设置（≥8 位）</li>
                <li>⚠️ 安装完成后请删除 install.php</li>
            </ul>
            <div class="confirm-btns">
                <button class="btn-cancel" onclick="closeConfirmModal()">取消</button>
                <button class="btn-confirm" onclick="submitInstallForm()">
                    <i class="fas fa-check me-2"></i>确认安装
                </button>
            </div>
        </div>
    </div>
    
    <script>
    // 复制文本函数
    function copyText(text) {
        navigator.clipboard.writeText(text).then(function() {
            alert('已复制到剪贴板！');
        }).catch(function() {
            alert('复制失败，请手动复制');
        });
    }
    
    // 密码强度检测
    document.querySelectorAll('input[name="admin_password"], input[name="operation_password"]').forEach(function(input) {
        input.addEventListener('input', function() {
            var val = this.value;
            var score = 0;
            if (val.length >= 8) score++;
            if (/[a-z]/.test(val) && /[A-Z]/.test(val)) score++;
            if (/\d/.test(val)) score++;
            if (/[^a-zA-Z0-9]/.test(val)) score++;
            
            var next = this.parentElement.querySelector('.password-strength');
            if (next) {
                next.className = 'password-strength ' + (score <= 2 ? 'strength-weak' : score <= 3 ? 'strength-medium' : 'strength-strong');
                next.innerHTML = score <= 2 ? '<i class="fas fa-exclamation-triangle me-1"></i>弱' : score <= 3 ? '<i class="fas fa-info-circle me-1"></i>中' : '<i class="fas fa-check-circle me-1"></i>强';
            }
        });
    });
    
    // 确认弹窗逻辑
    var installBtn = document.getElementById('installBtn');
    var confirmModal = document.getElementById('confirmModal');
    var installForm = document.getElementById('installForm');
    
    if (installBtn && !installBtn.disabled) {
        installBtn.addEventListener('click', function(e) {
            e.preventDefault();
            
            // 验证表单
            if (!installForm.checkValidity()) {
                installForm.reportValidity();
                return;
            }
            
            // 显示确认弹窗
            confirmModal.classList.add('show');
        });
    }
    
    // 关闭确认弹窗
    function closeConfirmModal() {
        confirmModal.classList.remove('show');
    }
    
    // 提交安装表单
    function submitInstallForm() {
        closeConfirmModal();
        
        // 禁用按钮并显示加载状态
        installBtn.disabled = true;
        installBtn.classList.add('loading');
        installBtn.querySelector('.btn-text').innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>正在安装...';
        
        // 提交表单
        installForm.submit();
    }
    
    // 点击弹窗外部关闭
    confirmModal.addEventListener('click', function(e) {
        if (e.target === confirmModal) {
            closeConfirmModal();
        }
    });
    </script>
</body>
</html>