<?php
/**
 * CareerCompass 权限验证函数库
 * 
 * 版本：2.0.0
 * 构建：20250101
 * 作者：润知云团队
 * 
 * 包含功能：
 * - 会话安全管理
 * - 登录状态检查
 * - 管理员权限验证
 * - 封禁用户检查
 * - 密码加密与验证
 * - CSRF 令牌保护
 * - 登录速率限制
 * - 安全日志记录
 * - 令牌生成验证
 * - 数据库连接管理
 * - 用户信息获取
 * - 安全退出登录
 * - 会话超时处理
 * - 记住登录功能
 * - 密码强度验证
 * - IP 地址检测
 * - User-Agent 记录
 * 
 * ⚠️ 安全提示：此文件涉及核心安全逻辑，请勿直接暴露访问
 * ⚠️ 使用要求：PHP 7.4+, MySQL 5.7+, 启用 PDO 扩展
 */

// ============================================================================
// 第一部分：防止直接访问
// ============================================================================

/**
 * 检查文件是否被正确包含
 * 防止直接访问 auth.php
 */
if (!defined('ACCESS_ALLOWED')) {
    $included = false;
    
    // 检查调用堆栈
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $trace) {
        if (isset($trace['file']) && basename($trace['file']) !== 'auth.php') {
            $included = true;
            break;
        }
    }
    
    // 如果未通过其他文件包含，拒绝访问
    if (!$included) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        die('403 Forbidden - 禁止直接访问此文件');
    }
}

// ============================================================================
// 第二部分：常量定义
// ============================================================================

// 安全常量
if (!defined('AUTH_VERSION')) {
    define('AUTH_VERSION', '2.0.0');
}

if (!defined('AUTH_BUILD')) {
    define('AUTH_BUILD', '20250101');
}

// 会话配置常量
if (!defined('SESSION_LIFETIME')) {
    define('SESSION_LIFETIME', 1800); // 30 分钟
}

if (!defined('REMEMBER_ME_LIFETIME')) {
    define('REMEMBER_ME_LIFETIME', 2592000); // 30 天
}

// 密码配置常量
if (!defined('PASSWORD_COST')) {
    define('PASSWORD_COST', 12);
}

if (!defined('PASSWORD_MIN_LENGTH')) {
    define('PASSWORD_MIN_LENGTH', 6);
}

// 速率限制常量
if (!defined('LOGIN_MAX_ATTEMPTS')) {
    define('LOGIN_MAX_ATTEMPTS', 5);
}

if (!defined('LOGIN_LOCKOUT_TIME')) {
    define('LOGIN_LOCKOUT_TIME', 300); // 5 分钟
}

// ============================================================================
// 第三部分：会话管理函数
// ============================================================================

/**
 * 启动安全会话
 * 包含所有安全配置
 * 
 * @return bool 会话启动结果
 */
function startSecureSession() {
    // 检查会话是否已启动
    if (session_status() === PHP_SESSION_ACTIVE) {
        return true;
    }
    
    // 设置会话配置
    ini_set('session.use_strict_mode', 1);
    ini_set('session.use_only_cookies', 1);
    ini_set('session.cookie_httponly', 1);
    ini_set('session.cookie_samesite', 'Strict');
    
    // 生产环境启用 secure（需要 HTTPS）
    if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') {
        ini_set('session.cookie_secure', 1);
    } else {
        ini_set('session.cookie_secure', 0);
    }
    
    // 设置会话名称
    session_name('CAREERCOMPASS_SESSION');
    
    // 启动会话
    $result = session_start();
    
    // 记录会话启动时间
    if (!isset($_SESSION['created'])) {
        $_SESSION['created'] = time();
        $_SESSION['last_activity'] = time();
        $_SESSION['ip_address'] = getClientIP();
        $_SESSION['user_agent'] = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown';
        
        // 再生会话 ID（防会话固定攻击）
        session_regenerate_id(true);
    }
    
    return $result;
}

/**
 * 更新会话活动时间
 * 用于会话超时检测
 * 
 * @return void
 */
function updateSessionActivity() {
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['last_activity'] = time();
    }
}

/**
 * 检查会话是否超时
 * 
 * @return bool 是否超时
 */
function isSessionExpired() {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return true;
    }
    
    if (!isset($_SESSION['last_activity'])) {
        return true;
    }
    
    return (time() - $_SESSION['last_activity']) > SESSION_LIFETIME;
}

/**
 * 销毁当前会话
 * 
 * @return void
 */
function destroySession() {
    if (session_status() === PHP_SESSION_ACTIVE) {
        // 清除所有会话数据
        $_SESSION = [];
        
        // 删除会话 cookie
        if (isset($_COOKIE[session_name()])) {
            setcookie(
                session_name(),
                '',
                time() - 3600,
                '/',
                '',
                false,
                true
            );
        }
        
        // 销毁会话
        session_destroy();
    }
}

// ============================================================================
// 第四部分：权限验证函数
// ============================================================================

/**
 * 检查用户是否登录
 * 未登录则重定向到登录页
 * 
 * @param string $redirect_url 重定向地址
 * @return void
 */
function checkLogin($redirect_url = 'login.php') {
    // 启动会话
    startSecureSession();
    
    // 检查会话是否超时
    if (isSessionExpired()) {
        destroySession();
        header('Location: ' . $redirect_url . '?error=session_expired');
        exit();
    }
    
    // 更新活动时间
    updateSessionActivity();
    
    // 检查登录状态
    if (!isset($_SESSION['user_id']) || empty($_SESSION['user_id'])) {
        // 检查记住登录
        if (checkRememberMe()) {
            return; // 记住登录成功
        }
        
        // 保存当前 URL 以便登录后跳回
        if (!isset($_SESSION['redirect_after_login'])) {
            $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'];
        }
        
        // 重定向到登录页
        header('Location: ' . $redirect_url);
        exit();
    }
    
    // 检查用户是否被封禁
    checkBanned();
}

/**
 * 检查用户是否是管理员
 * 非管理员则重定向到首页
 * 
 * @param string $redirect_url 重定向地址
 * @return void
 */
function checkAdmin($redirect_url = 'index.php?error=permission_denied') {
    // 先检查登录状态
    checkLogin('login.php');
    
    // 确保会话已启动
    if (session_status() !== PHP_SESSION_ACTIVE) {
        startSecureSession();
    }
    
    // 检查管理员权限
    if (!isset($_SESSION['is_admin']) || $_SESSION['is_admin'] != 1) {
        // 记录未授权访问尝试
        logSecurityEvent('UNAUTHORIZED_ACCESS', [
            'user_id' => $_SESSION['user_id'] ?? null,
            'page' => $_SERVER['REQUEST_URI'] ?? 'Unknown',
            'reason' => 'Not an administrator'
        ]);
        
        // 重定向
        header('Location: ' . $redirect_url);
        exit();
    }
    
    // 再次检查封禁状态
    checkBanned();
}

/**
 * 检查用户是否被封禁
 * 被封禁则清除会话并重定向
 * 
 * @return void
 */
function checkBanned() {
    // 确保会话已启动
    if (session_status() !== PHP_SESSION_ACTIVE) {
        startSecureSession();
    }
    
    // 如果没有登录，不需要检查
    if (!isset($_SESSION['user_id'])) {
        return;
    }
    
    try {
        $db = getDB();
        $stmt = $db->prepare("SELECT is_banned FROM users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch();
        
        if ($user && $user['is_banned']) {
            // 记录封禁用户登录尝试
            logSecurityEvent('BANNED_USER_LOGIN_ATTEMPT', [
                'user_id' => $_SESSION['user_id']
            ]);
            
            // 清除会话
            destroySession();
            
            // 删除记住登录的 cookie
            clearRememberMeCookie();
            
            // 重定向到登录页并显示错误
            header('Location: login.php?error=account_banned');
            exit();
        }
    } catch (Exception $e) {
        // 数据库错误时不阻止访问，但记录日志
        error_log("封禁检查失败：" . $e->getMessage());
    }
}

// ============================================================================
// 第五部分：密码管理函数
// ============================================================================

/**
 * 密码加密（使用 bcrypt）
 * 
 * @param string $password 明文密码
 * @param int $cost 加密成本（10-15，默认 12）
 * @return string|false 加密后的密码哈希，失败返回 false
 */
function hashPassword($password, $cost = PASSWORD_COST) {
    // 验证成本范围
    if ($cost < 4 || $cost > 31) {
        $cost = PASSWORD_COST;
    }
    
    // 验证密码长度
    if (empty($password) || strlen($password) < PASSWORD_MIN_LENGTH) {
        error_log("密码长度不足");
        return false;
    }
    
    try {
        // 使用 bcrypt 加密
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => $cost]);
        
        // 验证哈希是否生成成功
        if ($hash === false || strlen($hash) < 60) {
            error_log("密码加密失败");
            return false;
        }
        
        return $hash;
    } catch (Exception $e) {
        error_log("密码加密异常：" . $e->getMessage());
        return false;
    }
}

/**
 * 密码验证
 * 
 * @param string $password 明文密码
 * @param string $hash 密码哈希
 * @return bool 验证结果
 */
function verifyPassword($password, $hash) {
    // 检查参数
    if (empty($password) || empty($hash)) {
        return false;
    }
    
    // 检查哈希格式
    if (strlen($hash) < 60) {
        return false;
    }
    
    try {
        // 验证密码
        $verified = password_verify($password, $hash);
        
        // 检查是否需要重新哈希（算法或成本升级）
        if ($verified && password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => PASSWORD_COST])) {
            // 标记需要更新密码哈希
            if (isset($_SESSION['user_id'])) {
                $_SESSION['password_needs_update'] = true;
            }
        }
        
        return $verified;
    } catch (Exception $e) {
        error_log("密码验证异常：" . $e->getMessage());
        return false;
    }
}

/**
 * 验证密码强度
 * 
 * @param string $password 密码
 * @return array 验证结果
 */
function validatePasswordStrength($password) {
    $result = [
        'valid' => true,
        'errors' => [],
        'score' => 0
    ];
    
    // 检查长度
    if (strlen($password) < PASSWORD_MIN_LENGTH) {
        $result['valid'] = false;
        $result['errors'][] = "密码长度至少 " . PASSWORD_MIN_LENGTH . " 位";
    } else {
        $result['score'] += 20;
    }
    
    if (strlen($password) >= 10) {
        $result['score'] += 20;
    }
    
    if (strlen($password) >= 15) {
        $result['score'] += 20;
    }
    
    // 检查是否包含小写字母
    if (preg_match('/[a-z]/', $password)) {
        $result['score'] += 10;
    }
    
    // 检查是否包含大写字母
    if (preg_match('/[A-Z]/', $password)) {
        $result['score'] += 10;
    }
    
    // 检查是否包含数字
    if (preg_match('/[0-9]/', $password)) {
        $result['score'] += 10;
    }
    
    // 检查是否包含特殊字符
    if (preg_match('/[^a-zA-Z0-9]/', $password)) {
        $result['score'] += 10;
    }
    
    // 强度评级
    if ($result['score'] < 40) {
        $result['strength'] = 'weak';
    } elseif ($result['score'] < 70) {
        $result['strength'] = 'medium';
    } else {
        $result['strength'] = 'strong';
    }
    
    return $result;
}

// ============================================================================
// 第六部分：令牌管理函数
// ============================================================================

/**
 * 生成安全令牌
 * 用于 CSRF 保护、邮箱验证等
 * 
 * @param int $length 令牌长度（字节）
 * @return string 十六进制令牌
 */
function generateToken($length = 32) {
    try {
        return bin2hex(random_bytes($length));
    } catch (Exception $e) {
        error_log("令牌生成失败：" . $e->getMessage());
        return bin2hex(mt_rand() . mt_rand() . mt_rand() . mt_rand());
    }
}

/**
 * 生成 CSRF 令牌并存储到会话
 * 
 * @param string $session_key 会话中的令牌键名
 * @return string 生成的令牌
 */
function generateCsrfToken($session_key = 'csrf_token') {
    // 确保会话已启动
    if (session_status() !== PHP_SESSION_ACTIVE) {
        startSecureSession();
    }
    
    // 生成新令牌
    $token = generateToken(32);
    $_SESSION[$session_key] = $token;
    $_SESSION[$session_key . '_time'] = time();
    
    return $token;
}

/**
 * 验证 CSRF 令牌
 * 
 * @param string $token 提交的令牌
 * @param string $session_key 会话中的令牌键名
 * @return bool 验证结果
 */
function verifyCsrfToken($token, $session_key = 'csrf_token') {
    // 确保会话已启动
    if (session_status() !== PHP_SESSION_ACTIVE) {
        startSecureSession();
    }
    
    // 检查令牌是否存在
    if (!isset($_SESSION[$session_key]) || empty($token)) {
        return false;
    }
    
    // 检查令牌时间（5 分钟有效期）
    if (isset($_SESSION[$session_key . '_time'])) {
        if ((time() - $_SESSION[$session_key . '_time']) > 300) {
            unset($_SESSION[$session_key]);
            unset($_SESSION[$session_key . '_time']);
            return false;
        }
    }
    
    // 哈希比较（防时序攻击）
    return hash_equals($_SESSION[$session_key], $token);
}

/**
 * 获取 CSRF 令牌 HTML 隐藏字段
 * 
 * @param string $session_key 会话中的令牌键名
 * @return string HTML 隐藏字段
 */
function csrfField($session_key = 'csrf_token') {
    $token = generateCsrfToken($session_key);
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($token) . '">';
}

// ============================================================================
// 第七部分：记住登录功能
// ============================================================================

/**
 * 设置记住登录 Cookie
 * 
 * @param int $user_id 用户 ID
 * @param string $email 用户邮箱
 * @return bool 设置结果
 */
function setRememberMe($user_id, $email) {
    try {
        // 生成记住令牌
        $token = generateToken(64);
        
        // 存储到数据库（可选，更安全）
        $db = getDB();
        $stmt = $db->prepare("
            INSERT INTO remember_tokens (user_id, token, expires_at, created_at)
            VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 30 DAY), NOW())
        ");
        $stmt->execute([$user_id, hash('sha256', $token)]);
        
        // 设置 cookie
        $cookie_value = base64_encode(json_encode([
            'user_id' => $user_id,
            'email' => $email,
            'token' => $token,
            'time' => time()
        ]));
        
        setcookie(
            'remember_me',
            $cookie_value,
            time() + REMEMBER_ME_LIFETIME,
            '/',
            '',
            false, // 生产环境改为 true（需要 HTTPS）
            true   // HttpOnly
        );
        
        return true;
    } catch (Exception $e) {
        error_log("设置记住登录失败：" . $e->getMessage());
        return false;
    }
}

/**
 * 检查记住登录
 * 
 * @return bool 验证结果
 */
function checkRememberMe() {
    if (!isset($_COOKIE['remember_me'])) {
        return false;
    }
    
    try {
        // 解码 cookie
        $cookie_data = json_decode(base64_decode($_COOKIE['remember_me']), true);
        
        if (!is_array($cookie_data) || !isset($cookie_data['token'])) {
            return false;
        }
        
        // 验证数据库中的令牌
        $db = getDB();
        $stmt = $db->prepare("
            SELECT user_id FROM remember_tokens
            WHERE token = ? AND expires_at > NOW() AND used = 0
        ");
        $stmt->execute([hash('sha256', $cookie_data['token'])]);
        $result = $stmt->fetch();
        
        if ($result) {
            // 恢复会话
            $_SESSION['user_id'] = $result['user_id'];
            
            // 获取用户信息
            $user = getCurrentUser();
            if ($user) {
                $_SESSION['is_admin'] = $user['is_admin'];
                $_SESSION['username'] = $user['username'];
                return true;
            }
        }
        
        return false;
    } catch (Exception $e) {
        error_log("检查记住登录失败：" . $e->getMessage());
        return false;
    }
}

/**
 * 清除记住登录 Cookie
 * 
 * @return void
 */
function clearRememberMeCookie() {
    if (isset($_COOKIE['remember_me'])) {
        setcookie('remember_me', '', time() - 3600, '/');
    }
}

// ============================================================================
// 第八部分：速率限制函数
// ============================================================================

/**
 * 检查登录尝试频率（防暴力破解）
 * 
 * @param string $identifier 标识符（邮箱或 IP）
 * @param int $max_attempts 最大尝试次数
 * @param int $lockout_time 锁定时间（秒）
 * @return array 检查结果
 */
function checkLoginRateLimit($identifier, $max_attempts = LOGIN_MAX_ATTEMPTS, $lockout_time = LOGIN_LOCKOUT_TIME) {
    $lockFile = __DIR__ . '/logs/login_attempts_' . md5($identifier) . '.tmp';
    $lockDir = dirname($lockFile);
    
    // 确保目录存在
    if (!is_dir($lockDir)) {
        @mkdir($lockDir, 0755, true);
    }
    
    // 读取尝试记录
    $attempts = 0;
    $lastAttempt = 0;
    
    if (file_exists($lockFile)) {
        $data = @json_decode(file_get_contents($lockFile), true);
        if (is_array($data)) {
            $attempts = $data['attempts'] ?? 0;
            $lastAttempt = $data['last_attempt'] ?? 0;
        }
    }
    
    // 检查是否已锁定
    $currentTime = time();
    if ($attempts >= $max_attempts && ($currentTime - $lastAttempt) < $lockout_time) {
        $remainingTime = $lockout_time - ($currentTime - $lastAttempt);
        
        logSecurityEvent('LOGIN_LOCKED', [
            'identifier' => $identifier,
            'remaining_time' => $remainingTime,
            'attempts' => $attempts
        ]);
        
        return [
            'allowed' => false,
            'remaining_time' => $remainingTime,
            'attempts' => $attempts
        ];
    }
    
    // 重置计数器（如果锁定时间已过）
    if (($currentTime - $lastAttempt) >= $lockout_time) {
        $attempts = 0;
    }
    
    // 增加尝试次数
    $attempts++;
    @file_put_contents($lockFile, json_encode([
        'attempts' => $attempts,
        'last_attempt' => $currentTime
    ]), LOCK_EX);
    
    return [
        'allowed' => true,
        'remaining_attempts' => $max_attempts - $attempts,
        'attempts' => $attempts
    ];
}

/**
 * 清除登录尝试记录（登录成功后调用）
 * 
 * @param string $identifier 标识符
 * @return void
 */
function clearLoginAttempts($identifier) {
    $lockFile = __DIR__ . '/logs/login_attempts_' . md5($identifier) . '.tmp';
    if (file_exists($lockFile)) {
        @unlink($lockFile);
    }
}

// ============================================================================
// 第九部分：数据库连接函数
// ============================================================================

/**
 * 获取数据库连接
 * 使用单例模式，避免重复连接
 * 
 * @return PDO 数据库连接对象
 */
function getDB() {
    static $pdo = null;
    
    if ($pdo === null) {
        try {
            // 确保配置已加载
            if (!defined('DB_HOST')) {
                $configFile = __DIR__ . '/config.php';
                if (file_exists($configFile)) {
                    require_once $configFile;
                } else {
                    throw new Exception("配置文件 config.php 不存在");
                }
            }
            
            // 创建 PDO 连接
            $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_PERSISTENT => false
            ];
            
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
            
            // 设置时区
            $pdo->exec("SET time_zone = '+08:00'");
            
        } catch (PDOException $e) {
            error_log('数据库连接失败：' . $e->getMessage());
            die("数据库连接失败，请联系管理员");
        } catch (Exception $e) {
            error_log('配置加载失败：' . $e->getMessage());
            die("系统配置错误，请联系管理员");
        }
    }
    
    return $pdo;
}

// ============================================================================
// 第十部分：用户信息函数
// ============================================================================

/**
 * 获取当前登录用户信息
 * 
 * @return array|null 用户信息或 null
 */
function getCurrentUser() {
    // 确保会话已启动
    if (session_status() !== PHP_SESSION_ACTIVE) {
        startSecureSession();
    }
    
    // 检查登录状态
    if (!isset($_SESSION['user_id'])) {
        return null;
    }
    
    try {
        $db = getDB();
        $stmt = $db->prepare("
            SELECT id, username, email, points, is_admin, is_banned, avatar, created_at, last_login 
            FROM users 
            WHERE id = ?
        ");
        $stmt->execute([$_SESSION['user_id']]);
        return $stmt->fetch();
    } catch (Exception $e) {
        error_log("获取用户信息失败：" . $e->getMessage());
        return null;
    }
}

/**
 * 获取用户 ID
 * 
 * @return int|null 用户 ID 或 null
 */
function getCurrentUserId() {
    if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['user_id'])) {
        return (int)$_SESSION['user_id'];
    }
    return null;
}

/**
 * 检查当前用户是否是管理员
 * 
 * @return bool 是否管理员
 */
function isCurrentUserAdmin() {
    if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['is_admin'])) {
        return (bool)$_SESSION['is_admin'];
    }
    return false;
}

// ============================================================================
// 第十一部分：安全日志函数
// ============================================================================

/**
 * 记录安全日志
 * 
 * @param string $action 操作类型
 * @param array $data 附加数据
 * @return bool 记录结果
 */
function logSecurityEvent($action, $data = []) {
    $logFile = __DIR__ . '/logs/security.log';
    $logDir = dirname($logFile);
    
    // 确保日志目录存在
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0755, true);
    }
    
    // 确保会话已启动
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @startSecureSession();
    }
    
    // 构建日志条目
    $logEntry = sprintf(
        "[%s] 动作：%s | 用户 ID: %s | IP: %s | UA: %s | 数据：%s\r\n",
        date('Y-m-d H:i:s'),
        $action,
        $_SESSION['user_id'] ?? '未登录',
        getClientIP(),
        substr($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown', 0, 100),
        json_encode($data, JSON_UNESCAPED_UNICODE)
    );
    
    // 写入日志（追加模式）
    $result = @file_put_contents($logFile, $logEntry, FILE_APPEND | LOCK_EX);
    
    return $result !== false;
}

/**
 * 记录登录日志
 * 
 * @param int $user_id 用户 ID
 * @param bool $success 是否成功
 * @param string $reason 失败原因
 * @return bool 记录结果
 */
function logLoginEvent($user_id, $success, $reason = '') {
    return logSecurityEvent($success ? 'LOGIN_SUCCESS' : 'LOGIN_FAILED', [
        'user_id' => $user_id,
        'reason' => $reason
    ]);
}

// ============================================================================
// 第十二部分：退出登录函数
// ============================================================================

/**
 * 安全退出登录
 * 
 * @param string $redirect_url 重定向地址
 * @return void
 */
function logout($redirect_url = 'login.php') {
    // 记录退出日志
    logSecurityEvent('LOGOUT', [
        'user_id' => $_SESSION['user_id'] ?? null
    ]);
    
    // 清除所有会话数据
    $_SESSION = [];
    
    // 删除会话 cookie
    if (isset($_COOKIE[session_name()])) {
        setcookie(session_name(), '', time() - 3600, '/');
    }
    
    // 销毁会话
    destroySession();
    
    // 删除记住登录的 cookie
    clearRememberMeCookie();
    
    // 重定向到登录页
    header('Location: ' . $redirect_url);
    exit();
}

// ============================================================================
// 第十三部分：辅助函数
// ============================================================================

/**
 * 获取客户端 IP 地址
 * 
 * @return string IP 地址
 */
function getClientIP() {
    $ip = '0.0.0.0';
    
    if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
        $ip = $_SERVER['HTTP_CLIENT_IP'];
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ip = $_SERVER['HTTP_X_FORWARDED_FOR'];
    } elseif (!empty($_SERVER['REMOTE_ADDR'])) {
        $ip = $_SERVER['REMOTE_ADDR'];
    }
    
    // 验证 IP 格式
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        $ip = '0.0.0.0';
    }
    
    return $ip;
}

/**
 * 安全重定向（防止开放重定向攻击）
 * 
 * @param string $url 重定向地址
 * @param string $default 默认地址
 * @return void
 */
function safeRedirect($url, $default = 'index.php') {
    // 检查是否是内部 URL
    $allowed_hosts = [
        $_SERVER['HTTP_HOST'] ?? 'localhost',
        'localhost',
        '127.0.0.1'
    ];
    
    // 解析 URL
    $parsed = parse_url($url);
    
    // 如果是相对路径，允许
    if (!isset($parsed['host'])) {
        // 确保不以 // 开头（协议相对 URL）
        if (strpos($url, '//') !== 0) {
            header('Location: ' . $url);
            exit();
        }
    }
    
    // 如果是绝对 URL，检查主机是否允许
    if (isset($parsed['host']) && in_array($parsed['host'], $allowed_hosts)) {
        header('Location: ' . $url);
        exit();
    }
    
    // 不合法的 URL，使用默认地址
    header('Location: ' . $default);
    exit();
}

/**
 * 清理输入数据
 * 
 * @param string $data 输入数据
 * @return string 清理后的数据
 */
function sanitizeInput($data) {
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}

/**
 * 验证邮箱格式
 * 
 * @param string $email 邮箱地址
 * @return bool 验证结果
 */
function validateEmail($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * 要求 HTTPS（生产环境使用）
 * 
 * @return void
 */
function requireHttps() {
    if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] !== 'on') {
        // 开发环境不强制 HTTPS
        if (in_array(getClientIP(), ['127.0.0.1', '::1', 'localhost'])) {
            return;
        }
        
        header('Location: https://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI']);
        exit();
    }
}

// ============================================================================
// 第十四部分：初始化
// ============================================================================

/**
 * 初始化 auth 模块
 * 在包含此文件后自动调用
 */
function initAuth() {
    // 定义访问标识
    if (!defined('ACCESS_ALLOWED')) {
        define('ACCESS_ALLOWED', true);
    }
    
    // 设置错误处理
    error_reporting(E_ALL);
    ini_set('display_errors', 0);
    ini_set('log_errors', 1);
    
    // 确保日志目录存在
    $logDir = __DIR__ . '/logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0755, true);
    }
}

// 自动初始化
initAuth();

// ============================================================================
// 文件结束
// ============================================================================
?>