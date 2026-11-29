<?php
/**
 * 九环互联业务系统 - 管理后台完整版
 * 文件位置：/admin/index.php
 *
 * 修复重点：
 * 1. 取消操作密码
 * 2. 防止白屏
 * 3. 自动建表/补字段
 * 4. 英雄板块与站点信息全部存入 MySQL
 * 5. 产品、公告、用户、下载、优惠码等完整管理
 * 6. 图表使用真实数据，不再 rand 模拟
 */

ob_start();

error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('log_errors', 1);

$rootDir = dirname(__DIR__);
$configFile = $rootDir . '/config.php';

if (!is_file($configFile)) {
    die('<div style="font-family:sans-serif;padding:40px;"><h3>系统未安装</h3><p>找不到 config.php，请先访问 <a href="../install.php">install.php</a> 完成安装。</p></div>');
}

require_once $configFile;

// config.php 可能关闭了错误显示，这里重新打开，方便排查白屏
error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('log_errors', 1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* ============================= 基础工具函数 ============================= */

if (!function_exists('e')) {
    function e($value)
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('getDB')) {
    function getDB()
    {
        static $pdo = null;

        if ($pdo === null) {
            if (!defined('DB_HOST') || !defined('DB_NAME') || !defined('DB_USER') || !defined('DB_PASS')) {
                throw new Exception('数据库配置缺失，请检查 config.php');
            }

            $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        }

        return $pdo;
    }
}

if (!function_exists('hashPassword')) {
    function hashPassword($password)
    {
        return password_hash($password, PASSWORD_DEFAULT, ['cost' => 12]);
    }
}

if (!function_exists('verifyPassword')) {
    function verifyPassword($password, $hash)
    {
        return password_verify($password, $hash);
    }
}

if (!function_exists('formatFileSize')) {
    function formatFileSize($bytes)
    {
        $bytes = (float)$bytes;
        if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2) . ' GB';
        if ($bytes >= 1048576) return number_format($bytes / 1048576, 2) . ' MB';
        if ($bytes >= 1024) return number_format($bytes / 1024, 2) . ' KB';
        return $bytes . ' B';
    }
}

if (!function_exists('setWebsiteName')) {
    function setWebsiteName($name)
    {
        global $rootDir;
        $configFile = $rootDir . '/config.php';

        if (!is_file($configFile) || !is_writable($configFile)) {
            return false;
        }

        $content = file_get_contents($configFile);
        $newContent = preg_replace(
            "/define\('WEBSITE_NAME',\s*'.*?'\);/",
            "define('WEBSITE_NAME', '" . addslashes($name) . "');",
            $content
        );

        if ($newContent === null || $newContent === $content) {
            // 如果 config.php 中没有 WEBSITE_NAME 定义，尝试追加
            if (stripos($content, "define('WEBSITE_NAME'") === false) {
                $newContent = rtrim($content) . "\ndefine('WEBSITE_NAME', '" . addslashes($name) . "');\n";
            } else {
                return false;
            }
        }

        return file_put_contents($configFile, $newContent) !== false;
    }
}

function tblExists(PDO $db, $table)
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

function colExists(PDO $db, $table, $column)
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetchColumn() > 0;
}

function addCol(PDO $db, $table, $column, $definition)
{
    if (tblExists($db, $table) && !colExists($db, $table, $column)) {
        $db->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
    }
}

function safeUnlink($rootDir, $relativePath)
{
    if (!$relativePath) return;

    $relativePath = str_replace('\\', '/', trim($relativePath, '/'));
    if ($relativePath === '' || strpos($relativePath, '..') !== false) return;

    $fullPath = $rootDir . '/' . $relativePath;
    if (is_file($fullPath)) {
        @unlink($fullPath);
    }
}

function safeUpload(array $file, $absDir, $relativePrefix, array $allowExt, $prefix)
{
    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        return null;
    }

    if (($file['size'] ?? 0) <= 0) {
        throw new Exception('上传文件为空');
    }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowExt, true)) {
        throw new Exception('不允许的文件类型：' . $ext);
    }

    if (!is_dir($absDir)) {
        if (!@mkdir($absDir, 0755, true)) {
            throw new Exception('无法创建上传目录：' . $absDir);
        }
    }

    if (!is_writable($absDir)) {
        throw new Exception('上传目录不可写：' . $absDir);
    }

    $fileName = $prefix . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $absPath = rtrim($absDir, '/') . '/' . $fileName;

    if (!move_uploaded_file($file['tmp_name'], $absPath)) {
        throw new Exception('文件保存失败');
    }

    return rtrim($relativePrefix, '/') . '/' . $fileName;
}

function saveSetting(PDO $db, $key, $value)
{
    $value = (string)$value;
    $stmt = $db->prepare("SELECT id FROM settings WHERE setting_key = ? LIMIT 1");
    $stmt->execute([$key]);
    $row = $stmt->fetch();

    if ($row) {
        $db->prepare("UPDATE settings SET setting_value = ?, updated_at = NOW() WHERE id = ?")
            ->execute([$value, $row['id']]);
    } else {
        $db->prepare("INSERT INTO settings (setting_key, setting_value, description, updated_at) VALUES (?, ?, ?, NOW())")
            ->execute([$key, $value, $key]);
    }
}

function savePage(PDO $db, $pageKey, $title, $content)
{
    $stmt = $db->prepare("SELECT id FROM site_pages WHERE page_key = ? LIMIT 1");
    $stmt->execute([$pageKey]);
    $row = $stmt->fetch();

    if ($row) {
        $db->prepare("UPDATE site_pages SET title = ?, content = ?, updated_at = NOW() WHERE id = ?")
            ->execute([$title, $content, $row['id']]);
    } else {
        $db->prepare("INSERT INTO site_pages (page_key, title, content, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")
            ->execute([$pageKey, $title, $content]);
    }
}

function adminChangePoints(PDO $db, $userId, $delta, $reason)
{
    $userId = (int)$userId;
    $delta = (int)$delta;
    $reason = trim((string)$reason) ?: '管理员调整';

    if ($delta === 0) return 0;

    $stmt = $db->prepare("SELECT points FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

    if (!$user) {
        throw new Exception('用户不存在');
    }

    $currentPoints = (int)($user['points'] ?? 0);

    if ($delta < 0 && $currentPoints + $delta < 0) {
        $delta = -$currentPoints;
    }

    if ($delta === 0) return 0;

    $db->beginTransaction();

    try {
        $db->prepare("INSERT INTO points_log (user_id, points_change, reason, created_at) VALUES (?, ?, ?, NOW())")
            ->execute([$userId, $delta, $reason]);

        $db->prepare("UPDATE users SET points = points + ? WHERE id = ?")
            ->execute([$delta, $userId]);

        $db->commit();
    } catch (Throwable $ex) {
        $db->rollBack();
        throw $ex;
    }

    return $delta;
}

function old($key, $default = '')
{
    global $OLD_INPUT;
    $value = $OLD_INPUT[$key] ?? $default;
    return is_scalar($value) ? (string)$value : (string)$default;
}

function setFlash($type, $message)
{
    $_SESSION['admin_flash'][$type] = $message;
}

function redirectTab($tab)
{
    header('Location: index.php?tab=' . urlencode($tab));
    exit;
}

/* ============================= 数据库连接 ============================= */

try {
    $db = getDB();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (Throwable $ex) {
    die('<div style="font-family:sans-serif;padding:40px;color:#dc3545;"><h3>数据库连接失败</h3><p>' . e($ex->getMessage()) . '</p></div>');
}

/* ============================= 自动建表 / 补字段 ============================= */

try {
    $db->exec("CREATE TABLE IF NOT EXISTS `users` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `username` VARCHAR(50) NOT NULL,
        `email` VARCHAR(100) NOT NULL,
        `password` VARCHAR(255) NOT NULL,
        `points` INT NOT NULL DEFAULT 0,
        `is_admin` TINYINT(1) NOT NULL DEFAULT 0,
        `is_banned` TINYINT(1) NOT NULL DEFAULT 0,
        `avatar` VARCHAR(500) DEFAULT NULL,
        `created_at` DATETIME DEFAULT NULL,
        `last_login` DATETIME DEFAULT NULL,
        UNIQUE KEY `uk_username` (`username`),
        UNIQUE KEY `uk_email` (`email`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS `settings` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `setting_key` VARCHAR(64) NOT NULL,
        `setting_value` TEXT,
        `description` VARCHAR(255) DEFAULT NULL,
        `updated_at` DATETIME DEFAULT NULL,
        UNIQUE KEY `uk_setting_key` (`setting_key`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS `homepage_hero` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `image_path` VARCHAR(500) NOT NULL DEFAULT 'logo/yxbeijin.png',
        `video_path` VARCHAR(500) DEFAULT NULL,
        `global_logo_path` VARCHAR(500) DEFAULT NULL,
        `custom_bg_path` VARCHAR(500) DEFAULT NULL,
        `title` VARCHAR(200) NOT NULL DEFAULT '九环互联业务系统',
        `subtitle` VARCHAR(500) NOT NULL DEFAULT '安全 · 高速 · 稳定 · 值得信赖',
        `button_text` VARCHAR(100) NOT NULL DEFAULT '立即体验',
        `button_link` VARCHAR(500) NOT NULL DEFAULT '#products',
        `is_active` TINYINT(1) NOT NULL DEFAULT 1,
        `maintenance_mode` TINYINT(1) NOT NULL DEFAULT 0,
        `created_at` DATETIME DEFAULT NULL,
        `updated_at` DATETIME DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS `products` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `name` VARCHAR(100) NOT NULL,
        `description` TEXT,
        `price_points` INT NOT NULL DEFAULT 0,
        `duration_days` INT NOT NULL DEFAULT 30,
        `is_active` TINYINT(1) NOT NULL DEFAULT 1,
        `created_at` DATETIME DEFAULT NULL,
        `updated_at` DATETIME DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS `announcements` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `title` VARCHAR(200) NOT NULL,
        `content` TEXT NOT NULL,
        `is_active` TINYINT(1) NOT NULL DEFAULT 1,
        `created_at` DATETIME DEFAULT NULL,
        `updated_at` DATETIME DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS `navigation_links` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `label` VARCHAR(100) NOT NULL,
        `url` VARCHAR(500) NOT NULL,
        `sort_order` INT NOT NULL DEFAULT 0,
        `is_active` TINYINT(1) NOT NULL DEFAULT 1,
        `created_at` DATETIME DEFAULT NULL,
        `updated_at` DATETIME DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS `links` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `name` VARCHAR(100) NOT NULL,
        `url` VARCHAR(500) NOT NULL,
        `description` VARCHAR(255) DEFAULT NULL,
        `sort_order` INT NOT NULL DEFAULT 0,
        `is_active` TINYINT(1) NOT NULL DEFAULT 1,
        `created_at` DATETIME DEFAULT NULL,
        `updated_at` DATETIME DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS `custom_sections` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `title` VARCHAR(200) NOT NULL,
        `content` LONGTEXT,
        `sort_order` INT NOT NULL DEFAULT 0,
        `is_active` TINYINT(1) NOT NULL DEFAULT 1,
        `created_at` DATETIME DEFAULT NULL,
        `updated_at` DATETIME DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS `site_pages` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `page_key` VARCHAR(50) NOT NULL,
        `title` VARCHAR(200) NOT NULL,
        `content` LONGTEXT,
        `created_at` DATETIME DEFAULT NULL,
        `updated_at` DATETIME DEFAULT NULL,
        UNIQUE KEY `uk_page_key` (`page_key`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS `download_files` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `title` VARCHAR(200) NOT NULL,
        `description` TEXT,
        `file_path` VARCHAR(500) NOT NULL,
        `file_size` VARCHAR(50) NOT NULL DEFAULT '0 B',
        `version` VARCHAR(50) NOT NULL DEFAULT '1.0',
        `category` VARCHAR(50) NOT NULL DEFAULT 'other',
        `download_count` INT NOT NULL DEFAULT 0,
        `is_active` TINYINT(1) NOT NULL DEFAULT 1,
        `created_at` DATETIME DEFAULT NULL,
        `updated_at` DATETIME DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS `discount_codes` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `code` VARCHAR(50) NOT NULL,
        `points_value` INT NOT NULL DEFAULT 0,
        `is_used` TINYINT(1) NOT NULL DEFAULT 0,
        `used_by` INT UNSIGNED DEFAULT NULL,
        `used_at` DATETIME DEFAULT NULL,
        `expires_at` DATETIME DEFAULT NULL,
        `created_at` DATETIME DEFAULT NULL,
        UNIQUE KEY `uk_code` (`code`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS `points_log` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT UNSIGNED NOT NULL,
        `points_change` INT NOT NULL,
        `reason` VARCHAR(191) NOT NULL DEFAULT '',
        `created_at` DATETIME DEFAULT NULL,
        KEY `idx_user_created` (`user_id`, `created_at`),
        KEY `idx_created` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS `sign_ins` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT UNSIGNED NOT NULL,
        `sign_date` DATE NOT NULL,
        `points_awarded` INT NOT NULL DEFAULT 0,
        `created_at` DATETIME DEFAULT NULL,
        UNIQUE KEY `uk_user_date` (`user_id`, `sign_date`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS `orders` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT UNSIGNED NOT NULL,
        `product_id` INT UNSIGNED NOT NULL,
        `points_used` INT NOT NULL DEFAULT 0,
        `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
        `created_at` DATETIME DEFAULT NULL,
        KEY `idx_user_status` (`user_id`, `status`),
        KEY `idx_product` (`product_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS `login_logs` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT UNSIGNED NOT NULL,
        `ip_address` VARCHAR(64) DEFAULT NULL,
        `user_agent` VARCHAR(255) DEFAULT NULL,
        `login_time` DATETIME DEFAULT NULL,
        KEY `idx_user` (`user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // 兼容旧数据库补字段
    addCol($db, 'users', 'points', 'INT NOT NULL DEFAULT 0');
    addCol($db, 'users', 'is_admin', 'TINYINT(1) NOT NULL DEFAULT 0');
    addCol($db, 'users', 'is_banned', 'TINYINT(1) NOT NULL DEFAULT 0');
    addCol($db, 'users', 'avatar', 'VARCHAR(500) DEFAULT NULL');
    addCol($db, 'users', 'created_at', 'DATETIME DEFAULT NULL');
    addCol($db, 'users', 'last_login', 'DATETIME DEFAULT NULL');

    addCol($db, 'homepage_hero', 'image_path', "VARCHAR(500) NOT NULL DEFAULT 'logo/yxbeijin.png'");
    addCol($db, 'homepage_hero', 'video_path', 'VARCHAR(500) DEFAULT NULL');
    addCol($db, 'homepage_hero', 'global_logo_path', 'VARCHAR(500) DEFAULT NULL');
    addCol($db, 'homepage_hero', 'custom_bg_path', 'VARCHAR(500) DEFAULT NULL');
    addCol($db, 'homepage_hero', 'title', "VARCHAR(200) NOT NULL DEFAULT '九环互联业务系统'");
    addCol($db, 'homepage_hero', 'subtitle', "VARCHAR(500) NOT NULL DEFAULT '安全 · 高速 · 稳定 · 值得信赖'");
    addCol($db, 'homepage_hero', 'button_text', "VARCHAR(100) NOT NULL DEFAULT '立即体验'");
    addCol($db, 'homepage_hero', 'button_link', "VARCHAR(500) NOT NULL DEFAULT '#products'");
    addCol($db, 'homepage_hero', 'is_active', 'TINYINT(1) NOT NULL DEFAULT 1');
    addCol($db, 'homepage_hero', 'maintenance_mode', 'TINYINT(1) NOT NULL DEFAULT 0');
    addCol($db, 'homepage_hero', 'created_at', 'DATETIME DEFAULT NULL');
    addCol($db, 'homepage_hero', 'updated_at', 'DATETIME DEFAULT NULL');

    addCol($db, 'products', 'description', 'TEXT');
    addCol($db, 'products', 'is_active', 'TINYINT(1) NOT NULL DEFAULT 1');
    addCol($db, 'products', 'created_at', 'DATETIME DEFAULT NULL');
    addCol($db, 'products', 'updated_at', 'DATETIME DEFAULT NULL');

    addCol($db, 'announcements', 'is_active', 'TINYINT(1) NOT NULL DEFAULT 1');
    addCol($db, 'announcements', 'created_at', 'DATETIME DEFAULT NULL');
    addCol($db, 'announcements', 'updated_at', 'DATETIME DEFAULT NULL');

    addCol($db, 'navigation_links', 'sort_order', 'INT NOT NULL DEFAULT 0');
    addCol($db, 'navigation_links', 'is_active', 'TINYINT(1) NOT NULL DEFAULT 1');
    addCol($db, 'navigation_links', 'created_at', 'DATETIME DEFAULT NULL');
    addCol($db, 'navigation_links', 'updated_at', 'DATETIME DEFAULT NULL');

    addCol($db, 'links', 'description', 'VARCHAR(255) DEFAULT NULL');
    addCol($db, 'links', 'sort_order', 'INT NOT NULL DEFAULT 0');
    addCol($db, 'links', 'is_active', 'TINYINT(1) NOT NULL DEFAULT 1');
    addCol($db, 'links', 'created_at', 'DATETIME DEFAULT NULL');
    addCol($db, 'links', 'updated_at', 'DATETIME DEFAULT NULL');

    addCol($db, 'custom_sections', 'content', 'LONGTEXT');
    addCol($db, 'custom_sections', 'sort_order', 'INT NOT NULL DEFAULT 0');
    addCol($db, 'custom_sections', 'is_active', 'TINYINT(1) NOT NULL DEFAULT 1');
    addCol($db, 'custom_sections', 'created_at', 'DATETIME DEFAULT NULL');
    addCol($db, 'custom_sections', 'updated_at', 'DATETIME DEFAULT NULL');

    addCol($db, 'site_pages', 'title', 'VARCHAR(200) NOT NULL');
    addCol($db, 'site_pages', 'content', 'LONGTEXT');
    addCol($db, 'site_pages', 'created_at', 'DATETIME DEFAULT NULL');
    addCol($db, 'site_pages', 'updated_at', 'DATETIME DEFAULT NULL');

    addCol($db, 'download_files', 'description', 'TEXT');
    addCol($db, 'download_files', 'file_size', "VARCHAR(50) NOT NULL DEFAULT '0 B'");
    addCol($db, 'download_files', 'version', "VARCHAR(50) NOT NULL DEFAULT '1.0'");
    addCol($db, 'download_files', 'category', "VARCHAR(50) NOT NULL DEFAULT 'other'");
    addCol($db, 'download_files', 'download_count', 'INT NOT NULL DEFAULT 0');
    addCol($db, 'download_files', 'is_active', 'TINYINT(1) NOT NULL DEFAULT 1');
    addCol($db, 'download_files', 'created_at', 'DATETIME DEFAULT NULL');
    addCol($db, 'download_files', 'updated_at', 'DATETIME DEFAULT NULL');

    addCol($db, 'discount_codes', 'is_used', 'TINYINT(1) NOT NULL DEFAULT 0');
    addCol($db, 'discount_codes', 'used_by', 'INT UNSIGNED DEFAULT NULL');
    addCol($db, 'discount_codes', 'used_at', 'DATETIME DEFAULT NULL');
    addCol($db, 'discount_codes', 'expires_at', 'DATETIME DEFAULT NULL');
    addCol($db, 'discount_codes', 'created_at', 'DATETIME DEFAULT NULL');

    addCol($db, 'points_log', 'reason', "VARCHAR(191) NOT NULL DEFAULT ''");
    addCol($db, 'points_log', 'created_at', 'DATETIME DEFAULT NULL');

    addCol($db, 'orders', 'status', "VARCHAR(20) NOT NULL DEFAULT 'pending'");
    addCol($db, 'orders', 'created_at', 'DATETIME DEFAULT NULL');
} catch (Throwable $ex) {
    die('<div style="font-family:sans-serif;padding:40px;color:#dc3545;"><h3>数据库结构初始化失败</h3><p>' . e($ex->getMessage()) . '</p></div>');
}

/* ============================= 管理员鉴权 ============================= */

if (empty($_SESSION['user_id'])) {
    header('Location: ../login.php?redirect=' . urlencode('/admin/index.php'));
    exit;
}

$stmt = $db->prepare("SELECT id, username, email, password, points, is_admin, is_banned FROM users WHERE id = ?");
$stmt->execute([(int)$_SESSION['user_id']]);
$currentUser = $stmt->fetch();

if (!$currentUser || (int)$currentUser['is_admin'] !== 1 || (int)$currentUser['is_banned'] === 1) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();

    header('Location: ../login.php?error=no_permission');
    exit;
}

$_SESSION['is_admin'] = 1;
$_SESSION['username'] = $currentUser['username'];

/* ============================= Tab 定义 ============================= */

$TABS = [
    'dashboard',
    'site',
    'products',
    'announcements',
    'navigation',
    'links',
    'sections',
    'pages',
    'downloads',
    'coupons',
    'users',
    'admins',
    'account',
];

$tab = $_POST['tab'] ?? $_GET['tab'] ?? 'dashboard';
if (!in_array($tab, $TABS, true)) {
    $tab = 'dashboard';
}

/* ============================= 处理 POST 提交 ============================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim($_POST['action'] ?? '');
    $_SESSION['old_input'] = $_POST;

    try {
        switch ($action) {
            case 'save_site_info':
                $websiteName = trim($_POST['website_name'] ?? '');
                $companyName = trim($_POST['company_name'] ?? '');
                $companyNameEn = trim($_POST['company_name_en'] ?? '');
                $icpNumber = trim($_POST['icp_number'] ?? '');
                $copyrightYear = trim($_POST['copyright_year'] ?? date('Y'));
                $contactEmail = trim($_POST['contact_email'] ?? '');
                $dpoEmail = trim($_POST['dpo_email'] ?? '');
                $companyAddress = trim($_POST['company_address'] ?? '');

                if ($websiteName === '') {
                    throw new Exception('网站名称不能为空');
                }

                if ($contactEmail !== '' && !filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) {
                    throw new Exception('客服邮箱格式不正确');
                }

                if ($dpoEmail !== '' && !filter_var($dpoEmail, FILTER_VALIDATE_EMAIL)) {
                    throw new Exception('数据保护官邮箱格式不正确');
                }

                saveSetting($db, 'website_name', $websiteName);
                saveSetting($db, 'company_name', $companyName);
                saveSetting($db, 'company_name_en', $companyNameEn);
                saveSetting($db, 'icp_number', $icpNumber);
                saveSetting($db, 'copyright_year', $copyrightYear);
                saveSetting($db, 'contact_email', $contactEmail);
                saveSetting($db, 'dpo_email', $dpoEmail);
                saveSetting($db, 'company_address', $companyAddress);

                $configMsg = '';
                if (setWebsiteName($websiteName)) {
                    $configMsg = '，并已同步 config.php';
                } elseif (!is_writable($configFile)) {
                    $configMsg = '（config.php 不可写，仅保存到数据库）';
                }

                setFlash('success', '站点信息保存成功' . $configMsg);
                unset($_SESSION['old_input']);
                redirectTab('site');

            case 'update_hero':
                $heroTitle = trim($_POST['hero_title'] ?? '');
                $heroSubtitle = trim($_POST['hero_subtitle'] ?? '');
                $heroButtonText = trim($_POST['hero_button_text'] ?? '');
                $heroButtonLink = trim($_POST['hero_button_link'] ?? '');
                $maintenanceMode = !empty($_POST['maintenance_mode']) ? 1 : 0;

                if ($heroTitle === '') {
                    throw new Exception('主标题不能为空');
                }

                if ($heroButtonText === '') {
                    throw new Exception('按钮文字不能为空');
                }

                $stmt = $db->prepare("SELECT * FROM homepage_hero WHERE is_active = 1 LIMIT 1");
                $stmt->execute();
                $heroRow = $stmt->fetch();

                if (!$heroRow) {
                    $db->prepare("INSERT INTO homepage_hero (image_path, video_path, global_logo_path, custom_bg_path, title, subtitle, button_text, button_link, is_active, maintenance_mode, created_at, updated_at)
                                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, NOW(), NOW())")
                        ->execute([
                            'logo/yxbeijin.png',
                            null,
                            'logo/r.png',
                            null,
                            $heroTitle,
                            $heroSubtitle,
                            $heroButtonText,
                            $heroButtonLink,
                            $maintenanceMode
                        ]);

                    $stmt->execute();
                    $heroRow = $stmt->fetch();
                }

                $uploadDir = $rootDir . '/uploads/hero';
                $relativePrefix = 'uploads/hero';

                $imagePath = $heroRow['image_path'] ?? 'logo/yxbeijin.png';
                if (isset($_FILES['hero_image']) && $_FILES['hero_image']['error'] === UPLOAD_ERR_OK) {
                    $newImage = safeUpload(
                        $_FILES['hero_image'],
                        $uploadDir,
                        $relativePrefix,
                        ['jpg', 'jpeg', 'png', 'webp', 'gif'],
                        'hero_img'
                    );
                    if ($newImage) {
                        safeUnlink($rootDir, $imagePath);
                        $imagePath = $newImage;
                    }
                }

                $videoPath = $heroRow['video_path'] ?? null;
                if (isset($_FILES['hero_video']) && $_FILES['hero_video']['error'] === UPLOAD_ERR_OK) {
                    $newVideo = safeUpload(
                        $_FILES['hero_video'],
                        $uploadDir,
                        $relativePrefix,
                        ['mp4', 'webm', 'ogg'],
                        'hero_vid'
                    );
                    if ($newVideo) {
                        safeUnlink($rootDir, $videoPath);
                        $videoPath = $newVideo;
                    }
                }

                $logoPath = $heroRow['global_logo_path'] ?? null;
                if (isset($_FILES['global_logo']) && $_FILES['global_logo']['error'] === UPLOAD_ERR_OK) {
                    $newLogo = safeUpload(
                        $_FILES['global_logo'],
                        $uploadDir,
                        $relativePrefix,
                        ['png', 'jpg', 'jpeg', 'webp', 'svg', 'ico'],
                        'global_logo'
                    );
                    if ($newLogo) {
                        safeUnlink($rootDir, $logoPath);
                        $logoPath = $newLogo;
                    }
                }

                $customBgPath = $heroRow['custom_bg_path'] ?? null;
                if (isset($_FILES['custom_bg']) && $_FILES['custom_bg']['error'] === UPLOAD_ERR_OK) {
                    $newBg = safeUpload(
                        $_FILES['custom_bg'],
                        $uploadDir,
                        $relativePrefix,
                        ['jpg', 'jpeg', 'png', 'webp', 'gif'],
                        'custom_bg'
                    );
                    if ($newBg) {
                        safeUnlink($rootDir, $customBgPath);
                        $customBgPath = $newBg;
                    }
                }

                $db->prepare("UPDATE homepage_hero
                               SET image_path = ?, video_path = ?, global_logo_path = ?, custom_bg_path = ?,
                                   title = ?, subtitle = ?, button_text = ?, button_link = ?,
                                   maintenance_mode = ?, updated_at = NOW()
                               WHERE id = ?")
                    ->execute([
                        $imagePath,
                        $videoPath,
                        $logoPath,
                        $customBgPath,
                        $heroTitle,
                        $heroSubtitle,
                        $heroButtonText,
                        $heroButtonLink,
                        $maintenanceMode,
                        $heroRow['id']
                    ]);

                setFlash('success', '英雄板块配置更新成功');
                unset($_SESSION['old_input']);
                redirectTab('site');

            case 'update_page':
                $pageKey = trim($_POST['page_key'] ?? '');
                $pageTitle = trim($_POST['page_title'] ?? '');
                $pageContent = trim($_POST['page_content'] ?? '');

                if (!in_array($pageKey, ['privacy', 'terms'], true)) {
                    throw new Exception('页面标识无效');
                }

                if ($pageTitle === '') {
                    throw new Exception('页面标题不能为空');
                }

                savePage($db, $pageKey, $pageTitle, $pageContent);
                setFlash('success', '页面内容更新成功');
                unset($_SESSION['old_input']);
                redirectTab('pages');

            case 'change_account':
                $newUsername = trim($_POST['new_username'] ?? '');
                $newEmail = trim($_POST['new_email'] ?? '');

                if ($newUsername === '' || $newEmail === '') {
                    throw new Exception('用户名和邮箱不能为空');
                }

                if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
                    throw new Exception('邮箱格式不正确');
                }

                $stmt = $db->prepare("SELECT id FROM users WHERE (username = ? OR email = ?) AND id != ? LIMIT 1");
                $stmt->execute([$newUsername, $newEmail, (int)$_SESSION['user_id']]);

                if ($stmt->fetch()) {
                    throw new Exception('用户名或邮箱已被占用');
                }

                $db->prepare("UPDATE users SET username = ?, email = ? WHERE id = ?")
                    ->execute([$newUsername, $newEmail, (int)$_SESSION['user_id']]);

                $_SESSION['username'] = $newUsername;
                $currentUser['username'] = $newUsername;
                $currentUser['email'] = $newEmail;

                setFlash('success', '账号资料修改成功');
                unset($_SESSION['old_input']);
                redirectTab('account');

            case 'change_password':
                $currentPassword = $_POST['current_password'] ?? '';
                $newPassword = $_POST['new_password'] ?? '';
                $confirmPassword = $_POST['confirm_password'] ?? '';

                $stmt = $db->prepare("SELECT password FROM users WHERE id = ?");
                $stmt->execute([(int)$_SESSION['user_id']]);
                $account = $stmt->fetch();

                if (!$account || !verifyPassword($currentPassword, $account['password'])) {
                    throw new Exception('当前密码错误');
                }

                if ($newPassword !== $confirmPassword) {
                    throw new Exception('两次新密码不一致');
                }

                if (strlen($newPassword) < 8) {
                    throw new Exception('新密码长度至少 8 位');
                }

                $db->prepare("UPDATE users SET password = ? WHERE id = ?")
                    ->execute([hashPassword($newPassword), (int)$_SESSION['user_id']]);

                setFlash('success', '密码修改成功');
                unset($_SESSION['old_input']);
                redirectTab('account');

            case 'add_product':
                $name = trim($_POST['name'] ?? '');
                $description = trim($_POST['description'] ?? '');
                $pricePoints = (int)($_POST['price_points'] ?? 0);
                $durationDays = (int)($_POST['duration_days'] ?? 0);

                if ($name === '') throw new Exception('产品名称不能为空');
                if ($pricePoints < 0) throw new Exception('积分不能小于 0');
                if ($durationDays <= 0) throw new Exception('有效天数必须大于 0');

                $db->prepare("INSERT INTO products (name, description, price_points, duration_days, is_active, created_at, updated_at)
                              VALUES (?, ?, ?, ?, 1, NOW(), NOW())")
                    ->execute([$name, $description, $pricePoints, $durationDays]);

                setFlash('success', '产品添加成功');
                unset($_SESSION['old_input']);
                redirectTab('products');

            case 'update_product':
                $id = (int)($_POST['id'] ?? 0);
                $name = trim($_POST['name'] ?? '');
                $description = trim($_POST['description'] ?? '');
                $pricePoints = (int)($_POST['price_points'] ?? 0);
                $durationDays = (int)($_POST['duration_days'] ?? 0);
                $isActive = (int)($_POST['is_active'] ?? 1);

                if ($id <= 0) throw new Exception('产品 ID 无效');
                if ($name === '') throw new Exception('产品名称不能为空');
                if ($pricePoints < 0) throw new Exception('积分不能小于 0');
                if ($durationDays <= 0) throw new Exception('有效天数必须大于 0');

                $stmt = $db->prepare("UPDATE products
                                      SET name = ?, description = ?, price_points = ?, duration_days = ?, is_active = ?, updated_at = NOW()
                                      WHERE id = ?");
                $stmt->execute([$name, $description, $pricePoints, $durationDays, $isActive, $id]);

                if ($stmt->rowCount() === 0) throw new Exception('产品不存在或已被删除');

                setFlash('success', '产品更新成功');
                unset($_SESSION['old_input']);
                redirectTab('products');

            case 'add_announcement':
                $title = trim($_POST['title'] ?? '');
                $content = trim($_POST['content'] ?? '');

                if ($title === '') throw new Exception('公告标题不能为空');
                if ($content === '') throw new Exception('公告内容不能为空');

                $db->prepare("INSERT INTO announcements (title, content, is_active, created_at, updated_at)
                              VALUES (?, ?, 1, NOW(), NOW())")
                    ->execute([$title, $content]);

                setFlash('success', '公告发布成功');
                unset($_SESSION['old_input']);
                redirectTab('announcements');

            case 'update_announcement':
                $id = (int)($_POST['id'] ?? 0);
                $title = trim($_POST['title'] ?? '');
                $content = trim($_POST['content'] ?? '');
                $isActive = (int)($_POST['is_active'] ?? 1);

                if ($id <= 0) throw new Exception('公告 ID 无效');
                if ($title === '') throw new Exception('公告标题不能为空');
                if ($content === '') throw new Exception('公告内容不能为空');

                $stmt = $db->prepare("UPDATE announcements SET title = ?, content = ?, is_active = ?, updated_at = NOW() WHERE id = ?");
                $stmt->execute([$title, $content, $isActive, $id]);

                if ($stmt->rowCount() === 0) throw new Exception('公告不存在或已被删除');

                setFlash('success', '公告更新成功');
                unset($_SESSION['old_input']);
                redirectTab('announcements');

            case 'add_nav_link':
                $label = trim($_POST['label'] ?? '');
                $url = trim($_POST['url'] ?? '');
                $sortOrder = (int)($_POST['sort_order'] ?? 0);

                if ($label === '') throw new Exception('导航文字不能为空');
                if ($url === '') throw new Exception('导航链接不能为空');

                $db->prepare("INSERT INTO navigation_links (label, url, sort_order, is_active, created_at, updated_at)
                              VALUES (?, ?, ?, 1, NOW(), NOW())")
                    ->execute([$label, $url, $sortOrder]);

                setFlash('success', '导航链接添加成功');
                unset($_SESSION['old_input']);
                redirectTab('navigation');

            case 'update_nav_link':
                $id = (int)($_POST['id'] ?? 0);
                $label = trim($_POST['label'] ?? '');
                $url = trim($_POST['url'] ?? '');
                $sortOrder = (int)($_POST['sort_order'] ?? 0);
                $isActive = (int)($_POST['is_active'] ?? 1);

                if ($id <= 0) throw new Exception('导航 ID 无效');
                if ($label === '') throw new Exception('导航文字不能为空');
                if ($url === '') throw new Exception('导航链接不能为空');

                $stmt = $db->prepare("UPDATE navigation_links SET label = ?, url = ?, sort_order = ?, is_active = ?, updated_at = NOW() WHERE id = ?");
                $stmt->execute([$label, $url, $sortOrder, $isActive, $id]);

                if ($stmt->rowCount() === 0) throw new Exception('导航链接不存在');

                setFlash('success', '导航链接更新成功');
                unset($_SESSION['old_input']);
                redirectTab('navigation');

            case 'add_link':
                $name = trim($_POST['name'] ?? '');
                $url = trim($_POST['url'] ?? '');
                $description = trim($_POST['description'] ?? '');
                $sortOrder = (int)($_POST['sort_order'] ?? 0);

                if ($name === '') throw new Exception('友链名称不能为空');
                if ($url === '') throw new Exception('友链链接不能为空');

                $db->prepare("INSERT INTO links (name, url, description, sort_order, is_active, created_at, updated_at)
                              VALUES (?, ?, ?, ?, 1, NOW(), NOW())")
                    ->execute([$name, $url, $description, $sortOrder]);

                setFlash('success', '友情链接添加成功');
                unset($_SESSION['old_input']);
                redirectTab('links');

            case 'update_link':
                $id = (int)($_POST['id'] ?? 0);
                $name = trim($_POST['name'] ?? '');
                $url = trim($_POST['url'] ?? '');
                $description = trim($_POST['description'] ?? '');
                $sortOrder = (int)($_POST['sort_order'] ?? 0);
                $isActive = (int)($_POST['is_active'] ?? 1);

                if ($id <= 0) throw new Exception('友链 ID 无效');
                if ($name === '') throw new Exception('友链名称不能为空');
                if ($url === '') throw new Exception('友链链接不能为空');

                $stmt = $db->prepare("UPDATE links SET name = ?, url = ?, description = ?, sort_order = ?, is_active = ?, updated_at = NOW() WHERE id = ?");
                $stmt->execute([$name, $url, $description, $sortOrder, $isActive, $id]);

                if ($stmt->rowCount() === 0) throw new Exception('友情链接不存在');

                setFlash('success', '友情链接更新成功');
                unset($_SESSION['old_input']);
                redirectTab('links');

            case 'add_section':
                $title = trim($_POST['title'] ?? '');
                $content = trim($_POST['content'] ?? '');
                $sortOrder = (int)($_POST['sort_order'] ?? 0);

                if ($title === '') throw new Exception('板块标题不能为空');

                $db->prepare("INSERT INTO custom_sections (title, content, sort_order, is_active, created_at, updated_at)
                              VALUES (?, ?, ?, 1, NOW(), NOW())")
                    ->execute([$title, $content, $sortOrder]);

                setFlash('success', '自定义板块添加成功');
                unset($_SESSION['old_input']);
                redirectTab('sections');

            case 'update_section':
                $id = (int)($_POST['id'] ?? 0);
                $title = trim($_POST['title'] ?? '');
                $content = trim($_POST['content'] ?? '');
                $sortOrder = (int)($_POST['sort_order'] ?? 0);
                $isActive = (int)($_POST['is_active'] ?? 1);

                if ($id <= 0) throw new Exception('板块 ID 无效');
                if ($title === '') throw new Exception('板块标题不能为空');

                $stmt = $db->prepare("UPDATE custom_sections SET title = ?, content = ?, sort_order = ?, is_active = ?, updated_at = NOW() WHERE id = ?");
                $stmt->execute([$title, $content, $sortOrder, $isActive, $id]);

                if ($stmt->rowCount() === 0) throw new Exception('自定义板块不存在');

                setFlash('success', '自定义板块更新成功');
                unset($_SESSION['old_input']);
                redirectTab('sections');

            case 'add_download':
                $title = trim($_POST['title'] ?? '');
                $description = trim($_POST['description'] ?? '');
                $version = trim($_POST['version'] ?? '1.0');
                $category = trim($_POST['category'] ?? 'other');

                if ($title === '') throw new Exception('文件标题不能为空');
                if ($version === '') throw new Exception('版本号不能为空');
                if (!in_array($category, ['client', 'doc', 'other'], true)) throw new Exception('文件分类无效');

                if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
                    throw new Exception('请选择要上传的文件');
                }

                $allowedFileExt = ['zip', 'rar', '7z', 'tar', 'gz', 'exe', 'msi', 'dmg', 'apk', 'iso', 'pdf', 'doc', 'docx', 'txt', 'md'];
                $filePath = safeUpload(
                    $_FILES['file'],
                    $rootDir . '/uploads/files',
                    'uploads/files',
                    $allowedFileExt,
                    'file'
                );

                $fileSize = formatFileSize($_FILES['file']['size']);

                $db->prepare("INSERT INTO download_files (title, description, file_path, file_size, version, category, download_count, is_active, created_at, updated_at)
                              VALUES (?, ?, ?, ?, ?, ?, 0, 1, NOW(), NOW())")
                    ->execute([$title, $description, $filePath, $fileSize, $version, $category]);

                setFlash('success', '文件上传成功');
                unset($_SESSION['old_input']);
                redirectTab('downloads');

            case 'update_download':
                $id = (int)($_POST['id'] ?? 0);
                $title = trim($_POST['title'] ?? '');
                $description = trim($_POST['description'] ?? '');
                $version = trim($_POST['version'] ?? '1.0');
                $category = trim($_POST['category'] ?? 'other');
                $isActive = (int)($_POST['is_active'] ?? 1);

                if ($id <= 0) throw new Exception('文件 ID 无效');
                if ($title === '') throw new Exception('文件标题不能为空');
                if ($version === '') throw new Exception('版本号不能为空');
                if (!in_array($category, ['client', 'doc', 'other'], true)) throw new Exception('文件分类无效');

                $stmt = $db->prepare("UPDATE download_files
                                      SET title = ?, description = ?, version = ?, category = ?, is_active = ?, updated_at = NOW()
                                      WHERE id = ?");
                $stmt->execute([$title, $description, $version, $category, $isActive, $id]);

                if ($stmt->rowCount() === 0) throw new Exception('下载文件不存在');

                setFlash('success', '下载文件信息更新成功');
                unset($_SESSION['old_input']);
                redirectTab('downloads');

            case 'add_discount_code':
                $code = strtoupper(trim($_POST['code'] ?? ''));
                $pointsValue = (int)($_POST['points_value'] ?? 0);
                $expires = trim($_POST['expires'] ?? '');

                if ($code === '') throw new Exception('优惠码不能为空');
                if ($pointsValue <= 0) throw new Exception('积分值必须大于 0');

                $stmt = $db->prepare("SELECT id FROM discount_codes WHERE code = ? LIMIT 1");
                $stmt->execute([$code]);
                if ($stmt->fetch()) {
                    throw new Exception('优惠码已存在');
                }

                $expiresAt = null;
                if ($expires !== '') {
                    $expiresAt = $expires . ' 23:59:59';
                    if (!strtotime($expiresAt)) {
                        throw new Exception('过期时间格式不正确');
                    }
                }

                $db->prepare("INSERT INTO discount_codes (code, points_value, is_used, expires_at, created_at)
                              VALUES (?, ?, 0, ?, NOW())")
                    ->execute([$code, $pointsValue, $expiresAt]);

                setFlash('success', '优惠码生成成功');
                unset($_SESSION['old_input']);
                redirectTab('coupons');

            case 'add_points':
                $userId = (int)($_POST['user_id'] ?? 0);
                $amount = (int)($_POST['points_amount'] ?? 0);
                $reason = trim($_POST['reason'] ?? '管理员发放');

                if ($userId <= 0) throw new Exception('用户 ID 无效');
                if ($amount <= 0) throw new Exception('发放积分必须大于 0');

                adminChangePoints($db, $userId, $amount, $reason);
                setFlash('success', '积分发放成功');
                unset($_SESSION['old_input']);
                redirectTab('users');

            case 'reduce_points':
                $userId = (int)($_POST['user_id'] ?? 0);
                $amount = (int)($_POST['points_amount'] ?? 0);
                $reason = trim($_POST['reason'] ?? '管理员扣除');

                if ($userId <= 0) throw new Exception('用户 ID 无效');
                if ($amount <= 0) throw new Exception('扣除积分必须大于 0');

                adminChangePoints($db, $userId, -$amount, $reason);
                setFlash('success', '积分扣除成功');
                unset($_SESSION['old_input']);
                redirectTab('users');

            case 'reset_user_password':
                $userId = (int)($_POST['user_id'] ?? 0);
                $newPassword = $_POST['new_password'] ?? '';

                if ($userId <= 0) throw new Exception('用户 ID 无效');
                if (strlen($newPassword) < 6) throw new Exception('新密码长度至少 6 位');

                $stmt = $db->prepare("UPDATE users SET password = ? WHERE id = ?");
                $stmt->execute([hashPassword($newPassword), $userId]);

                if ($stmt->rowCount() === 0) throw new Exception('用户不存在');

                setFlash('success', '用户密码重置成功');
                unset($_SESSION['old_input']);
                redirectTab('users');

            case 'ban_user':
                $userId = (int)($_POST['target_id'] ?? 0);
                if ($userId <= 0) throw new Exception('用户 ID 无效');
                if ($userId === (int)$_SESSION['user_id']) throw new Exception('不能封禁自己');

                $stmt = $db->prepare("SELECT is_admin FROM users WHERE id = ?");
                $stmt->execute([$userId]);
                $target = $stmt->fetch();

                if (!$target) throw new Exception('用户不存在');
                if ((int)$target['is_admin'] === 1) throw new Exception('不能封禁管理员');

                $db->prepare("UPDATE users SET is_banned = 1 WHERE id = ?")->execute([$userId]);
                setFlash('success', '用户已封禁');
                unset($_SESSION['old_input']);
                redirectTab('users');

            case 'unban_user':
                $userId = (int)($_POST['target_id'] ?? 0);
                if ($userId <= 0) throw new Exception('用户 ID 无效');

                $db->prepare("UPDATE users SET is_banned = 0 WHERE id = ?")->execute([$userId]);
                setFlash('success', '用户已解封');
                unset($_SESSION['old_input']);
                redirectTab('users');

            case 'delete_user':
                $userId = (int)($_POST['target_id'] ?? 0);
                if ($userId <= 0) throw new Exception('用户 ID 无效');
                if ($userId === (int)$_SESSION['user_id']) throw new Exception('不能删除自己');

                $stmt = $db->prepare("SELECT is_admin FROM users WHERE id = ?");
                $stmt->execute([$userId]);
                $target = $stmt->fetch();

                if (!$target) throw new Exception('用户不存在');
                if ((int)$target['is_admin'] === 1) throw new Exception('不能删除管理员，请先降级');

                $db->prepare("DELETE FROM users WHERE id = ?")->execute([$userId]);
                setFlash('success', '用户删除成功');
                unset($_SESSION['old_input']);
                redirectTab('users');

            case 'promote_admin':
                $userId = (int)($_POST['user_id'] ?? 0);
                if ($userId <= 0) throw new Exception('请选择用户');

                $stmt = $db->prepare("SELECT is_admin FROM users WHERE id = ?");
                $stmt->execute([$userId]);
                $target = $stmt->fetch();

                if (!$target) throw new Exception('用户不存在');
                if ((int)$target['is_admin'] === 1) throw new Exception('该用户已经是管理员');

                $db->prepare("UPDATE users SET is_admin = 1 WHERE id = ?")->execute([$userId]);
                setFlash('success', '用户已提升为管理员');
                unset($_SESSION['old_input']);
                redirectTab('admins');

            case 'demote_admin':
                $userId = (int)($_POST['target_id'] ?? 0);
                if ($userId <= 0) throw new Exception('管理员 ID 无效');
                if ($userId === (int)$_SESSION['user_id']) throw new Exception('不能降级自己');

                $stmt = $db->prepare("SELECT is_admin FROM users WHERE id = ?");
                $stmt->execute([$userId]);
                $target = $stmt->fetch();

                if (!$target) throw new Exception('管理员不存在');
                if ((int)$target['is_admin'] !== 1) throw new Exception('该用户不是管理员');

                $db->prepare("UPDATE users SET is_admin = 0 WHERE id = ?")->execute([$userId]);
                setFlash('success', '管理员已降级为普通用户');
                unset($_SESSION['old_input']);
                redirectTab('admins');

            default:
                // 统一删除 / 启停操作
                $entityMap = [
                    'product' => ['table' => 'products', 'label' => '产品', 'tab' => 'products', 'toggle' => true],
                    'announcement' => ['table' => 'announcements', 'label' => '公告', 'tab' => 'announcements', 'toggle' => true],
                    'nav' => ['table' => 'navigation_links', 'label' => '导航链接', 'tab' => 'navigation', 'toggle' => true],
                    'link' => ['table' => 'links', 'label' => '友情链接', 'tab' => 'links', 'toggle' => true],
                    'section' => ['table' => 'custom_sections', 'label' => '自定义板块', 'tab' => 'sections', 'toggle' => true],
                    'coupon' => ['table' => 'discount_codes', 'label' => '优惠码', 'tab' => 'coupons', 'toggle' => false],
                    'download' => ['table' => 'download_files', 'label' => '下载文件', 'tab' => 'downloads', 'toggle' => true],
                ];

                if (preg_match('/^(delete|toggle)_(product|announcement|nav|link|section|coupon|download)$/', $action, $matches)) {
                    $op = $matches[1];
                    $entity = $matches[2];
                    $conf = $entityMap[$entity];
                    $id = (int)($_POST['target_id'] ?? 0);

                    if ($id <= 0) {
                        throw new Exception('记录 ID 无效');
                    }

                    if ($op === 'delete') {
                        if ($entity === 'download') {
                            $stmt = $db->prepare("SELECT file_path FROM download_files WHERE id = ?");
                            $stmt->execute([$id]);
                            $fileRow = $stmt->fetch();

                            if (!$fileRow) {
                                throw new Exception('下载文件不存在');
                            }

                            safeUnlink($rootDir, $fileRow['file_path']);
                        }

                        $stmt = $db->prepare("DELETE FROM `{$conf['table']}` WHERE id = ?");
                        $stmt->execute([$id]);

                        if ($stmt->rowCount() === 0) {
                            throw new Exception($conf['label'] . '不存在或已被删除');
                        }

                        setFlash('success', $conf['label'] . '删除成功');
                    } else {
                        if (!$conf['toggle']) {
                            throw new Exception($conf['label'] . '不支持状态切换');
                        }

                        $stmt = $db->prepare("UPDATE `{$conf['table']}` SET is_active = 1 - is_active, updated_at = NOW() WHERE id = ?");
                        $stmt->execute([$id]);

                        if ($stmt->rowCount() === 0) {
                            throw new Exception($conf['label'] . '不存在或已被删除');
                        }

                        setFlash('success', $conf['label'] . '状态已更新');
                    }

                    unset($_SESSION['old_input']);
                    redirectTab($conf['tab']);
                }

                throw new Exception('未知操作：' . $action);
        }
    } catch (Throwable $ex) {
        setFlash('error', $ex->getMessage());
        redirectTab($tab);
    }
}

/* ============================= 读取 Flash 与旧输入 ============================= */

$success = $_SESSION['admin_flash']['success'] ?? '';
$error = $_SESSION['admin_flash']['error'] ?? '';
unset($_SESSION['admin_flash']);

$OLD_INPUT = $_SESSION['old_input'] ?? [];

/* ============================= 读取站点设置 ============================= */

$settingKeys = [
    'website_name',
    'company_name',
    'company_name_en',
    'icp_number',
    'copyright_year',
    'contact_email',
    'dpo_email',
    'company_address',
];

$settings = [];
$stmt = $db->query("SELECT setting_key, setting_value FROM settings");
foreach ($stmt->fetchAll() as $row) {
    $settings[$row['setting_key']] = $row['setting_value'];
}

$defaultSettings = [
    'website_name' => defined('WEBSITE_NAME') ? WEBSITE_NAME : '九环互联业务系统',
    'company_name' => '九环互联',
    'company_name_en' => 'Jiuhuan Interconnect',
    'icp_number' => '',
    'copyright_year' => date('Y'),
    'contact_email' => '',
    'dpo_email' => '',
    'company_address' => '',
];

foreach ($defaultSettings as $k => $v) {
    if (!isset($settings[$k]) || $settings[$k] === '') {
        $settings[$k] = $v;
    }
}

$websiteName = $settings['website_name'];

/* ============================= 读取 Hero 配置 ============================= */

$stmt = $db->prepare("SELECT * FROM homepage_hero WHERE is_active = 1 LIMIT 1");
$stmt->execute();
$heroConfig = $stmt->fetch();

if (!$heroConfig) {
    $db->prepare("INSERT INTO homepage_hero (image_path, video_path, global_logo_path, custom_bg_path, title, subtitle, button_text, button_link, is_active, maintenance_mode, created_at, updated_at)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 0, NOW(), NOW())")
        ->execute([
            'logo/yxbeijin.png',
            null,
            'logo/r.png',
            null,
            $websiteName,
            '安全 · 高速 · 稳定 · 值得信赖',
            '立即体验',
            '#products'
        ]);

    $stmt->execute();
    $heroConfig = $stmt->fetch();
}

$maintenanceMode = (int)($heroConfig['maintenance_mode'] ?? 0);

/* ============================= 读取页面内容 ============================= */

$pages = [];
$stmt = $db->query("SELECT * FROM site_pages WHERE page_key IN ('privacy', 'terms')");
foreach ($stmt->fetchAll() as $p) {
    $pages[$p['page_key']] = $p;
}

/* ============================= 仪表盘统计（真实数据） ============================= */

$totalUsers = (int)$db->query("SELECT COUNT(*) FROM users")->fetchColumn();
$totalProducts = (int)$db->query("SELECT COUNT(*) FROM products")->fetchColumn();
$totalPoints = (int)$db->query("SELECT COALESCE(SUM(points), 0) FROM users")->fetchColumn();
$announcementCount = (int)$db->query("SELECT COUNT(*) FROM announcements")->fetchColumn();
$downloadCount = (int)$db->query("SELECT COUNT(*) FROM download_files")->fetchColumn();

// 近 7 天用户增长
$userGrowth = [];
for ($i = 6; $i >= 0; $i--) {
    $date = date('Y-m-d', strtotime("-$i days"));
    $stmt = $db->prepare("SELECT COUNT(*) FROM users WHERE DATE(created_at) = ?");
    $stmt->execute([$date]);
    $userGrowth[] = [
        'date' => $date,
        'count' => (int)$stmt->fetchColumn(),
    ];
}

// 近 7 天积分流动（真实 points_log）
$pointsFlowMap = [];
for ($i = 6; $i >= 0; $i--) {
    $date = date('Y-m-d', strtotime("-$i days"));
    $pointsFlowMap[$date] = ['date' => $date, 'issued' => 0, 'deducted' => 0];
}

if (tblExists($db, 'points_log')) {
    $stmt = $db->query("
        SELECT DATE(created_at) AS d,
               SUM(CASE WHEN points_change > 0 THEN points_change ELSE 0 END) AS issued,
               SUM(CASE WHEN points_change < 0 THEN ABS(points_change) ELSE 0 END) AS deducted
        FROM points_log
        WHERE created_at >= CURDATE() - INTERVAL 6 DAY
        GROUP BY DATE(created_at)
    ");

    foreach ($stmt->fetchAll() as $row) {
        $d = $row['d'] ?? '';
        if (isset($pointsFlowMap[$d])) {
            $pointsFlowMap[$d]['issued'] = (int)$row['issued'];
            $pointsFlowMap[$d]['deducted'] = (int)$row['deducted'];
        }
    }
}

$pointsFlow = array_values($pointsFlowMap);

// 产品销量排行（真实 orders）
$productSales = [];
if (tblExists($db, 'orders')) {
    $stmt = $db->query("
        SELECT p.name, COUNT(o.id) AS sales
        FROM products p
        LEFT JOIN orders o ON p.id = o.product_id
        GROUP BY p.id, p.name
        ORDER BY sales DESC, p.name ASC
        LIMIT 5
    ");
    $productSales = $stmt->fetchAll();
}

/* ============================= 列表数据 ============================= */

$products = $db->query("SELECT * FROM products ORDER BY id DESC")->fetchAll();
$announcements = $db->query("SELECT * FROM announcements ORDER BY id DESC")->fetchAll();
$navLinks = $db->query("SELECT * FROM navigation_links ORDER BY sort_order ASC, id ASC")->fetchAll();
$links = $db->query("SELECT * FROM links ORDER BY sort_order ASC, id ASC")->fetchAll();
$sections = $db->query("SELECT * FROM custom_sections ORDER BY sort_order ASC, id ASC")->fetchAll();
$downloads = $db->query("SELECT * FROM download_files ORDER BY id DESC")->fetchAll();
$discountCodes = $db->query("SELECT * FROM discount_codes ORDER BY id DESC")->fetchAll();
$users = $db->query("SELECT id, username, email, points, is_admin, is_banned FROM users ORDER BY id ASC")->fetchAll();

/* ============================= 页面标题 ============================= */

$tabTitles = [
    'dashboard' => '📊 仪表盘',
    'site' => '🌐 网站设置',
    'products' => '🖥️ 产品管理',
    'announcements' => '📢 公告管理',
    'navigation' => '🧭 导航栏',
    'links' => '🔗 友情链接',
    'sections' => '🧩 自定义板块',
    'pages' => '📄 页面内容',
    'downloads' => '📥 下载管理',
    'coupons' => '🎁 优惠码',
    'users' => '👥 用户管理',
    'admins' => '🛡️ 管理员',
    'account' => '👤 账号管理',
];

$pageTitle = $tabTitles[$tab] ?? '管理后台';

/* ============================= 菜单 ============================= */

$menus = [
    [
        'label' => '概览',
        'items' => [
            ['key' => 'dashboard', 'text' => '仪表盘', 'icon' => 'fas fa-home'],
        ],
    ],
    [
        'label' => '核心管理',
        'items' => [
            ['key' => 'site', 'text' => '网站设置', 'icon' => 'fas fa-globe'],
            ['key' => 'products', 'text' => '产品管理', 'icon' => 'fas fa-server'],
            ['key' => 'announcements', 'text' => '公告管理', 'icon' => 'fas fa-bullhorn'],
            ['key' => 'account', 'text' => '账号管理', 'icon' => 'fas fa-user-cog'],
        ],
    ],
    [
        'label' => '内容构建',
        'items' => [
            ['key' => 'navigation', 'text' => '导航栏', 'icon' => 'fas fa-bars'],
            ['key' => 'links', 'text' => '友情链接', 'icon' => 'fas fa-link'],
            ['key' => 'sections', 'text' => '自定义板块', 'icon' => 'fas fa-th-large'],
            ['key' => 'pages', 'text' => '页面内容', 'icon' => 'fas fa-file-alt'],
        ],
    ],
    [
        'label' => '资源管理',
        'items' => [
            ['key' => 'downloads', 'text' => '下载管理', 'icon' => 'fas fa-download'],
            ['key' => 'coupons', 'text' => '优惠码', 'icon' => 'fas fa-percentage'],
        ],
    ],
    [
        'label' => '用户体系',
        'items' => [
            ['key' => 'users', 'text' => '用户管理', 'icon' => 'fas fa-users'],
            ['key' => 'admins', 'text' => '管理员', 'icon' => 'fas fa-user-shield'],
        ],
    ],
];

?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($websiteName) ?> - 管理后台</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/echarts@5.4.2/dist/echarts.min.js"></script>
    <style>
        :root {
            --primary: #4361ee;
            --primary-dark: #3f37c9;
            --secondary: #4cc9f0;
            --light: #f8f9ff;
            --white: #ffffff;
            --gray: #64748b;
            --border: #e2e8f0;
            --danger: #dc3545;
            --success: #22c55e;
            --warning: #f59e0b;
            --shadow: 0 10px 30px rgba(15, 23, 42, 0.08);
            --shadow-hover: 0 14px 40px rgba(67, 97, 238, 0.16);
            --radius: 14px;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Microsoft YaHei", sans-serif;
            color: #1e293b;
            background: url('../logo/adminbeijin.png') no-repeat center center fixed;
            background-size: cover;
        }

        body::before {
            content: "";
            position: fixed;
            inset: 0;
            background: rgba(248, 250, 252, 0.82);
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
            z-index: -1;
        }

        .sidebar {
            width: 250px;
            position: fixed;
            top: 0;
            left: 0;
            height: 100vh;
            overflow-y: auto;
            background: rgba(255, 255, 255, 0.92);
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
            border-right: 1px solid rgba(226, 232, 240, 0.8);
            padding: 1.25rem 1rem;
            z-index: 100;
        }

        .sidebar-brand {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 0.5rem 0.5rem 1.25rem;
            border-bottom: 1px solid var(--border);
            margin-bottom: 1rem;
        }

        .sidebar-brand img {
            height: 42px;
            width: auto;
            border-radius: 10px;
            box-shadow: 0 4px 14px rgba(0, 0, 0, 0.08);
        }

        .sidebar-brand .brand-fallback {
            width: 42px;
            height: 42px;
            border-radius: 10px;
            background: linear-gradient(135deg, var(--primary), var(--secondary));
            color: #fff;
            display: none;
            align-items: center;
            justify-content: center;
            font-size: 1.2rem;
        }

        .sidebar-brand span {
            font-weight: 800;
            font-size: 1.05rem;
            color: var(--primary);
            line-height: 1.2;
        }

        .nav-label {
            font-size: 0.75rem;
            font-weight: 700;
            color: #94a3b8;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            padding: 0.8rem 0.8rem 0.35rem;
        }

        .nav-divider {
            height: 1px;
            background: var(--border);
            margin: 0.7rem 0.3rem;
        }

        .nav-link-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 11px 14px;
            margin-bottom: 5px;
            border-radius: 10px;
            color: #475569;
            text-decoration: none;
            font-weight: 600;
            font-size: 0.95rem;
            transition: all 0.22s ease;
        }

        .nav-link-item:hover {
            background: rgba(67, 97, 238, 0.08);
            color: var(--primary);
            transform: translateX(3px);
        }

        .nav-link-item.active {
            background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            color: #fff;
            box-shadow: 0 8px 20px rgba(67, 97, 238, 0.25);
        }

        .nav-link-item i {
            width: 20px;
            text-align: center;
        }

        .main-content {
            margin-left: 250px;
            padding: 1.8rem;
            min-height: 100vh;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 1rem;
            background: rgba(255, 255, 255, 0.9);
            border: 1px solid rgba(226, 232, 240, 0.8);
            border-radius: var(--radius);
            padding: 1rem 1.25rem;
            box-shadow: var(--shadow);
            margin-bottom: 1.5rem;
            backdrop-filter: blur(10px);
        }

        .topbar-title {
            margin: 0;
            font-size: 1.45rem;
            font-weight: 800;
            color: var(--primary);
        }

        .topbar-actions {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            flex-wrap: wrap;
        }

        .user-chip {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: rgba(67, 97, 238, 0.08);
            color: var(--primary);
            border: 1px solid rgba(67, 97, 238, 0.16);
            padding: 7px 14px;
            border-radius: 999px;
            font-size: 0.9rem;
            font-weight: 700;
        }

        .card {
            background: rgba(255, 255, 255, 0.95);
            border: 1px solid rgba(226, 232, 240, 0.75);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            margin-bottom: 1.25rem;
            overflow: hidden;
        }

        .card-header-custom {
            padding: 1rem 1.25rem;
            border-bottom: 1px solid #eef2ff;
            background: #fff;
            font-weight: 800;
            color: var(--primary);
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 1.05rem;
        }

        .card-body-custom {
            padding: 1.25rem;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 1rem;
            margin-bottom: 1.25rem;
        }

        .stat-card {
            background: linear-gradient(135deg, #ffffff 0%, #f8f9ff 100%);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 1.35rem;
            text-align: center;
            transition: all 0.25s ease;
            box-shadow: 0 4px 16px rgba(15, 23, 42, 0.04);
        }

        .stat-card:hover {
            transform: translateY(-4px);
            box-shadow: var(--shadow-hover);
            border-color: rgba(67, 97, 238, 0.25);
        }

        .stat-value {
            font-size: 2rem;
            font-weight: 900;
            color: var(--primary);
            margin-bottom: 0.35rem;
        }

        .stat-label {
            color: var(--gray);
            font-weight: 600;
            font-size: 0.95rem;
        }

        .quick-actions {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
            gap: 1rem;
        }

        .quick-action {
            display: block;
            text-decoration: none;
            background: #fff;
            border: 2px solid var(--border);
            border-radius: 12px;
            padding: 1.1rem 1rem;
            text-align: center;
            color: #334155;
            font-weight: 700;
            transition: all 0.22s ease;
        }

        .quick-action:hover {
            border-color: var(--primary);
            color: var(--primary);
            transform: translateY(-3px);
            box-shadow: var(--shadow-hover);
        }

        .quick-action i {
            display: block;
            font-size: 1.4rem;
            margin-bottom: 0.5rem;
            color: var(--primary);
        }

        .form-section {
            background: #f8f9ff;
            border: 1px solid #e8ecff;
            border-radius: 12px;
            padding: 1.1rem;
            margin-bottom: 1rem;
        }

        .form-label {
            font-weight: 700;
            color: #334155;
            margin-bottom: 0.4rem;
            font-size: 0.92rem;
        }

        .form-control,
        .form-select {
            border-radius: 10px;
            border: 1.5px solid #dbe3f0;
            padding: 0.62rem 0.85rem;
            font-size: 0.95rem;
            background: #fff;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 4px rgba(67, 97, 238, 0.12);
        }

        .btn-primary-custom {
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            border: none;
            color: #fff;
            border-radius: 999px;
            padding: 0.6rem 1.35rem;
            font-weight: 700;
            transition: all 0.2s ease;
            box-shadow: 0 8px 20px rgba(67, 97, 238, 0.2);
        }

        .btn-primary-custom:hover {
            transform: translateY(-1px);
            color: #fff;
            box-shadow: 0 10px 26px rgba(67, 97, 238, 0.28);
        }

        .btn-outline-custom {
            border: 2px solid var(--primary);
            color: var(--primary);
            border-radius: 999px;
            padding: 0.55rem 1.2rem;
            font-weight: 700;
            background: transparent;
        }

        .btn-outline-custom:hover {
            background: var(--primary);
            color: #fff;
        }

        .btn-danger-custom {
            background: #ef4444;
            color: #fff;
            border: none;
            border-radius: 8px;
            padding: 0.38rem 0.75rem;
            font-weight: 700;
            font-size: 0.85rem;
        }

        .btn-danger-custom:hover {
            background: #dc2626;
            color: #fff;
        }

        .btn-success-custom {
            background: #22c55e;
            color: #fff;
            border: none;
            border-radius: 8px;
            padding: 0.38rem 0.75rem;
            font-weight: 700;
            font-size: 0.85rem;
        }

        .btn-success-custom:hover {
            background: #16a34a;
            color: #fff;
        }

        .btn-warning-custom {
            background: #f59e0b;
            color: #1e293b;
            border: none;
            border-radius: 8px;
            padding: 0.38rem 0.75rem;
            font-weight: 700;
            font-size: 0.85rem;
        }

        .btn-warning-custom:hover {
            background: #d97706;
            color: #1e293b;
        }

        .btn-info-custom {
            background: #0ea5e9;
            color: #fff;
            border: none;
            border-radius: 8px;
            padding: 0.38rem 0.75rem;
            font-weight: 700;
            font-size: 0.85rem;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }

        .btn-info-custom:hover {
            background: #0284c7;
            color: #fff;
        }

        .table-wrapper {
            border: 1px solid var(--border);
            border-radius: 12px;
            overflow: auto;
            max-height: 560px;
            background: #fff;
        }

        .table {
            margin: 0;
            font-size: 0.92rem;
        }

        .table thead th {
            position: sticky;
            top: 0;
            z-index: 2;
            background: #f8f9ff;
            color: #334155;
            font-weight: 800;
            border-bottom: 2px solid #e2e8f0;
            white-space: nowrap;
        }

        .table tbody tr:hover {
            background: #f8fbff;
        }

        .table td {
            vertical-align: middle;
        }

        .badge-soft {
            padding: 5px 12px;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 800;
        }

        .badge-active {
            background: #dcfce7;
            color: #166534;
        }

        .badge-hidden {
            background: #e2e8f0;
            color: #475569;
        }

        .badge-danger {
            background: #fee2e2;
            color: #991b1b;
        }

        .badge-warning {
            background: #fef3c7;
            color: #92400e;
        }

        .badge-info {
            background: #dbeafe;
            color: #1e40af;
        }

        .chart-box {
            width: 100%;
            height: 320px;
        }

        .alert-custom {
            border-radius: 12px;
            border: none;
            padding: 0.95rem 1.1rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 1.2rem;
            box-shadow: 0 8px 20px rgba(15, 23, 42, 0.05);
        }

        .alert-success-custom {
            background: #dcfce7;
            color: #166534;
            border-left: 5px solid #22c55e;
        }

        .alert-danger-custom {
            background: #fee2e2;
            color: #991b1b;
            border-left: 5px solid #ef4444;
        }

        .current-file {
            display: block;
            margin-top: 0.3rem;
            font-size: 0.82rem;
            color: #64748b;
        }

        .modal-content {
            border: none;
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 24px 60px rgba(15, 23, 42, 0.22);
        }

        .modal-header {
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            color: #fff;
            border: none;
        }

        .modal-header .btn-close {
            filter: invert(1);
        }

        .inline-form {
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .inline-form .form-control {
            width: 78px;
            padding: 0.32rem 0.45rem;
            font-size: 0.85rem;
            border-radius: 8px;
        }

        @media (max-width: 992px) {
            .sidebar {
                width: 72px;
                padding: 1rem 0.45rem;
            }

            .sidebar-brand span,
            .nav-label,
            .nav-link-item span {
                display: none;
            }

            .sidebar-brand {
                justify-content: center;
                padding-left: 0;
                padding-right: 0;
            }

            .nav-link-item {
                justify-content: center;
                padding: 12px 8px;
            }

            .main-content {
                margin-left: 72px;
                padding: 1.1rem;
            }
        }

        @media (max-width: 768px) {
            body {
                background-attachment: scroll;
            }

            .sidebar {
                position: relative;
                width: 100%;
                height: auto;
                border-right: none;
                border-bottom: 1px solid var(--border);
                display: flex;
                flex-wrap: wrap;
                gap: 8px;
                justify-content: center;
                padding: 1rem;
            }

            .sidebar-brand,
            .nav-divider,
            .nav-label {
                display: none;
            }

            .nav-link-item {
                width: auto;
                margin-bottom: 0;
            }

            .nav-link-item span {
                display: inline;
                font-size: 0.85rem;
            }

            .main-content {
                margin-left: 0;
            }

            .topbar {
                flex-direction: column;
                align-items: flex-start;
            }

            .stats-grid {
                grid-template-columns: 1fr 1fr;
            }

            .quick-actions {
                grid-template-columns: 1fr 1fr;
            }
        }

        @media (max-width: 576px) {
            .stats-grid,
            .quick-actions {
                grid-template-columns: 1fr;
            }

            .inline-form {
                display: flex;
                width: 100%;
                margin-bottom: 6px;
            }

            .inline-form .form-control {
                flex: 1;
                width: auto;
            }
        }
    </style>
</head>
<body>

<aside class="sidebar">
    <div class="sidebar-brand">
        <img src="../logo/logo.png" alt="Logo"
             onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
        <div class="brand-fallback"><i class="fas fa-cloud"></i></div>
        <span><?= e($websiteName) ?></span>
    </div>

    <?php foreach ($menus as $index => $group): ?>
        <?php if ($index > 0): ?>
            <div class="nav-divider"></div>
        <?php endif; ?>

        <div class="nav-label"><?= e($group['label']) ?></div>

        <?php foreach ($group['items'] as $item): ?>
            <a class="nav-link-item <?= $tab === $item['key'] ? 'active' : '' ?>"
               href="index.php?tab=<?= e($item['key']) ?>">
                <i class="<?= e($item['icon']) ?>"></i>
                <span><?= e($item['text']) ?></span>
            </a>
        <?php endforeach; ?>
    <?php endforeach; ?>

    <div class="nav-divider"></div>
    <div class="nav-label">扩展</div>

    <a class="nav-link-item" href="smtp_config.php">
        <i class="fas fa-envelope"></i>
        <span>SMTP 配置</span>
    </a>
    <a class="nav-link-item" href="../system_info.php">
        <i class="fas fa-info-circle"></i>
        <span>系统信息</span>
    </a>
    <a class="nav-link-item" href="template_manager.php" style="background: linear-gradient(135deg, #f72585, #b5179e); color: #fff;">
        <i class="fas fa-palette"></i>
        <span>模板管理</span>
    </a>
    <a class="nav-link-item" href="../index.php">
        <i class="fas fa-external-link-alt"></i>
        <span>返回前台</span>
    </a>
    <a class="nav-link-item" href="../logout.php" style="color: #dc3545;">
        <i class="fas fa-sign-out-alt"></i>
        <span>退出登录</span>
    </a>
</aside>

<main class="main-content">
    <div class="topbar">
        <h1 class="topbar-title"><?= e($pageTitle) ?></h1>
        <div class="topbar-actions">
            <span class="user-chip">
                <i class="fas fa-user-circle"></i>
                <?= e($currentUser['username']) ?>
            </span>
            <a href="../index.php" class="btn btn-outline-custom btn-sm">
                <i class="fas fa-home me-1"></i>前台
            </a>
            <a href="../logout.php" class="btn btn-primary-custom btn-sm">
                <i class="fas fa-sign-out-alt me-1"></i>退出
            </a>
        </div>
    </div>

    <?php if ($success): ?>
        <div class="alert-custom alert-success-custom">
            <i class="fas fa-check-circle"></i>
            <div><?= e($success) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert-custom alert-danger-custom">
            <i class="fas fa-exclamation-circle"></i>
            <div><?= e($error) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($tab === 'dashboard'): ?>
        <section>
            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-value"><?= (int)$totalUsers ?></div>
                    <div class="stat-label">总用户数</div>
                </div>
                <div class="stat-card">
                    <div class="stat-value"><?= (int)$totalProducts ?></div>
                    <div class="stat-label">在售产品</div>
                </div>
                <div class="stat-card">
                    <div class="stat-value"><?= number_format((int)$totalPoints) ?></div>
                    <div class="stat-label">流通总积分</div>
                </div>
                <div class="stat-card">
                    <div class="stat-value"><?= (int)$announcementCount ?></div>
                    <div class="stat-label">公告数量</div>
                </div>
                <div class="stat-card">
                    <div class="stat-value"><?= (int)$downloadCount ?></div>
                    <div class="stat-label">下载文件</div>
                </div>
            </div>

            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-bolt"></i>
                    快捷操作
                </div>
                <div class="card-body-custom">
                    <div class="quick-actions">
                        <a class="quick-action" href="index.php?tab=products">
                            <i class="fas fa-plus-circle"></i>
                            添加产品
                        </a>
                        <a class="quick-action" href="index.php?tab=announcements">
                            <i class="fas fa-bullhorn"></i>
                            发布公告
                        </a>
                        <a class="quick-action" href="index.php?tab=users">
                            <i class="fas fa-users-cog"></i>
                            管理用户
                        </a>
                        <a class="quick-action" href="index.php?tab=site">
                            <i class="fas fa-cogs"></i>
                            网站设置
                        </a>
                        <a class="quick-action" href="index.php?tab=downloads">
                            <i class="fas fa-cloud-upload-alt"></i>
                            上传文件
                        </a>
                        <a class="quick-action" href="index.php?tab=coupons">
                            <i class="fas fa-gift"></i>
                            生成优惠码
                        </a>
                    </div>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-lg-6">
                    <div class="card">
                        <div class="card-header-custom">
                            <i class="fas fa-chart-line"></i>
                            近 7 天用户增长
                        </div>
                        <div class="card-body-custom">
                            <div id="userGrowthChart" class="chart-box"></div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="card">
                        <div class="card-header-custom">
                            <i class="fas fa-coins"></i>
                            近 7 天积分流动
                        </div>
                        <div class="card-body-custom">
                            <div id="pointsFlowChart" class="chart-box"></div>
                        </div>
                    </div>
                </div>

                <div class="col-12">
                    <div class="card">
                        <div class="card-header-custom">
                            <i class="fas fa-trophy"></i>
                            产品销量排行
                        </div>
                        <div class="card-body-custom">
                            <div id="productSalesChart" class="chart-box" style="height: 300px;"></div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($tab === 'site'): ?>
        <section>
            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-building"></i>
                    站点基础信息（MySQL 存储）
                </div>
                <div class="card-body-custom">
                    <form method="post" action="index.php" class="form-section">
                        <input type="hidden" name="action" value="save_site_info">
                        <input type="hidden" name="tab" value="site">

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label">网站显示名称</label>
                                <input type="text" name="website_name" class="form-control"
                                       value="<?= e(old('website_name', $settings['website_name'])) ?>" required>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">版权年份</label>
                                <input type="text" name="copyright_year" class="form-control"
                                       value="<?= e(old('copyright_year', $settings['copyright_year'])) ?>">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">公司中文名称</label>
                                <input type="text" name="company_name" class="form-control"
                                       value="<?= e(old('company_name', $settings['company_name'])) ?>">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">公司英文名称</label>
                                <input type="text" name="company_name_en" class="form-control"
                                       value="<?= e(old('company_name_en', $settings['company_name_en'])) ?>">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">ICP 备案号</label>
                                <input type="text" name="icp_number" class="form-control"
                                       value="<?= e(old('icp_number', $settings['icp_number'])) ?>"
                                       placeholder="例如：京ICP备12345678号-1">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">公司地址</label>
                                <input type="text" name="company_address" class="form-control"
                                       value="<?= e(old('company_address', $settings['company_address'])) ?>">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">客服邮箱</label>
                                <input type="email" name="contact_email" class="form-control"
                                       value="<?= e(old('contact_email', $settings['contact_email'])) ?>">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">数据保护官（DPO）邮箱</label>
                                <input type="email" name="dpo_email" class="form-control"
                                       value="<?= e(old('dpo_email', $settings['dpo_email'])) ?>">
                            </div>
                        </div>

                        <div class="mt-3">
                            <button type="submit" class="btn btn-primary-custom">
                                <i class="fas fa-save me-1"></i>保存站点信息
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-image"></i>
                    首页英雄板块（Hero Section）
                </div>
                <div class="card-body-custom">
                    <form method="post" action="index.php" enctype="multipart/form-data" class="form-section">
                        <input type="hidden" name="action" value="update_hero">
                        <input type="hidden" name="tab" value="site">

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label">主标题</label>
                                <input type="text" name="hero_title" class="form-control"
                                       value="<?= e(old('hero_title', $heroConfig['title'] ?? '')) ?>" required>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">副标题</label>
                                <input type="text" name="hero_subtitle" class="form-control"
                                       value="<?= e(old('hero_subtitle', $heroConfig['subtitle'] ?? '')) ?>">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">按钮文字</label>
                                <input type="text" name="hero_button_text" class="form-control"
                                       value="<?= e(old('hero_button_text', $heroConfig['button_text'] ?? '')) ?>" required>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">按钮链接</label>
                                <input type="text" name="hero_button_link" class="form-control"
                                       value="<?= e(old('hero_button_link', $heroConfig['button_link'] ?? '')) ?>">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">背景图片</label>
                                <input type="file" name="hero_image" class="form-control" accept="image/*">
                                <small class="current-file">当前：<?= e(basename($heroConfig['image_path'] ?? '')) ?></small>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">背景视频</label>
                                <input type="file" name="hero_video" class="form-control" accept="video/*">
                                <small class="current-file">当前：<?= e($heroConfig['video_path'] ? basename($heroConfig['video_path']) : '无') ?></small>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">全局 Logo</label>
                                <input type="file" name="global_logo" class="form-control" accept="image/*,.svg">
                                <small class="current-file">当前：<?= e($heroConfig['global_logo_path'] ? basename($heroConfig['global_logo_path']) : '无') ?></small>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">自定义背景</label>
                                <input type="file" name="custom_bg" class="form-control" accept="image/*">
                                <small class="current-file">当前：<?= e($heroConfig['custom_bg_path'] ? basename($heroConfig['custom_bg_path']) : '无') ?></small>
                            </div>

                            <div class="col-12">
                                <div class="form-check form-switch mt-2">
                                    <input class="form-check-input" type="checkbox" name="maintenance_mode" value="1"
                                           id="maintenanceSwitch" <?= $maintenanceMode ? 'checked' : '' ?>>
                                    <label class="form-check-label fw-bold" for="maintenanceSwitch">
                                        开启全站维护模式
                                    </label>
                                </div>
                            </div>
                        </div>

                        <div class="mt-3">
                            <button type="submit" class="btn btn-primary-custom">
                                <i class="fas fa-sync me-1"></i>更新英雄板块
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($tab === 'products'): ?>
        <section>
            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-plus-circle"></i>
                    添加产品
                </div>
                <div class="card-body-custom">
                    <form method="post" action="index.php" class="form-section">
                        <input type="hidden" name="action" value="add_product">
                        <input type="hidden" name="tab" value="products">

                        <div class="row g-3">
                            <div class="col-md-4">
                                <label class="form-label">产品名称</label>
                                <input type="text" name="name" class="form-control" value="<?= e(old('name')) ?>" required>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">所需积分</label>
                                <input type="number" name="price_points" class="form-control" value="<?= e(old('price_points', '0')) ?>" min="0" required>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">有效天数</label>
                                <input type="number" name="duration_days" class="form-control" value="<?= e(old('duration_days', '30')) ?>" min="1" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">产品描述</label>
                                <input type="text" name="description" class="form-control" value="<?= e(old('description')) ?>">
                            </div>
                            <div class="col-md-1 d-flex align-items-end">
                                <button type="submit" class="btn btn-primary-custom w-100">添加</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-list"></i>
                    产品列表
                </div>
                <div class="card-body-custom">
                    <div class="table-wrapper">
                        <table class="table table-hover">
                            <thead>
                            <tr>
                                <th>ID</th>
                                <th>产品名称</th>
                                <th>描述</th>
                                <th>积分</th>
                                <th>天数</th>
                                <th>状态</th>
                                <th>操作</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (empty($products)): ?>
                                <tr>
                                    <td colspan="7" class="text-center text-muted py-4">暂无产品，请先添加。</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($products as $p): ?>
                                    <tr>
                                        <td>#<?= (int)$p['id'] ?></td>
                                        <td class="fw-bold"><?= e($p['name']) ?></td>
                                        <td><?= e(mb_substr((string)($p['description'] ?? ''), 0, 30)) ?></td>
                                        <td><span class="badge-soft badge-warning"><?= (int)$p['price_points'] ?></span></td>
                                        <td><?= (int)$p['duration_days'] ?> 天</td>
                                        <td>
                                            <?php if ((int)($p['is_active'] ?? 1) === 1): ?>
                                                <span class="badge-soft badge-active">激活</span>
                                            <?php else: ?>
                                                <span class="badge-soft badge-hidden">隐藏</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <button type="button" class="btn btn-info-custom me-1"
                                                    data-edit-type="product"
                                                    data-row="<?= htmlspecialchars(json_encode($p, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
                                                    onclick="openEditFromBtn(this)">
                                                <i class="fas fa-edit"></i>
                                            </button>

                                            <button type="button" class="btn btn-warning-custom me-1"
                                                    data-action="toggle_product"
                                                    data-id="<?= (int)$p['id'] ?>"
                                                    data-tab="products"
                                                    onclick="submitActionFromBtn(this)">
                                                <i class="fas fa-toggle-on"></i>
                                            </button>

                                            <button type="button" class="btn btn-danger-custom"
                                                    data-action="delete_product"
                                                    data-id="<?= (int)$p['id'] ?>"
                                                    data-tab="products"
                                                    data-msg="确定要删除该产品吗？"
                                                    onclick="submitActionFromBtn(this)">
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($tab === 'announcements'): ?>
        <section>
            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-bullhorn"></i>
                    发布公告
                </div>
                <div class="card-body-custom">
                    <form method="post" action="index.php" class="form-section">
                        <input type="hidden" name="action" value="add_announcement">
                        <input type="hidden" name="tab" value="announcements">

                        <div class="mb-3">
                            <label class="form-label">公告标题</label>
                            <input type="text" name="title" class="form-control" value="<?= e(old('title')) ?>" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">公告内容</label>
                            <textarea name="content" class="form-control" rows="4" required><?= e(old('content')) ?></textarea>
                        </div>

                        <button type="submit" class="btn btn-primary-custom">
                            <i class="fas fa-paper-plane me-1"></i>立即发布
                        </button>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-list"></i>
                    公告列表
                </div>
                <div class="card-body-custom">
                    <div class="table-wrapper">
                        <table class="table table-hover">
                            <thead>
                            <tr>
                                <th>ID</th>
                                <th>标题</th>
                                <th>内容摘要</th>
                                <th>发布时间</th>
                                <th>状态</th>
                                <th>操作</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (empty($announcements)): ?>
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-4">暂无公告。</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($announcements as $a): ?>
                                    <tr>
                                        <td>#<?= (int)$a['id'] ?></td>
                                        <td class="fw-bold"><?= e($a['title']) ?></td>
                                        <td><?= e(mb_substr(strip_tags((string)$a['content']), 0, 35)) ?>...</td>
                                        <td><?= e(date('Y-m-d H:i', strtotime((string)$a['created_at']))) ?></td>
                                        <td>
                                            <?php if ((int)($a['is_active'] ?? 1) === 1): ?>
                                                <span class="badge-soft badge-active">激活</span>
                                            <?php else: ?>
                                                <span class="badge-soft badge-hidden">隐藏</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <button type="button" class="btn btn-info-custom me-1"
                                                    data-edit-type="announcement"
                                                    data-row="<?= htmlspecialchars(json_encode($a, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
                                                    onclick="openEditFromBtn(this)">
                                                <i class="fas fa-edit"></i>
                                            </button>

                                            <button type="button" class="btn btn-warning-custom me-1"
                                                    data-action="toggle_announcement"
                                                    data-id="<?= (int)$a['id'] ?>"
                                                    data-tab="announcements"
                                                    onclick="submitActionFromBtn(this)">
                                                <i class="fas fa-toggle-on"></i>
                                            </button>

                                            <button type="button" class="btn btn-danger-custom"
                                                    data-action="delete_announcement"
                                                    data-id="<?= (int)$a['id'] ?>"
                                                    data-tab="announcements"
                                                    data-msg="确定要删除该公告吗？"
                                                    onclick="submitActionFromBtn(this)">
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($tab === 'navigation'): ?>
        <section>
            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-plus-circle"></i>
                    添加导航链接
                </div>
                <div class="card-body-custom">
                    <form method="post" action="index.php" class="form-section">
                        <input type="hidden" name="action" value="add_nav_link">
                        <input type="hidden" name="tab" value="navigation">

                        <div class="row g-3">
                            <div class="col-md-3">
                                <label class="form-label">显示文字</label>
                                <input type="text" name="label" class="form-control" value="<?= e(old('label')) ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">跳转链接</label>
                                <input type="text" name="url" class="form-control" value="<?= e(old('url')) ?>" required>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">排序</label>
                                <input type="number" name="sort_order" class="form-control" value="<?= e(old('sort_order', '0')) ?>">
                            </div>
                            <div class="col-md-3 d-flex align-items-end">
                                <button type="submit" class="btn btn-primary-custom w-100">添加导航</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-list"></i>
                    导航列表
                </div>
                <div class="card-body-custom">
                    <div class="table-wrapper">
                        <table class="table table-hover">
                            <thead>
                            <tr>
                                <th>ID</th>
                                <th>文字</th>
                                <th>链接</th>
                                <th>排序</th>
                                <th>状态</th>
                                <th>操作</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (empty($navLinks)): ?>
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-4">暂无导航链接。</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($navLinks as $nav): ?>
                                    <tr>
                                        <td>#<?= (int)$nav['id'] ?></td>
                                        <td class="fw-bold"><?= e($nav['label']) ?></td>
                                        <td><a href="<?= e($nav['url']) ?>" target="_blank"><?= e($nav['url']) ?></a></td>
                                        <td><?= (int)$nav['sort_order'] ?></td>
                                        <td>
                                            <?php if ((int)($nav['is_active'] ?? 1) === 1): ?>
                                                <span class="badge-soft badge-active">激活</span>
                                            <?php else: ?>
                                                <span class="badge-soft badge-hidden">隐藏</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <button type="button" class="btn btn-info-custom me-1"
                                                    data-edit-type="nav"
                                                    data-row="<?= htmlspecialchars(json_encode($nav, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
                                                    onclick="openEditFromBtn(this)">
                                                <i class="fas fa-edit"></i>
                                            </button>

                                            <button type="button" class="btn btn-warning-custom me-1"
                                                    data-action="toggle_nav"
                                                    data-id="<?= (int)$nav['id'] ?>"
                                                    data-tab="navigation"
                                                    onclick="submitActionFromBtn(this)">
                                                <i class="fas fa-toggle-on"></i>
                                            </button>

                                            <button type="button" class="btn btn-danger-custom"
                                                    data-action="delete_nav"
                                                    data-id="<?= (int)$nav['id'] ?>"
                                                    data-tab="navigation"
                                                    data-msg="确定要删除该导航链接吗？"
                                                    onclick="submitActionFromBtn(this)">
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($tab === 'links'): ?>
        <section>
            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-plus-circle"></i>
                    添加友情链接
                </div>
                <div class="card-body-custom">
                    <form method="post" action="index.php" class="form-section">
                        <input type="hidden" name="action" value="add_link">
                        <input type="hidden" name="tab" value="links">

                        <div class="row g-3">
                            <div class="col-md-3">
                                <label class="form-label">网站名称</label>
                                <input type="text" name="name" class="form-control" value="<?= e(old('name')) ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">网站链接</label>
                                <input type="text" name="url" class="form-control" value="<?= e(old('url')) ?>" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">描述</label>
                                <input type="text" name="description" class="form-control" value="<?= e(old('description')) ?>">
                            </div>
                            <div class="col-md-2 d-flex align-items-end">
                                <button type="submit" class="btn btn-primary-custom w-100">添加</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-list"></i>
                    友链列表
                </div>
                <div class="card-body-custom">
                    <div class="table-wrapper">
                        <table class="table table-hover">
                            <thead>
                            <tr>
                                <th>ID</th>
                                <th>名称</th>
                                <th>链接</th>
                                <th>描述</th>
                                <th>排序</th>
                                <th>状态</th>
                                <th>操作</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (empty($links)): ?>
                                <tr>
                                    <td colspan="7" class="text-center text-muted py-4">暂无友情链接。</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($links as $link): ?>
                                    <tr>
                                        <td>#<?= (int)$link['id'] ?></td>
                                        <td class="fw-bold"><?= e($link['name']) ?></td>
                                        <td><a href="<?= e($link['url']) ?>" target="_blank"><?= e($link['url']) ?></a></td>
                                        <td><?= e($link['description'] ?? '') ?></td>
                                        <td><?= (int)$link['sort_order'] ?></td>
                                        <td>
                                            <?php if ((int)($link['is_active'] ?? 1) === 1): ?>
                                                <span class="badge-soft badge-active">激活</span>
                                            <?php else: ?>
                                                <span class="badge-soft badge-hidden">隐藏</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <button type="button" class="btn btn-info-custom me-1"
                                                    data-edit-type="link"
                                                    data-row="<?= htmlspecialchars(json_encode($link, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
                                                    onclick="openEditFromBtn(this)">
                                                <i class="fas fa-edit"></i>
                                            </button>

                                            <button type="button" class="btn btn-warning-custom me-1"
                                                    data-action="toggle_link"
                                                    data-id="<?= (int)$link['id'] ?>"
                                                    data-tab="links"
                                                    onclick="submitActionFromBtn(this)">
                                                <i class="fas fa-toggle-on"></i>
                                            </button>

                                            <button type="button" class="btn btn-danger-custom"
                                                    data-action="delete_link"
                                                    data-id="<?= (int)$link['id'] ?>"
                                                    data-tab="links"
                                                    data-msg="确定要删除该友情链接吗？"
                                                    onclick="submitActionFromBtn(this)">
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($tab === 'sections'): ?>
        <section>
            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-plus-circle"></i>
                    添加自定义板块
                </div>
                <div class="card-body-custom">
                    <form method="post" action="index.php" class="form-section">
                        <input type="hidden" name="action" value="add_section">
                        <input type="hidden" name="tab" value="sections">

                        <div class="mb-3">
                            <label class="form-label">板块标题</label>
                            <input type="text" name="title" class="form-control" value="<?= e(old('title')) ?>" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">板块内容（支持 HTML）</label>
                            <textarea name="content" class="form-control" rows="4"><?= e(old('content')) ?></textarea>
                        </div>

                        <div class="row g-3">
                            <div class="col-md-3">
                                <label class="form-label">排序</label>
                                <input type="number" name="sort_order" class="form-control" value="<?= e(old('sort_order', '0')) ?>">
                            </div>
                            <div class="col-md-3 d-flex align-items-end">
                                <button type="submit" class="btn btn-primary-custom w-100">添加板块</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-list"></i>
                    板块列表
                </div>
                <div class="card-body-custom">
                    <div class="table-wrapper">
                        <table class="table table-hover">
                            <thead>
                            <tr>
                                <th>ID</th>
                                <th>标题</th>
                                <th>内容摘要</th>
                                <th>排序</th>
                                <th>状态</th>
                                <th>操作</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (empty($sections)): ?>
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-4">暂无自定义板块。</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($sections as $section): ?>
                                    <tr>
                                        <td>#<?= (int)$section['id'] ?></td>
                                        <td class="fw-bold"><?= e($section['title']) ?></td>
                                        <td><?= e(mb_substr(strip_tags((string)($section['content'] ?? '')), 0, 35)) ?>...</td>
                                        <td><?= (int)$section['sort_order'] ?></td>
                                        <td>
                                            <?php if ((int)($section['is_active'] ?? 1) === 1): ?>
                                                <span class="badge-soft badge-active">激活</span>
                                            <?php else: ?>
                                                <span class="badge-soft badge-hidden">隐藏</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <button type="button" class="btn btn-info-custom me-1"
                                                    data-edit-type="section"
                                                    data-row="<?= htmlspecialchars(json_encode($section, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
                                                    onclick="openEditFromBtn(this)">
                                                <i class="fas fa-edit"></i>
                                            </button>

                                            <button type="button" class="btn btn-warning-custom me-1"
                                                    data-action="toggle_section"
                                                    data-id="<?= (int)$section['id'] ?>"
                                                    data-tab="sections"
                                                    onclick="submitActionFromBtn(this)">
                                                <i class="fas fa-toggle-on"></i>
                                            </button>

                                            <button type="button" class="btn btn-danger-custom"
                                                    data-action="delete_section"
                                                    data-id="<?= (int)$section['id'] ?>"
                                                    data-tab="sections"
                                                    data-msg="确定要删除该板块吗？"
                                                    onclick="submitActionFromBtn(this)">
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($tab === 'pages'): ?>
        <section>
            <?php foreach (['privacy' => '隐私政策', 'terms' => '服务条款'] as $pageKey => $pageLabel): ?>
                <div class="card">
                    <div class="card-header-custom">
                        <i class="fas fa-file-contract"></i>
                        <?= e($pageLabel) ?>
                    </div>
                    <div class="card-body-custom">
                        <form method="post" action="index.php" class="form-section">
                            <input type="hidden" name="action" value="update_page">
                            <input type="hidden" name="tab" value="pages">
                            <input type="hidden" name="page_key" value="<?= e($pageKey) ?>">

                            <div class="mb-3">
                                <label class="form-label">页面标题</label>
                                <input type="text" name="page_title" class="form-control"
                                       value="<?= e($pages[$pageKey]['title'] ?? $pageLabel) ?>" required>
                            </div>

                            <div class="mb-3">
                                <label class="form-label">页面内容（支持 HTML）</label>
                                <textarea name="page_content" class="form-control" rows="8"><?= e($pages[$pageKey]['content'] ?? '') ?></textarea>
                            </div>

                            <button type="submit" class="btn btn-primary-custom">
                                <i class="fas fa-save me-1"></i>更新<?= e($pageLabel) ?>
                            </button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <?php if ($tab === 'downloads'): ?>
        <section>
            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-cloud-upload-alt"></i>
                    上传下载文件
                </div>
                <div class="card-body-custom">
                    <form method="post" action="index.php" enctype="multipart/form-data" class="form-section">
                        <input type="hidden" name="action" value="add_download">
                        <input type="hidden" name="tab" value="downloads">

                        <div class="row g-3">
                            <div class="col-md-3">
                                <label class="form-label">文件标题</label>
                                <input type="text" name="title" class="form-control" value="<?= e(old('title')) ?>" required>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">版本号</label>
                                <input type="text" name="version" class="form-control" value="<?= e(old('version', '1.0')) ?>" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">文件分类</label>
                                <select name="category" class="form-select" required>
                                    <option value="client" <?= old('category', 'client') === 'client' ? 'selected' : '' ?>>客户端</option>
                                    <option value="doc" <?= old('category') === 'doc' ? 'selected' : '' ?>>文档</option>
                                    <option value="other" <?= old('category') === 'other' ? 'selected' : '' ?>>其他</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">选择文件</label>
                                <input type="file" name="file" class="form-control" required>
                            </div>
                            <div class="col-12">
                                <label class="form-label">文件描述</label>
                                <textarea name="description" class="form-control" rows="2"><?= e(old('description')) ?></textarea>
                            </div>
                        </div>

                        <div class="mt-3">
                            <button type="submit" class="btn btn-primary-custom">
                                <i class="fas fa-upload me-1"></i>开始上传
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-list"></i>
                    文件列表
                </div>
                <div class="card-body-custom">
                    <div class="table-wrapper">
                        <table class="table table-hover">
                            <thead>
                            <tr>
                                <th>ID</th>
                                <th>标题</th>
                                <th>版本</th>
                                <th>大小</th>
                                <th>分类</th>
                                <th>下载次数</th>
                                <th>状态</th>
                                <th>操作</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (empty($downloads)): ?>
                                <tr>
                                    <td colspan="8" class="text-center text-muted py-4">暂无下载文件。</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($downloads as $d): ?>
                                    <tr>
                                        <td>#<?= (int)$d['id'] ?></td>
                                        <td class="fw-bold"><?= e($d['title']) ?></td>
                                        <td><?= e($d['version']) ?></td>
                                        <td><?= e($d['file_size']) ?></td>
                                        <td><span class="badge-soft badge-info"><?= e($d['category']) ?></span></td>
                                        <td><?= (int)($d['download_count'] ?? 0) ?></td>
                                        <td>
                                            <?php if ((int)($d['is_active'] ?? 1) === 1): ?>
                                                <span class="badge-soft badge-active">激活</span>
                                            <?php else: ?>
                                                <span class="badge-soft badge-hidden">隐藏</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <a class="btn btn-info-custom me-1" href="../<?= e($d['file_path']) ?>" target="_blank">
                                                <i class="fas fa-download"></i>
                                            </a>

                                            <button type="button" class="btn btn-secondary btn-sm me-1"
                                                    data-edit-type="download"
                                                    data-row="<?= htmlspecialchars(json_encode($d, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
                                                    onclick="openEditFromBtn(this)">
                                                <i class="fas fa-edit"></i>
                                            </button>

                                            <button type="button" class="btn btn-warning-custom me-1"
                                                    data-action="toggle_download"
                                                    data-id="<?= (int)$d['id'] ?>"
                                                    data-tab="downloads"
                                                    onclick="submitActionFromBtn(this)">
                                                <i class="fas fa-toggle-on"></i>
                                            </button>

                                            <button type="button" class="btn btn-danger-custom"
                                                    data-action="delete_download"
                                                    data-id="<?= (int)$d['id'] ?>"
                                                    data-tab="downloads"
                                                    data-msg="确定要删除该文件吗？文件也会从服务器删除。"
                                                    onclick="submitActionFromBtn(this)">
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($tab === 'coupons'): ?>
        <section>
            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-gift"></i>
                    生成优惠码
                </div>
                <div class="card-body-custom">
                    <form method="post" action="index.php" class="form-section">
                        <input type="hidden" name="action" value="add_discount_code">
                        <input type="hidden" name="tab" value="coupons">

                        <div class="row g-3">
                            <div class="col-md-4">
                                <label class="form-label">优惠码</label>
                                <input type="text" name="code" class="form-control" value="<?= e(old('code')) ?>" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">积分值</label>
                                <input type="number" name="points_value" class="form-control" value="<?= e(old('points_value', '100')) ?>" min="1" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">过期时间</label>
                                <input type="date" name="expires" class="form-control" value="<?= e(old('expires')) ?>">
                            </div>
                            <div class="col-md-2 d-flex align-items-end">
                                <button type="submit" class="btn btn-primary-custom w-100">生成</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-list"></i>
                    优惠码列表
                </div>
                <div class="card-body-custom">
                    <div class="table-wrapper">
                        <table class="table table-hover">
                            <thead>
                            <tr>
                                <th>ID</th>
                                <th>优惠码</th>
                                <th>积分值</th>
                                <th>过期时间</th>
                                <th>状态</th>
                                <th>操作</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (empty($discountCodes)): ?>
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-4">暂无优惠码。</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($discountCodes as $c): ?>
                                    <?php
                                    $isUsed = (int)($c['is_used'] ?? 0) === 1;
                                    $expired = !empty($c['expires_at']) && strtotime($c['expires_at']) < time();
                                    ?>
                                    <tr>
                                        <td>#<?= (int)$c['id'] ?></td>
                                        <td><kbd><?= e($c['code']) ?></kbd></td>
                                        <td><span class="badge-soft badge-active">+<?= (int)$c['points_value'] ?></span></td>
                                        <td><?= e($c['expires_at'] ? date('Y-m-d', strtotime($c['expires_at'])) : '永久有效') ?></td>
                                        <td>
                                            <?php if ($isUsed): ?>
                                                <span class="badge-soft badge-hidden">已使用</span>
                                            <?php elseif ($expired): ?>
                                                <span class="badge-soft badge-danger">已过期</span>
                                            <?php else: ?>
                                                <span class="badge-soft badge-active">可使用</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <button type="button" class="btn btn-danger-custom"
                                                    data-action="delete_coupon"
                                                    data-id="<?= (int)$c['id'] ?>"
                                                    data-tab="coupons"
                                                    data-msg="确定要删除该优惠码吗？"
                                                    onclick="submitActionFromBtn(this)">
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($tab === 'users'): ?>
        <section>
            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-users"></i>
                    普通用户管理
                </div>
                <div class="card-body-custom">
                    <div class="table-wrapper">
                        <table class="table table-hover">
                            <thead>
                            <tr>
                                <th>ID</th>
                                <th>用户名</th>
                                <th>邮箱</th>
                                <th>积分</th>
                                <th>状态</th>
                                <th>操作</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php
                            $hasNormalUser = false;
                            foreach ($users as $u):
                                if ((int)$u['is_admin'] === 1) continue;
                                $hasNormalUser = true;
                                ?>
                                <tr>
                                    <td>#<?= (int)$u['id'] ?></td>
                                    <td class="fw-bold"><?= e($u['username']) ?></td>
                                    <td><?= e($u['email']) ?></td>
                                    <td><span class="badge-soft badge-warning"><?= (int)($u['points'] ?? 0) ?></span></td>
                                    <td>
                                        <?php if ((int)($u['is_banned'] ?? 0) === 1): ?>
                                            <span class="badge-soft badge-danger">已封禁</span>
                                        <?php else: ?>
                                            <span class="badge-soft badge-active">正常</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <form method="post" action="index.php" class="inline-form me-1">
                                            <input type="hidden" name="action" value="add_points">
                                            <input type="hidden" name="tab" value="users">
                                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                            <input type="hidden" name="reason" value="管理员发放">
                                            <input type="number" name="points_amount" class="form-control" placeholder="积分" min="1" required>
                                            <button type="submit" class="btn btn-success-custom">发放</button>
                                        </form>

                                        <form method="post" action="index.php" class="inline-form me-1">
                                            <input type="hidden" name="action" value="reduce_points">
                                            <input type="hidden" name="tab" value="users">
                                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                            <input type="hidden" name="reason" value="管理员扣除">
                                            <input type="number" name="points_amount" class="form-control" placeholder="积分" min="1" required>
                                            <button type="submit" class="btn btn-danger-custom">扣除</button>
                                        </form>

                                        <button type="button" class="btn btn-info-custom me-1"
                                                onclick="openReset(<?= (int)$u['id'] ?>, '<?= e($u['username']) ?>')">
                                            <i class="fas fa-key"></i>
                                        </button>

                                        <?php if ((int)($u['is_banned'] ?? 0) === 1): ?>
                                            <button type="button" class="btn btn-warning-custom me-1"
                                                    data-action="unban_user"
                                                    data-id="<?= (int)$u['id'] ?>"
                                                    data-tab="users"
                                                    data-msg="确定要解封该用户吗？"
                                                    onclick="submitActionFromBtn(this)">
                                                解封
                                            </button>
                                        <?php else: ?>
                                            <button type="button" class="btn btn-danger-custom me-1"
                                                    data-action="ban_user"
                                                    data-id="<?= (int)$u['id'] ?>"
                                                    data-tab="users"
                                                    data-msg="确定要封禁该用户吗？"
                                                    onclick="submitActionFromBtn(this)">
                                                封禁
                                            </button>
                                        <?php endif; ?>

                                        <button type="button" class="btn btn-danger-custom"
                                                data-action="delete_user"
                                                data-id="<?= (int)$u['id'] ?>"
                                                data-tab="users"
                                                data-msg="确定要删除该用户吗？此操作不可恢复。"
                                                onclick="submitActionFromBtn(this)">
                                            <i class="fas fa-trash-alt"></i>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <?php if (!$hasNormalUser): ?>
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-4">暂无普通用户。</td>
                                </tr>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($tab === 'admins'): ?>
        <section>
            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-user-shield"></i>
                    管理员列表
                </div>
                <div class="card-body-custom">
                    <div class="table-wrapper">
                        <table class="table table-hover">
                            <thead>
                            <tr>
                                <th>ID</th>
                                <th>用户名</th>
                                <th>邮箱</th>
                                <th>积分</th>
                                <th>状态</th>
                                <th>操作</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php
                            $hasAdmin = false;
                            foreach ($users as $u):
                                if ((int)$u['is_admin'] !== 1) continue;
                                $hasAdmin = true;
                                ?>
                                <tr>
                                    <td>#<?= (int)$u['id'] ?></td>
                                    <td class="fw-bold"><?= e($u['username']) ?></td>
                                    <td><?= e($u['email']) ?></td>
                                    <td><?= (int)($u['points'] ?? 0) ?></td>
                                    <td>
                                        <?php if ((int)$u['id'] === (int)$_SESSION['user_id']): ?>
                                            <span class="badge-soft badge-info">当前账号</span>
                                        <?php else: ?>
                                            <span class="badge-soft badge-active">管理员</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ((int)$u['id'] !== (int)$_SESSION['user_id']): ?>
                                            <button type="button" class="btn btn-danger-custom"
                                                    data-action="demote_admin"
                                                    data-id="<?= (int)$u['id'] ?>"
                                                    data-tab="admins"
                                                    data-msg="确定要将该管理员降级为普通用户吗？"
                                                    onclick="submitActionFromBtn(this)">
                                                降级
                                            </button>
                                        <?php else: ?>
                                            <span class="text-muted">—</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <?php if (!$hasAdmin): ?>
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-4">暂无管理员。</td>
                                </tr>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-user-plus"></i>
                    提升新管理员
                </div>
                <div class="card-body-custom">
                    <form method="post" action="index.php" class="form-section">
                        <input type="hidden" name="action" value="promote_admin">
                        <input type="hidden" name="tab" value="admins">

                        <div class="row g-3 align-items-end">
                            <div class="col-md-8">
                                <label class="form-label">选择普通用户</label>
                                <select name="user_id" class="form-select" required>
                                    <option value="">-- 请选择用户 --</option>
                                    <?php foreach ($users as $u): ?>
                                        <?php if ((int)$u['is_admin'] === 1) continue; ?>
                                        <option value="<?= (int)$u['id'] ?>" <?= old('user_id') == $u['id'] ? 'selected' : '' ?>>
                                            <?= e($u['username']) ?> (ID: <?= (int)$u['id'] ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <button type="submit" class="btn btn-primary-custom w-100">确认提升</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($tab === 'account'): ?>
        <section>
            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-key"></i>
                    修改登录密码
                </div>
                <div class="card-body-custom">
                    <form method="post" action="index.php" class="form-section">
                        <input type="hidden" name="action" value="change_password">
                        <input type="hidden" name="tab" value="account">

                        <div class="row g-3">
                            <div class="col-md-4">
                                <label class="form-label">当前密码</label>
                                <input type="password" name="current_password" class="form-control" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">新密码</label>
                                <input type="password" name="new_password" class="form-control" minlength="8" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">确认新密码</label>
                                <input type="password" name="confirm_password" class="form-control" minlength="8" required>
                            </div>
                        </div>

                        <div class="mt-3">
                            <button type="submit" class="btn btn-primary-custom">
                                <i class="fas fa-save me-1"></i>修改密码
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header-custom">
                    <i class="fas fa-user-edit"></i>
                    修改账号资料
                </div>
                <div class="card-body-custom">
                    <form method="post" action="index.php" class="form-section">
                        <input type="hidden" name="action" value="change_account">
                        <input type="hidden" name="tab" value="account">

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label">用户名</label>
                                <input type="text" name="new_username" class="form-control"
                                       value="<?= e(old('new_username', $currentUser['username'])) ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">邮箱</label>
                                <input type="email" name="new_email" class="form-control"
                                       value="<?= e(old('new_email', $currentUser['email'])) ?>" required>
                            </div>
                        </div>

                        <div class="mt-3">
                            <button type="submit" class="btn btn-primary-custom">
                                <i class="fas fa-save me-1"></i>保存资料
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </section>
    <?php endif; ?>
</main>

<!-- 通用编辑模态框 -->
<div class="modal fade" id="editModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="editModalTitle">编辑</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form id="editForm" method="post" action="index.php"></form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">取消</button>
                <button type="submit" form="editForm" class="btn btn-primary-custom">保存修改</button>
            </div>
        </div>
    </div>
</div>

<!-- 重置用户密码模态框 -->
<div class="modal fade" id="resetModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header" style="background: linear-gradient(135deg, #f59e0b, #d97706);">
                <h5 class="modal-title">重置用户密码</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted mb-3">正在为用户 <strong id="resetUsernameDisplay"></strong> 重置密码。</p>
                <form id="resetForm" method="post" action="index.php">
                    <input type="hidden" name="action" value="reset_user_password">
                    <input type="hidden" name="tab" value="users">
                    <input type="hidden" name="user_id" id="resetUserId" value="">

                    <div class="mb-3">
                        <label class="form-label">新密码</label>
                        <input type="password" name="new_password" class="form-control" minlength="6" required autofocus>
                        <div class="form-text">至少 6 位字符</div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">取消</button>
                <button type="submit" form="resetForm" class="btn btn-warning-custom">确认重置</button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
    const EDIT_SCHEMAS = {
        product: {
            title: '编辑产品',
            action: 'update_product',
            tab: 'products',
            fields: [
                { name: 'name', label: '产品名称', type: 'text', required: true },
                { name: 'price_points', label: '所需积分', type: 'number', required: true, min: 0 },
                { name: 'duration_days', label: '有效天数', type: 'number', required: true, min: 1 },
                { name: 'description', label: '产品描述', type: 'textarea' },
                { name: 'is_active', label: '状态', type: 'select', default: 1, options: { 1: '激活', 0: '隐藏' } }
            ]
        },
        announcement: {
            title: '编辑公告',
            action: 'update_announcement',
            tab: 'announcements',
            fields: [
                { name: 'title', label: '公告标题', type: 'text', required: true },
                { name: 'content', label: '公告内容', type: 'textarea', required: true },
                { name: 'is_active', label: '状态', type: 'select', default: 1, options: { 1: '激活', 0: '隐藏' } }
            ]
        },
        nav: {
            title: '编辑导航链接',
            action: 'update_nav_link',
            tab: 'navigation',
            fields: [
                { name: 'label', label: '显示文字', type: 'text', required: true },
                { name: 'url', label: '跳转链接', type: 'text', required: true },
                { name: 'sort_order', label: '排序', type: 'number', default: 0 },
                { name: 'is_active', label: '状态', type: 'select', default: 1, options: { 1: '激活', 0: '隐藏' } }
            ]
        },
        link: {
            title: '编辑友情链接',
            action: 'update_link',
            tab: 'links',
            fields: [
                { name: 'name', label: '网站名称', type: 'text', required: true },
                { name: 'url', label: '网站链接', type: 'text', required: true },
                { name: 'description', label: '描述', type: 'text' },
                { name: 'sort_order', label: '排序', type: 'number', default: 0 },
                { name: 'is_active', label: '状态', type: 'select', default: 1, options: { 1: '激活', 0: '隐藏' } }
            ]
        },
        section: {
            title: '编辑自定义板块',
            action: 'update_section',
            tab: 'sections',
            fields: [
                { name: 'title', label: '板块标题', type: 'text', required: true },
                { name: 'content', label: '板块内容（HTML）', type: 'textarea' },
                { name: 'sort_order', label: '排序', type: 'number', default: 0 },
                { name: 'is_active', label: '状态', type: 'select', default: 1, options: { 1: '激活', 0: '隐藏' } }
            ]
        },
        download: {
            title: '编辑下载文件',
            action: 'update_download',
            tab: 'downloads',
            fields: [
                { name: 'title', label: '文件标题', type: 'text', required: true },
                { name: 'version', label: '版本号', type: 'text', required: true },
                {
                    name: 'category',
                    label: '文件分类',
                    type: 'select',
                    default: 'other',
                    options: { client: '客户端', doc: '文档', other: '其他' }
                },
                { name: 'description', label: '文件描述', type: 'textarea' },
                { name: 'is_active', label: '状态', type: 'select', default: 1, options: { 1: '激活', 0: '隐藏' } }
            ]
        }
    };

    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function openEditFromBtn(btn) {
        const type = btn.dataset.editType;
        let row = {};

        try {
            row = JSON.parse(btn.dataset.row || '{}');
        } catch (e) {
            row = {};
        }

        openEdit(type, row);
    }

    function openEdit(type, row) {
        const schema = EDIT_SCHEMAS[type];
        if (!schema) return;

        let html = '';
        html += '<input type="hidden" name="action" value="' + escapeHtml(schema.action) + '">';
        html += '<input type="hidden" name="tab" value="' + escapeHtml(schema.tab) + '">';
        html += '<input type="hidden" name="id" value="' + escapeHtml(row.id || '') + '">';

        schema.fields.forEach(field => {
            let value = row[field.name];
            if (value === undefined || value === null || value === '') {
                value = field.default !== undefined ? field.default : '';
            }

            html += '<div class="mb-3">';
            html += '<label class="form-label">' + escapeHtml(field.label) + '</label>';

            if (field.type === 'textarea') {
                html += '<textarea name="' + escapeHtml(field.name) + '" class="form-control" rows="4"' +
                    (field.required ? ' required' : '') + '>' + escapeHtml(value) + '</textarea>';
            } else if (field.type === 'select') {
                html += '<select name="' + escapeHtml(field.name) + '" class="form-select"' +
                    (field.required ? ' required' : '') + '>';

                Object.entries(field.options || {}).forEach(([optValue, optLabel]) => {
                    const selected = String(value) === String(optValue) ? ' selected' : '';
                    html += '<option value="' + escapeHtml(optValue) + '"' + selected + '>' + escapeHtml(optLabel) + '</option>';
                });

                html += '</select>';
            } else {
                html += '<input type="' + escapeHtml(field.type) + '" name="' + escapeHtml(field.name) +
                    '" class="form-control" value="' + escapeHtml(value) + '"' +
                    (field.required ? ' required' : '') +
                    (field.min !== undefined ? ' min="' + escapeHtml(field.min) + '"' : '') +
                    '>';
            }

            html += '</div>';
        });

        document.getElementById('editModalTitle').textContent = schema.title;
        document.getElementById('editForm').innerHTML = html;

        const modal = new bootstrap.Modal(document.getElementById('editModal'));
        modal.show();
    }

    function submitActionFromBtn(btn) {
        const action = btn.dataset.action;
        const id = btn.dataset.id;
        const tab = btn.dataset.tab;
        const msg = btn.dataset.msg;

        if (msg && !confirm(msg)) {
            return;
        }

        const form = document.createElement('form');
        form.method = 'POST';
        form.action = 'index.php';
        form.style.display = 'none';

        const addAction = document.createElement('input');
        addAction.type = 'hidden';
        addAction.name = 'action';
        addAction.value = action;
        form.appendChild(addAction);

        const addTab = document.createElement('input');
        addTab.type = 'hidden';
        addTab.name = 'tab';
        addTab.value = tab;
        form.appendChild(addTab);

        const addId = document.createElement('input');
        addId.type = 'hidden';
        addId.name = 'target_id';
        addId.value = id;
        form.appendChild(addId);

        document.body.appendChild(form);
        form.submit();
    }

    function openReset(userId, username) {
        document.getElementById('resetUserId').value = userId;
        document.getElementById('resetUsernameDisplay').textContent = username;

        const modal = new bootstrap.Modal(document.getElementById('resetModal'));
        modal.show();
    }
</script>

<?php if ($tab === 'dashboard'): ?>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        if (typeof echarts === 'undefined') return;

        const userGrowthDates = <?= json_encode(array_column($userGrowth, 'date'), JSON_UNESCAPED_UNICODE) ?>;
        const userGrowthCounts = <?= json_encode(array_column($userGrowth, 'count')) ?>;

        const pointsFlowDates = <?= json_encode(array_column($pointsFlow, 'date'), JSON_UNESCAPED_UNICODE) ?>;
        const pointsFlowIssued = <?= json_encode(array_column($pointsFlow, 'issued')) ?>;
        const pointsFlowDeducted = <?= json_encode(array_column($pointsFlow, 'deducted')) ?>;

        const productSalesNames = <?= json_encode(array_column($productSales, 'name'), JSON_UNESCAPED_UNICODE) ?>;
        const productSalesCounts = <?= json_encode(array_column($productSales, 'sales')) ?>;

        const userGrowthChart = echarts.init(document.getElementById('userGrowthChart'));
        userGrowthChart.setOption({
            tooltip: { trigger: 'axis' },
            grid: { left: '3%', right: '4%', bottom: '3%', containLabel: true },
            xAxis: {
                type: 'category',
                boundaryGap: false,
                data: userGrowthDates
            },
            yAxis: { type: 'value', minInterval: 1 },
            series: [{
                name: '新增用户',
                type: 'line',
                smooth: true,
                symbolSize: 8,
                data: userGrowthCounts,
                areaStyle: { opacity: 0.22 },
                itemStyle: { color: '#4361ee' },
                lineStyle: { width: 3 }
            }]
        });

        const pointsFlowChart = echarts.init(document.getElementById('pointsFlowChart'));
        pointsFlowChart.setOption({
            tooltip: { trigger: 'axis', axisPointer: { type: 'shadow' } },
            legend: { data: ['发放', '扣除'] },
            grid: { left: '3%', right: '4%', bottom: '3%', containLabel: true },
            xAxis: {
                type: 'category',
                data: pointsFlowDates
            },
            yAxis: { type: 'value' },
            series: [
                {
                    name: '发放',
                    type: 'bar',
                    stack: 'total',
                    data: pointsFlowIssued,
                    itemStyle: { color: '#4cc9f0', borderRadius: [6, 6, 0, 0] }
                },
                {
                    name: '扣除',
                    type: 'bar',
                    stack: 'total',
                    data: pointsFlowDeducted.map(v => -Math.abs(v)),
                    itemStyle: { color: '#f72585', borderRadius: [0, 0, 6, 6] }
                }
            ]
        });

        const productSalesChart = echarts.init(document.getElementById('productSalesChart'));
        productSalesChart.setOption({
            tooltip: { trigger: 'axis', axisPointer: { type: 'shadow' } },
            grid: { left: '3%', right: '6%', bottom: '3%', containLabel: true },
            xAxis: { type: 'value', minInterval: 1 },
            yAxis: {
                type: 'category',
                data: productSalesNames,
                inverse: true
            },
            series: [{
                name: '销量',
                type: 'bar',
                barWidth: '55%',
                data: productSalesCounts,
                itemStyle: {
                    color: new echarts.graphic.LinearGradient(0, 0, 1, 0, [
                        { offset: 0, color: '#4361ee' },
                        { offset: 1, color: '#4cc9f0' }
                    ]),
                    borderRadius: [0, 8, 8, 0]
                }
            }]
        });

        window.addEventListener('resize', function () {
            userGrowthChart.resize();
            pointsFlowChart.resize();
            productSalesChart.resize();
        });
    });
</script>
<?php endif; ?>

</body>
</html>
<?php
// 页面渲染完成后清理旧输入，避免刷新重复回填
$_SESSION['old_input'] = [];

if (ob_get_level()) {
    ob_end_flush();
}
