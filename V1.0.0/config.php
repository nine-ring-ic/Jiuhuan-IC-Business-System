<?php
/**
 * 润知云业务系统 - 核心配置文件
 * 
 * 包含：
 * - 数据库连接配置
 * - 网站基本配置
 * - 会话管理
 * - 安全验证函数
 * - 工具函数
 * 
 * ⚠️ 安全提示：请确保此文件权限为 644，不要直接暴露在 Web 可访问目录
 */

// === 1. 网站基本配置 ===
define('WEBSITE_NAME', '润知云业务系统');

// === 2. 签到积分规则 ===
define('SIGN_IN_POINTS', 10);              // 每日签到基础积分
define('MAX_CONSECUTIVE_DAYS', 7);         // 最大连续签到天数
define('CONSECUTIVE_BONUS', 5);            // 连续签到奖励积分

// === 3. 会话配置 ===
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// === 4. 数据库连接配置 ===
// ⚠️ 请根据实际情况修改以下配置
define('DB_HOST', 'localhost');            // 数据库主机
define('DB_NAME', ' ');      // 数据库名称
define('DB_USER', ' ');                 // 数据库用户名
define('DB_PASS', ' ');                     // 数据库密码
define('DB_CHARSET', 'utf8mb4');           // 数据库字符集

// ... 原有配置 ...

// === SMTP 邮件配置 ===
define('SMTP_HOST', 'smtp.qq.com');           // SMTP 服务器地址
define('SMTP_PORT', 587);                      // SMTP 端口 (587-TLS, 465-SSL)
define('SMTP_USERNAME', 'your_email@qq.com');  // SMTP 用户名（邮箱地址）
define('SMTP_PASSWORD', 'your_auth_code');     // SMTP 密码（授权码，非登录密码）
define('SMTP_FROM_NAME', '润知云业务系统');     // 发件人名称
define('SMTP_FROM_EMAIL', 'your_email@qq.com');// 发件人邮箱
define('SMTP_ENCRYPTION', 'tls');              // 加密方式：tls 或 ssl
define('SMTP_DEBUG', false);                   // 是否开启调试模式

// === 邮件模板配置 ===
define('SITE_URL', 'http://127.0.0.2_88/润知云业务系统');
define('EMAIL_VERIFICATION_EXPIRE', 3600);     // 验证链接有效期（秒）
define('PASSWORD_RESET_EXPIRE', 1800);         // 密码重置链接有效期（秒）




define('PHPMAILER_PATH', __DIR__ . '/email/PHPMailer/src/');

// === 5. 数据库连接函数 ===
/**
 * 获取数据库连接
 * @return PDO 数据库连接对象
 */
function getDB() {
    static $pdo = null;
    
    if ($pdo === null) {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,           // 抛出异常
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,      // 默认关联数组
                PDO::ATTR_EMULATE_PREPARES => false,                   // 禁用预处理模拟（防 SQL 注入）
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES " . DB_CHARSET
            ];
            
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            // 生产环境不要显示详细错误信息
            error_log('数据库连接失败：' . $e->getMessage());
            die("数据库连接失败，请联系管理员");
        }
    }
    
    return $pdo;
}

// === 6. 密码加密与验证函数 ===
/**
 * 密码加密（使用 bcrypt）
 * @param string $password 明文密码
 * @return string 加密后的密码哈希
 */
function hashPassword($password) {
    return password_hash($password, PASSWORD_DEFAULT, ['cost' => 12]);
}

/**
 * 密码验证
 * @param string $password 明文密码
 * @param string $hash 密码哈希
 * @return bool 验证结果
 */
function verifyPassword($password, $hash) {
    return password_verify($password, $hash);
}

// === 7. 权限验证函数 ===
/**
 * 检查用户是否登录
 * 未登录则重定向到登录页
 */
function checkLogin() {
    if (!isset($_SESSION['user_id'])) {
        header('Location: login.php');
        exit();
    }
}

/**
 * 检查用户是否是管理员
 * 非管理员则重定向到首页
 */
function checkAdmin() {
    checkLogin(); // 先检查登录状态
    
    try {
        $db = getDB();
        $stmt = $db->prepare("SELECT is_admin, is_banned FROM users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch();
        
        if (!$user) {
            // 用户不存在，清除会话
            session_destroy();
            header('Location: login.php?error=account_not_found');
            exit();
        }
        
        if (!$user['is_admin']) {
            // 不是管理员
            header('Location: index.php?error=permission_denied');
            exit();
        }
        
        if ($user['is_banned']) {
            // 账户被封禁
            session_destroy();
            header('Location: login.php?error=account_banned');
            exit();
        }
    } catch (Exception $e) {
        error_log('权限验证失败：' . $e->getMessage());
        header('Location: index.php?error=system_error');
        exit();
    }
}

/**
 * 检查用户是否被封禁
 */
function checkBanned() {
    checkLogin();
    
    try {
        $db = getDB();
        $stmt = $db->prepare("SELECT is_banned FROM users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch();
        
        if ($user && $user['is_banned']) {
            session_destroy();
            header('Location: login.php?error=account_banned');
            exit();
        }
    } catch (Exception $e) {
        error_log('封禁检查失败：' . $e->getMessage());
    }
}

// === 8. 积分管理函数 ===
/**
 * 记录积分变动并更新用户积分
 * @param int $userId 用户 ID
 * @param int $points 积分变动值（正数增加，负数扣除）
 * @param string $reason 变动原因
 * @return bool 操作结果
 */
function logPoints($userId, $points, $reason) {
    try {
        $db = getDB();
        
        // 记录积分日志
        $stmt = $db->prepare("INSERT INTO points_log (user_id, points_change, reason, created_at) VALUES (?, ?, ?, NOW())");
        $stmt->execute([$userId, $points, $reason]);
        
        // 更新用户积分
        $stmt = $db->prepare("UPDATE users SET points = points + ? WHERE id = ?");
        $stmt->execute([$points, $userId]);
        
        return true;
    } catch (Exception $e) {
        error_log('积分操作失败：' . $e->getMessage());
        return false;
    }
}

/**
 * 获取用户积分
 * @param int $userId 用户 ID
 * @return int 用户积分
 */
function getUserPoints($userId) {
    try {
        $db = getDB();
        $stmt = $db->prepare("SELECT points FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
        return $user ? (int)$user['points'] : 0;
    } catch (Exception $e) {
        error_log('获取积分失败：' . $e->getMessage());
        return 0;
    }
}

// === 9. 网站配置函数 ===
/**
 * 设置网站名称
 * @param string $name 网站名称
 * @return bool 操作结果
 */
function setWebsiteName($name) {
    $configFile = __DIR__ . '/config.php';
    
    if (!is_writable($configFile)) {
        return false;
    }
    
    $content = file_get_contents($configFile);
    $pattern = "/define\('WEBSITE_NAME',\s*'.*?'\)/";
    $replacement = "define('WEBSITE_NAME', '" . addslashes($name) . "')";
    $newContent = preg_replace($pattern, $replacement, $content);
    
    if ($newContent !== $content) {
        return file_put_contents($configFile, $newContent) !== false;
    }
    
    return false;
}

/**
 * 获取网站名称
 * @return string 网站名称
 */
function getWebsiteName() {
    return defined('WEBSITE_NAME') ? WEBSITE_NAME : '润知云业务系统';
}

// === 10. 操作密码验证函数 ===
/**
 * 验证操作密码（用于敏感操作二次验证）
 * @param string $input 输入的密码
 * @return bool 验证结果
 */
function verifyOperationPassword($input) {
    try {
        $db = getDB();
        $stmt = $db->prepare("SELECT setting_value FROM settings WHERE setting_key = 'operation_password'");
        $stmt->execute();
        $storedHash = $stmt->fetchColumn();
        
        if (!$storedHash) {
            return false;
        }
        
        return password_verify($input, $storedHash);
    } catch (Exception $e) {
        error_log('操作密码验证失败：' . $e->getMessage());
        return false;
    }
}

// === 11. 安全工具函数 ===
/**
 * 防止 XSS 攻击的输出函数
 * @param string $str 输入字符串
 * @return string 过滤后的字符串
 */
function e($str) {
    return htmlspecialchars($str, ENT_QUOTES, 'UTF-8');
}

/**
 * 生成随机字符串（用于优惠码、令牌等）
 * @param int $length 长度
 * @return string 随机字符串
 */
function generateRandomString($length = 16) {
    $characters = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    $charactersLength = strlen($characters);
    $randomString = '';
    
    for ($i = 0; $i < $length; $i++) {
        $randomString .= $characters[random_int(0, $charactersLength - 1)];
    }
    
    return $randomString;
}

/**
 * 获取用户 IP 地址
 * @return string IP 地址
 */
function getUserIP() {
    if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
        return $_SERVER['HTTP_CLIENT_IP'];
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        return $_SERVER['HTTP_X_FORWARDED_FOR'];
    } else {
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }
}

/**
 * 记录操作日志
 * @param string $action 操作类型
 * @param string $details 操作详情
 * @param int $userId 用户 ID（可选）
 */
function logAction($action, $details, $userId = null) {
    try {
        $db = getDB();
        $userId = $userId ?? ($_SESSION['user_id'] ?? 0);
        $ip = getUserIP();
        
        $stmt = $db->prepare("INSERT INTO action_logs (user_id, action, details, ip_address, created_at) VALUES (?, ?, ?, ?, NOW())");
        $stmt->execute([$userId, $action, $details, $ip]);
    } catch (Exception $e) {
        error_log('操作日志记录失败：' . $e->getMessage());
    }
}

// === 12. 自动加载函数（可选）===
/**
 * 自动加载类文件
 * @param string $className 类名
 */
function autoload($className) {
    $classFile = __DIR__ . '/classes/' . $className . '.php';
    if (file_exists($classFile)) {
        require_once $classFile;
    }
}
spl_autoload_register('autoload');

// === 13. 错误处理（生产环境建议关闭详细错误）===
// 开发环境
error_reporting(E_ALL);
ini_set('display_errors', 0); // 生产环境设为 0
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/logs/error.log');

// === 14. 时区设置 ===
date_default_timezone_set('Asia/Shanghai');

// === 15. 防止直接访问（可选）===
// 定义访问标识，在其他文件中检查
define('ACCESS_ALLOWED', true);

// === 16. 版本信息 ===
define('SYSTEM_VERSION', '2.0.0');
define('SYSTEM_BUILD', '20250101');

?>