<?php
/**
 * CareerCompass 系统信息页面
 * 权限验证代码已嵌入 - 无需外部 auth.php
 */

// 错误显示（开发环境）
error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('log_errors', 1);

// 定义访问标识
define('ACCESS_ALLOWED', true);

// ============================================================================
// 嵌入权限验证代码（原 auth.php 内容）
// ============================================================================

// 会话管理
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * 检查登录
 */
function checkLogin($redirect = 'login.php') {
    if (!isset($_SESSION['user_id']) || empty($_SESSION['user_id'])) {
        header('Location: ' . $redirect);
        exit();
    }
}

/**
 * 检查管理员
 */
function checkAdmin($redirect = 'index.php?error=permission_denied') {
    checkLogin('login.php');
    
    if (!isset($_SESSION['is_admin']) || $_SESSION['is_admin'] != 1) {
        header('Location: ' . $redirect);
        exit();
    }
}

/**
 * 密码验证
 */
function verifyPassword($password, $hash) {
    if (empty($hash) || strlen($hash) < 60) {
        return false;
    }
    return password_verify($password, $hash);
}

/**
 * 获取数据库连接
 */
function getDB() {
    static $pdo = null;
    
    if ($pdo === null) {
        try {
            // 数据库配置（直接嵌入，无需 config.php）
            $dbHost = 'localhost';
            $dbName = 'yewu';
            $dbUser = 'yewu';
            $dbPass = 'TyPtwMK3shCtmx7b';
            $dbCharset = 'utf8mb4';
            
            $dsn = "mysql:host=" . $dbHost . ";dbname=" . $dbName . ";charset=" . $dbCharset;
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ];
            $pdo = new PDO($dsn, $dbUser, $dbPass, $options);
        } catch (PDOException $e) {
            error_log('数据库连接失败：' . $e->getMessage());
            die("数据库连接失败：" . $e->getMessage());
        }
    }
    
    return $pdo;
}

// ============================================================================
// 权限验证
// ============================================================================

checkAdmin();

// ============================================================================
// 获取系统信息
// ============================================================================

$websiteName = '润知云业务系统';
$db = getDB();

// 系统环境
$phpVersion = phpversion();
$serverOS = PHP_OS;
$serverSoftware = $_SERVER['SERVER_SOFTWARE'] ?? '未知';
$serverTime = date('Y-m-d H:i:s');
$serverIP = $_SERVER['SERVER_ADDR'] ?? '未知';

// 数据库信息
try {
    $stmt = $db->query("SELECT VERSION()");
    $mysqlVersion = $stmt->fetchColumn();
    
    $stmt = $db->query("SELECT DATABASE()");
    $mysqlDatabase = $stmt->fetchColumn();
    
    $stmt = $db->query("SELECT COUNT(*) FROM users");
    $totalUsers = $stmt->fetchColumn();
    
    $stmt = $db->query("SELECT COUNT(*) FROM users WHERE is_admin = 1");
    $totalAdmins = $stmt->fetchColumn();
    
    $stmt = $db->query("SELECT SUM(points) FROM users");
    $totalPoints = $stmt->fetchColumn() ?? 0;
} catch (Exception $e) {
    $mysqlVersion = '查询失败';
    $mysqlDatabase = 'N/A';
    $totalUsers = 'N/A';
    $totalAdmins = 'N/A';
    $totalPoints = 'N/A';
}

// 磁盘信息
$diskFree = @disk_free_space('/');
$diskTotal = @disk_total_space('/');
$diskUsage = $diskTotal > 0 ? round(($diskTotal - $diskFree) / $diskTotal * 100, 2) : 0;

// 当前用户
$currentUsername = $_SESSION['username'] ?? 'Unknown';
$currentUserId = $_SESSION['user_id'] ?? 0;
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>系统信息 - <?php echo htmlspecialchars($websiteName); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --primary: #4361ee;
            --primary-dark: #3f37c9;
            --gradient: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            --white: #ffffff;
            --bg: #f8fafc;
            --text: #1e293b;
            --text-muted: #64748b;
            --border: #e2e8f0;
            --radius: 12px;
            --success: #22c55e;
            --warning: #f59e0b;
            --info: #0ea5e9;
        }
        
        * { box-sizing: border-box; margin: 0; padding: 0; }
        
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: var(--bg);
            color: var(--text);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        
        .navbar {
            background: var(--gradient);
            padding: 1rem 2rem;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
        }
        
        .navbar-brand {
            color: white !important;
            font-weight: 700;
            font-size: 1.3rem;
            text-decoration: none;
        }
        
        .navbar-nav {
            display: flex;
            gap: 1rem;
            align-items: center;
        }
        
        .navbar-nav a {
            color: rgba(255,255,255,0.9) !important;
            text-decoration: none;
            font-size: 0.9rem;
            transition: opacity 0.2s;
        }
        
        .navbar-nav a:hover { opacity: 0.8; }
        
        .main-content {
            flex: 1;
            padding: 2rem;
            max-width: 1600px;
            margin: 0 auto;
            width: 100%;
        }
        
        .page-header {
            margin-bottom: 2rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 1rem;
        }
        
        .page-title {
            font-size: 1.8rem;
            font-weight: 700;
            color: var(--text);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        
        .user-info {
            background: var(--white);
            padding: 0.75rem 1.5rem;
            border-radius: 25px;
            border: 1px solid var(--border);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        
        .user-avatar {
            width: 32px;
            height: 32px;
            background: var(--gradient);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: 600;
            font-size: 0.9rem;
        }
        
        .columns-container {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(450px, 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
        }
        
        .card {
            background: var(--white);
            border-radius: var(--radius);
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            border: 1px solid var(--border);
            overflow: hidden;
        }
        
        .card-header {
            padding: 1.25rem 1.5rem;
            border-bottom: 1px solid var(--border);
            font-weight: 600;
            font-size: 1.1rem;
            color: var(--primary);
            display: flex;
            align-items: center;
            gap: 8px;
            background: linear-gradient(135deg, #eff6ff 0%, #f8fafc 100%);
        }
        
        .card-body {
            padding: 1.5rem;
        }
        
        .info-list {
            list-style: none;
            margin: 0;
            padding: 0;
        }
        
        .info-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.75rem 0;
            border-bottom: 1px solid var(--border);
        }
        
        .info-item:last-child {
            border-bottom: none;
        }
        
        .info-label {
            font-weight: 500;
            color: var(--text-muted);
            font-size: 0.9rem;
        }
        
        .info-value {
            font-weight: 600;
            color: var(--text);
            font-size: 0.9rem;
            text-align: right;
            word-break: break-all;
            max-width: 60%;
        }
        
        .info-value.success { color: var(--success); }
        .info-value.warning { color: var(--warning); }
        .info-value.info { color: var(--info); }
        
        .version-badge {
            display: inline-block;
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
            background: var(--gradient);
            color: white;
        }
        
        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
        }
        
        .status-badge.ok {
            background: #dcfce7;
            color: #16a34a;
        }
        
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1rem;
            margin-bottom: 2rem;
        }
        
        .stat-card {
            background: var(--white);
            border-radius: var(--radius);
            padding: 1.5rem;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            border: 1px solid var(--border);
            text-align: center;
        }
        
        .stat-icon {
            width: 50px;
            height: 50px;
            background: var(--gradient);
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 1.3rem;
            margin: 0 auto 1rem;
        }
        
        .stat-value {
            font-size: 2rem;
            font-weight: 700;
            color: var(--primary);
            margin-bottom: 0.5rem;
        }
        
        .stat-label {
            color: var(--text-muted);
            font-size: 0.9rem;
        }
        
        .btn-primary {
            background: var(--gradient);
            border: none;
            border-radius: 8px;
            padding: 0.625rem 1.25rem;
            font-weight: 500;
            transition: all 0.2s;
            color: white;
            text-decoration: none;
            display: inline-block;
        }
        
        .btn-primary:hover {
            transform: translateY(-1px);
            box-shadow: 0 10px 40px rgba(67,97,238,0.15);
            color: white;
        }
        
        @media (max-width: 992px) {
            .columns-container {
                grid-template-columns: 1fr;
            }
        }
        
        @media (max-width: 768px) {
            .navbar { padding: 0.75rem 1rem; }
            .main-content { padding: 1rem; }
            .page-title { font-size: 1.5rem; }
            .card-body { padding: 1rem; }
            .info-item { flex-direction: column; align-items: flex-start; gap: 0.5rem; }
            .info-value { text-align: left; max-width: 100%; }
            .stats-grid { grid-template-columns: repeat(2, 1fr); }
        }
    </style>
</head>
<body>
    <!-- 顶部导航 -->
    <nav class="navbar">
        <div class="d-flex justify-content-between align-items-center w-100">
            <a href="./admin" class="navbar-brand">
                <i class="fas fa-cog me-2"></i><?php echo htmlspecialchars($websiteName); ?> 管理后台
            </a>
            <div class="navbar-nav">
                <a href="./admin"><i class="fas fa-arrow-left me-1"></i>返回后台</a>
                <a href="index.php"><i class="fas fa-home me-1"></i>前台首页</a>
                <a href="logout.php"><i class="fas fa-sign-out-alt me-1"></i>退出</a>
            </div>
        </div>
    </nav>

    <!-- 主内容区 -->
    <main class="main-content">
        <div class="page-header">
            <div>
                <h1 class="page-title">
                    <i class="fas fa-info-circle"></i>
                    系统信息
                </h1>
            </div>
            <div class="d-flex gap-2">
                <div class="user-info">
                    <div class="user-avatar">
                        <?php echo strtoupper(substr($currentUsername, 0, 1)); ?>
                    </div>
                    <span><?php echo htmlspecialchars($currentUsername); ?></span>
                </div>
                <button class="btn btn-primary" onclick="location.reload()">
                    <i class="fas fa-sync-alt me-1"></i>刷新
                </button>
            </div>
        </div>
        
        <!-- 统计卡片 -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-icon">
                    <i class="fas fa-users"></i>
                </div>
                <div class="stat-value"><?php echo number_format($totalUsers); ?></div>
                <div class="stat-label">总用户数</div>
            </div>
            <div class="stat-card">
                <div class="stat-icon">
                    <i class="fas fa-user-shield"></i>
                </div>
                <div class="stat-value"><?php echo number_format($totalAdmins); ?></div>
                <div class="stat-label">管理员数</div>
            </div>
            <div class="stat-card">
                <div class="stat-icon">
                    <i class="fas fa-coins"></i>
                </div>
                <div class="stat-value"><?php echo number_format($totalPoints); ?></div>
                <div class="stat-label">总积分</div>
            </div>
            <div class="stat-card">
                <div class="stat-icon">
                    <i class="fas fa-database"></i>
                </div>
                <div class="stat-value"><?php echo htmlspecialchars($mysqlVersion); ?></div>
                <div class="stat-label">MySQL 版本</div>
            </div>
        </div>
        
        <!-- 横向分列布局 -->
        <div class="columns-container">
            <!-- 第一列：系统环境 -->
            <div class="card">
                <div class="card-header">
                    <i class="fas fa-server"></i>
                    系统环境
                </div>
                <div class="card-body">
                    <ul class="info-list">
                        <li class="info-item">
                            <span class="info-label">操作系统</span>
                            <span class="info-value"><?php echo htmlspecialchars($serverOS); ?></span>
                        </li>
                        <li class="info-item">
                            <span class="info-label">PHP 版本</span>
                            <span class="info-value success"><?php echo htmlspecialchars($phpVersion); ?></span>
                        </li>
                        <li class="info-item">
                            <span class="info-label">服务器软件</span>
                            <span class="info-value"><?php echo htmlspecialchars($serverSoftware); ?></span>
                        </li>
                        <li class="info-item">
                            <span class="info-label">服务器 IP</span>
                            <span class="info-value"><?php echo htmlspecialchars($serverIP); ?></span>
                        </li>
                        <li class="info-item">
                            <span class="info-label">服务器时间</span>
                            <span class="info-value"><?php echo htmlspecialchars($serverTime); ?></span>
                        </li>
                    </ul>
                </div>
            </div>
            
            <!-- 第二列：数据库信息 -->
            <div class="card">
                <div class="card-header">
                    <i class="fas fa-database"></i>
                    数据库信息
                </div>
                <div class="card-body">
                    <ul class="info-list">
                        <li class="info-item">
                            <span class="info-label">MySQL 版本</span>
                            <span class="info-value success"><?php echo htmlspecialchars($mysqlVersion); ?></span>
                        </li>
                        <li class="info-item">
                            <span class="info-label">数据库名</span>
                            <span class="info-value"><?php echo htmlspecialchars($mysqlDatabase); ?></span>
                        </li>
                        <li class="info-item">
                            <span class="info-label">总用户数</span>
                            <span class="info-value"><?php echo htmlspecialchars($totalUsers); ?></span>
                        </li>
                        <li class="info-item">
                            <span class="info-label">管理员数</span>
                            <span class="info-value"><?php echo htmlspecialchars($totalAdmins); ?></span>
                        </li>
                        <li class="info-item">
                            <span class="info-label">连接状态</span>
                            <span class="info-value success">
                                <span class="status-badge ok">
                                    <i class="fas fa-check-circle"></i>正常
                                </span>
                            </span>
                        </li>
                    </ul>
                </div>
            </div>
            
            <!-- 第三列：磁盘信息 -->
            <div class="card">
                <div class="card-header">
                    <i class="fas fa-hdd"></i>
                    磁盘信息
                </div>
                <div class="card-body">
                    <ul class="info-list">
                        <li class="info-item">
                            <span class="info-label">磁盘可用</span>
                            <span class="info-value success"><?php echo $diskFree ? round($diskFree / 1024 / 1024 / 1024, 2) . ' GB' : '未知'; ?></span>
                        </li>
                        <li class="info-item">
                            <span class="info-label">磁盘总量</span>
                            <span class="info-value"><?php echo $diskTotal ? round($diskTotal / 1024 / 1024 / 1024, 2) . ' GB' : '未知'; ?></span>
                        </li>
                        <li class="info-item">
                            <span class="info-label">磁盘使用率</span>
                            <span class="info-value <?php echo $diskUsage > 80 ? 'warning' : 'success'; ?>">
                                <?php echo $diskUsage; ?>%
                            </span>
                        </li>
                    </ul>
                </div>
            </div>
            
            <!-- 第四列：源码版本（直接写在 HTML 中） -->
            <div class="card">
                <div class="card-header">
                    <i class="fas fa-code-branch"></i>
                    源码版本
                </div>
                <div class="card-body">
                    <ul class="info-list">
                        <li class="info-item">
                            <span class="info-label">系统名称</span>
                            <span class="info-value">Runzhi-Cloud-Business-System</span>
                        </li>
                        <li class="info-item">
                            <span class="info-label">版本号</span>
                            <span class="info-value">
                                <span class="version-badge">v2.0.0</span>
                            </span>
                        </li>
                        <li class="info-item">
                            <span class="info-label">构建号</span>
                            <span class="info-value">20260001</span>
                        </li>
                        <li class="info-item">
                            <span class="info-label">发布日期</span>
                            <span class="info-value">2026-04</span>
                        </li>
                        </li>
                        <li class="info-item">
                            <span class="info-label">开发团队</span>
                            <span class="info-value">润知云源码团队</span>
                        </li>
                        <li class="info-item">
                            <span class="info-label">许可证</span>
                            <span class="info-value">开源版</span>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // 刷新页面
        function refreshPage() {
            location.reload();
        }
        
        // 自动隐藏错误提示
        setTimeout(() => {
            const alerts = document.querySelectorAll('.alert');
            alerts.forEach(alert => {
                alert.style.opacity = '0';
                alert.style.transition = 'opacity 0.5s ease';
                setTimeout(() => alert.remove(), 500);
            });
        }, 5000);
    </script>
</body>
</html>