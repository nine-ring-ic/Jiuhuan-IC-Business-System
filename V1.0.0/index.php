<?php
require_once 'config.php';

// === 安全与配置初始化 ===
$website_name = defined('WEBSITE_NAME') ? WEBSITE_NAME : '润知云业务系统';
$current_time = date('Y-m-d H:i:s');

// --- 检查维护模式 ---
try {
    $db = getDB();
    $stmt = $db->prepare("SELECT maintenance_mode FROM homepage_hero WHERE is_active = 1 LIMIT 1");
    $stmt->execute();
    $maintenanceMode = (bool)$stmt->fetchColumn();

    if ($maintenanceMode) {
        http_response_code(503);
        ?>
        <!DOCTYPE html>
        <html lang="zh-CN">
        <head><meta charset="UTF-8"><title>站点维护中</title></head>
        <body style="font-family: sans-serif; height: 100vh; display: flex; align-items: center; justify-content: center; background: #f8fafc;">
            <div style="text-align: center; padding: 2rem; background: white; border-radius: 12px; box-shadow: 0 4px 20px rgba(0,0,0,0.1); border: 1px solid #e2e8f0;">
                <h1 style="color: #4361ee; margin-bottom: 1rem; font-weight: 700;">🚧 系统维护中</h1>
                <p style="color: #64748b; font-size: 1.1rem; margin-bottom: 0.5rem;">我们正在对系统进行升级维护，暂时无法访问。</p>
                <p style="color: #94a3b8; font-size: 0.9rem;">预计恢复时间：另行通知</p>
            </div>
        </body>
        </html>
        <?php
        exit();
    }
} catch (PDOException $e) {
    error_log("首页维护模式检测失败：" . $e->getMessage());
    die("系统连接异常，请稍后重试。");
}

// === 获取数据 ===
try {
    $db = getDB();

    // 1. 获取主页英雄配置
    $stmt = $db->prepare("SELECT * FROM homepage_hero WHERE is_active = 1 LIMIT 1");
    $stmt->execute();
    $heroConfig = $stmt->fetch();
    
    if (!$heroConfig) {
        $heroConfig = [
            'image_path' => 'assets/default-hero.jpg',
            'video_path' => null,
            'global_logo_path' => null,
            'custom_bg_path' => null,
            'title' => $website_name,
            'subtitle' => '提供极致体验的企业上云服务...',
            'button_text' => '立即体验',
            'button_link' => '#products'
        ];
    }

    // 2. 获取导航链接
    $navLinks = [];
    try {
        $stmt = $db->prepare("SELECT label, url FROM navigation_links WHERE is_active = 1 ORDER BY sort_order ASC");
        $stmt->execute();
        $navLinks = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $navLinks = [
            ['label' => '下载中心', 'url' => 'downloads.php'],
            ['label' => '公告中心', 'url' => 'announcements.php'],
            ['label' => '解决方案', 'url' => '#features']
        ];
    }

    // 3. 获取产品列表
    $stmt = $db->prepare("SELECT * FROM products WHERE is_active = 1 ORDER BY price_points ASC");
    $stmt->execute();
    $products = $stmt->fetchAll();

    // 4. 获取公告（前 5 条）
    $stmt = $db->prepare("SELECT * FROM announcements WHERE is_active = 1 ORDER BY created_at DESC LIMIT 5");
    $stmt->execute();
    $announcements = $stmt->fetchAll();

    // 5. 获取 ICP 备案号
    $icpNumber = '';
    try {
        $stmt = $db->prepare("SELECT setting_value FROM settings WHERE setting_key = 'icp_number'");
        $stmt->execute();
        $icpNumber = $stmt->fetchColumn() ?: '';
    } catch (Exception $e) {
        $icpNumber = '';
    }

    // === 6. 用户会话检查（修复版）===
    // 确保会话已启动
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    $is_logged_in = isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);
    $user_points = 0;
    $is_admin = false;
    $user_avatar = '/avatar/default.jpg';
    $user_username = '游客';
    $hasSignedIn = false;
    $consecutiveDays = 0;
    $signInPoints = defined('SIGN_IN_POINTS') ? SIGN_IN_POINTS : 10;

    if ($is_logged_in) {
        try {
            $db = getDB();
            // 查询时同时获取 is_admin 和 avatar
            $stmt = $db->prepare("SELECT id, username, email, points, is_admin, avatar, is_banned FROM users WHERE id = ?");
            $stmt->execute([$_SESSION['user_id']]);
            $user = $stmt->fetch();

            if ($user && !$user['is_banned']) {
                // 正确类型转换
                $is_admin = !empty($user['is_admin']) && $user['is_admin'] != 0;
                $user_username = htmlspecialchars($user['username'] ?? '用户');
                $user_points = (int)($user['points'] ?? 0);
                $user_avatar = !empty($user['avatar']) && file_exists($user['avatar']) 
                                ? htmlspecialchars($user['avatar']) 
                                : '/avatar/default.jpg';

                // 签到状态检查
                $today = date('Y-m-d');
                $stmt = $db->prepare("SELECT id FROM sign_ins WHERE user_id = ? AND sign_date = ?");
                $stmt->execute([$_SESSION['user_id'], $today]);
                $hasSignedIn = (bool)$stmt->fetch();

                // 连续签到计算
                $maxConsecutive = defined('MAX_CONSECUTIVE_DAYS') ? MAX_CONSECUTIVE_DAYS : 7;
                $bonus = defined('CONSECUTIVE_BONUS') ? CONSECUTIVE_BONUS : 5;
                
                $stmt = $db->prepare("
                    SELECT COUNT(*) as count FROM sign_ins
                    WHERE user_id = ?
                    AND sign_date >= DATE_SUB(NOW(), INTERVAL ? DAY)
                ");
                $stmt->execute([$_SESSION['user_id'], $maxConsecutive]);
                $result = $stmt->fetch();
                $consecutiveDays = (int)($result['count'] ?? 0);
                
                $signInPoints += ($consecutiveDays > 0 && $consecutiveDays % $maxConsecutive == 0) ? $bonus : 0;
            } else {
                // 用户不存在或被封禁，清除会话
                $_SESSION = [];
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_destroy();
                }
                $is_logged_in = false;
            }
        } catch (Exception $e) {
            error_log("首页用户信息获取失败：" . $e->getMessage());
            $is_logged_in = false;
        }
    }
} catch (PDOException $e) {
    error_log("首页数据获取错误：" . $e->getMessage());
    $products = [];
    $announcements = [];
    $heroConfig = ['title' => '系统错误', 'subtitle' => '请管理员联系修复'];
    $icpNumber = '';
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($website_name); ?></title>
    <meta name="description" content="<?php echo htmlspecialchars($heroConfig['subtitle']); ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --primary: #4361ee;
            --primary-dark: #3f37c9;
            --secondary: #4cc9f0;
            --gradient: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            --white: #ffffff;
            --bg: #f8fafc;
            --text: #1e293b;
            --text-muted: #64748b;
            --border: #e2e8f0;
            --shadow: 0 1px 3px rgba(0,0,0,0.1);
            --shadow-lg: 0 10px 40px rgba(67,97,238,0.15);
            --radius: 12px;
        }
        
        * { box-sizing: border-box; margin: 0; padding: 0; }
        
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Microsoft YaHei', sans-serif;
            background: var(--bg);
            color: var(--text);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            line-height: 1.5;
        }
        
        /* 导航栏 - 简洁风格 */
        .navbar {
            background: var(--white);
            border-bottom: 1px solid var(--border);
            padding: 0.75rem 2rem;
            position: sticky;
            top: 0;
            z-index: 1000;
            box-shadow: var(--shadow);
        }
        
        .nav-logo {
            display: flex;
            align-items: center;
            gap: 10px;
            font-weight: 700;
            font-size: 1.2rem;
            color: var(--primary);
            text-decoration: none;
            transition: opacity 0.2s;
        }
        
        .nav-logo:hover { opacity: 0.9; }
        .nav-logo img { height: 32px; width: auto; border-radius: 4px; }
        
        .nav-menu {
            display: flex;
            align-items: center;
            gap: 1.5rem;
            font-size: 0.9rem;
        }
        
        .nav-menu a {
            color: var(--text-muted);
            text-decoration: none;
            transition: color 0.2s;
            font-weight: 500;
        }
        
        .nav-menu a:hover { color: var(--primary); }
        
        .auth-buttons {
            display: flex;
            gap: 0.5rem;
            align-items: center;
            flex-wrap: wrap;
        }
        
        .auth-buttons .btn-sm {
            padding: 6px 14px !important;
            font-size: 0.85rem !important;
            border-radius: 20px !important;
            white-space: nowrap;
        }
        
        .btn-login {
            background: var(--gradient);
            color: white !important;
            padding: 6px 16px;
            border-radius: 20px;
            font-weight: 500;
            text-decoration: none;
            transition: all 0.2s;
            border: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        
        .btn-login:hover {
            transform: translateY(-1px);
            box-shadow: var(--shadow-lg);
        }
        
        .btn-register {
            background: var(--white);
            color: var(--primary) !important;
            padding: 6px 16px;
            border-radius: 20px;
            font-weight: 500;
            text-decoration: none;
            transition: all 0.2s;
            border: 2px solid var(--primary);
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        
        .btn-register:hover {
            background: var(--primary);
            color: white !important;
            transform: translateY(-1px);
        }
        
        .user-avatar {
            width: 32px;
            height: 32px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid var(--primary);
        }
        
        .user-badge {
            background: var(--light-blue);
            color: var(--primary);
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
            border: 1px solid var(--primary);
        }
        
        /* 英雄区域 - 简洁现代 */
        .hero-section {
            position: relative;
            height: 560px;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            background: linear-gradient(135deg, var(--white) 0%, #f1f5f9 100%);
        }
        
        .hero-overlay {
            position: absolute;
            top: 0; left: 0; width: 100%; height: 100%;
            background: linear-gradient(135deg, rgba(67,97,238,0.08), rgba(114,9,183,0.08));
            z-index: 1;
        }
        
        .hero-bg {
            position: absolute;
            top: 0; left: 0; width: 100%; height: 100%;
            object-fit: cover;
            z-index: 0;
            opacity: 0.15;
        }
        
        .hero-content {
            position: relative;
            z-index: 2;
            text-align: center;
            color: var(--text);
            max-width: 800px;
            padding: 0 2rem;
            animation: fadeInUp 0.6s ease;
        }
        
        .hero-title {
            font-size: 2.8rem;
            font-weight: 800;
            margin-bottom: 1rem;
            background: var(--gradient);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
        }
        
        .hero-subtitle {
            font-size: 1.2rem;
            margin-bottom: 2rem;
            color: var(--text-muted);
            font-weight: 400;
        }
        
        .hero-btns {
            display: flex;
            justify-content: center;
            gap: 1rem;
            margin-top: 2rem;
            flex-wrap: wrap;
        }
        
        .btn-primary-large {
            background: var(--gradient);
            color: white;
            padding: 12px 32px;
            border-radius: 25px;
            font-weight: 600;
            font-size: 1rem;
            border: none;
            transition: all 0.2s;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        
        .btn-primary-large:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-lg);
            color: white;
        }
        
        .btn-secondary-large {
            background: transparent;
            color: var(--primary);
            border: 2px solid var(--primary);
            padding: 12px 32px;
            border-radius: 25px;
            font-weight: 600;
            font-size: 1rem;
            transition: all 0.2s;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        
        .btn-secondary-large:hover {
            background: var(--primary);
            color: white;
            transform: translateY(-2px);
        }
        
        /* 通用区块 */
        .section { padding: 4rem 2rem; background: var(--white); }
        .section-gray { background: var(--bg); }
        
        .section-title {
            font-size: 1.8rem;
            font-weight: 700;
            color: var(--text);
            text-align: center;
            margin-bottom: 3rem;
            position: relative;
        }
        
        .section-title::after {
            content: '';
            display: block;
            width: 60px;
            height: 3px;
            background: var(--gradient);
            margin: 12px auto 0;
            border-radius: 2px;
        }
        
        /* 特色卡片 */
        .feature-card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 1.5rem;
            text-align: center;
            transition: all 0.3s ease;
            height: 100%;
        }
        
        .feature-card:hover {
            transform: translateY(-4px);
            box-shadow: var(--shadow-lg);
            border-color: var(--primary);
        }
        
        .feature-icon {
            width: 56px;
            height: 56px;
            background: var(--gradient);
            border-radius: 14px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 1.3rem;
            margin: 0 auto 1rem;
        }
        
        .feature-card h4 {
            font-size: 1.1rem;
            font-weight: 600;
            color: var(--text);
            margin-bottom: 0.5rem;
        }
        
        .feature-card p {
            color: var(--text-muted);
            font-size: 0.9rem;
            margin: 0;
        }
        
        /* 产品卡片 */
        .product-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
            gap: 1.5rem;
        }
        
        .product-card {
            background: var(--white);
            border-radius: var(--radius);
            overflow: hidden;
            border: 1px solid var(--border);
            transition: all 0.3s ease;
        }
        
        .product-card:hover {
            transform: translateY(-4px);
            box-shadow: var(--shadow-lg);
            border-color: var(--primary);
        }
        
        .product-header {
            padding: 1rem 1.5rem;
            background: var(--bg);
            border-bottom: 1px solid var(--border);
        }
        
        .product-header h5 {
            font-size: 1.1rem;
            font-weight: 600;
            color: var(--text);
            margin: 0;
        }
        
        .product-body { padding: 1.5rem; }
        
        .product-body p {
            color: var(--text-muted);
            font-size: 0.9rem;
            margin-bottom: 1rem;
            min-height: 3em;
            overflow: hidden;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
        }
        
        .product-price {
            font-size: 1.1rem;
            font-weight: 700;
            color: var(--primary);
            margin: 1rem 0;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            flex-wrap: wrap;
        }
        
        .btn-buy {
            background: var(--gradient);
            color: white;
            width: 100%;
            padding: 10px;
            border-radius: 20px;
            font-weight: 600;
            border: none;
            cursor: pointer;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
        }
        
        .btn-buy:hover {
            transform: translateY(-1px);
            box-shadow: var(--shadow-lg);
        }
        
        .btn-require-login {
            background: var(--border);
            color: var(--text-muted);
            width: 100%;
            padding: 10px;
            border-radius: 20px;
            font-weight: 500;
            border: none;
            cursor: not-allowed;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
        }
        
        /* 快捷功能区 */
        .sidebar-cards {
            display: flex;
            flex-direction: column;
            gap: 1.5rem;
            max-width: 600px;
            margin: 0 auto;
        }
        
        .sidebar-card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 1.5rem;
            box-shadow: var(--shadow);
        }
        
        .sidebar-card h5 {
            font-size: 1.1rem;
            font-weight: 600;
            color: var(--text);
            margin-bottom: 1rem;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        
        .signin-points {
            font-size: 2rem;
            font-weight: 800;
            background: var(--gradient);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
            margin: 0.5rem 0;
        }
        
        .signin-btn {
            background: var(--gradient);
            color: white;
            padding: 12px 24px;
            border-radius: 25px;
            font-weight: 600;
            width: 100%;
            border: none;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }
        
        .signin-btn:hover {
            transform: translateY(-1px);
            box-shadow: var(--shadow-lg);
        }
        
        .signin-btn:disabled {
            background: var(--border);
            color: var(--text-muted);
            cursor: not-allowed;
            transform: none;
        }
        
        .signed-in {
            color: #22c55e;
            font-weight: 600;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
        }
        
        /* 公告样式 */
        .announcement-item {
            background: var(--bg);
            border-left: 4px solid var(--primary);
            padding: 12px 16px;
            margin-bottom: 12px;
            border-radius: 0 8px 8px 0;
            transition: all 0.2s ease;
        }
        
        .announcement-item:hover {
            background: var(--white);
            transform: translateX(4px);
            box-shadow: var(--shadow);
        }
        
        .announcement-item .fw-bold {
            font-size: 0.95rem;
            color: var(--text);
            margin-bottom: 4px;
        }
        
        .announcement-item .text-muted {
            font-size: 0.85rem;
        }
        
        /* 兑换码表单 */
        .input-group-lg .form-control {
            border-radius: 20px 0 0 20px;
            border-right: none;
        }
        
        .input-group-lg .btn {
            border-radius: 0 20px 20px 0;
            padding: 0.5rem 1.5rem;
        }
        
        /* 页脚 - 简洁风格 */
        footer {
            background: var(--white);
            border-top: 1px solid var(--border);
            padding: 2rem;
            text-align: center;
            margin-top: auto;
        }
        
        footer p {
            color: var(--text-muted);
            font-size: 0.85rem;
            margin-bottom: 0.5rem;
        }
        
        .footer-links {
            display: flex;
            justify-content: center;
            gap: 1.5rem;
            margin-bottom: 0.75rem;
            flex-wrap: wrap;
        }
        
        .footer-links a {
            color: var(--text-muted);
            text-decoration: none;
            font-size: 0.85rem;
            transition: color 0.2s;
        }
        
        .footer-links a:hover { color: var(--primary); }
        
        .icp-number {
            display: block;
            margin-top: 0.5rem;
            font-size: 0.8rem;
            color: var(--text-muted);
        }
        
        .footer-tagline {
            margin-top: 1rem;
            font-size: 0.8rem;
            color: var(--text-muted);
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
        }
        
        /* Toast 样式 */
        .toast-container { z-index: 9999; }
        
        .toast {
            border-radius: 12px !important;
            box-shadow: var(--shadow-lg) !important;
        }
        
        /* 动画 */
        @keyframes fadeInUp {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }
        
        /* 响应式设计 */
        @media (max-width: 992px) {
            .hero-section { height: 500px; }
            .hero-title { font-size: 2.3rem; }
            .nav-menu { display: none; }
        }
        
        @media (max-width: 768px) {
            .navbar { padding: 0.75rem 1rem; }
            .hero-section { height: 460px; }
            .hero-title { font-size: 2rem; }
            .hero-subtitle { font-size: 1.1rem; }
            .hero-btns { flex-direction: column; align-items: center; }
            .section { padding: 3rem 1.5rem; }
            .sidebar-cards { padding: 0 1rem; }
            .product-grid { grid-template-columns: 1fr; }
            .auth-buttons { gap: 0.3rem; }
            .auth-buttons .d-lg-inline { display: none !important; }
            .auth-buttons span { display: none !important; }
        }
        
        @media (max-width: 576px) {
            .hero-section { height: 420px; }
            .hero-title { font-size: 1.8rem; }
            .btn-primary-large, .btn-secondary-large {
                width: 100%;
                justify-content: center;
            }
            .footer-links { gap: 1rem; }
        }
    </style>
</head>
<body>
    <!-- 导航栏 -->
    <nav class="navbar">
        <div class="container d-flex justify-content-between align-items-center">
            <a href="/" class="nav-logo">
                <?php if (!empty($heroConfig['global_logo_path']) && file_exists($heroConfig['global_logo_path'])): ?>
                    <img src="<?php echo htmlspecialchars($heroConfig['global_logo_path']); ?>" alt="Logo">
                <?php else: ?>
                    <i class="fas fa-cloud"></i>
                <?php endif; ?>
                <span><?php echo htmlspecialchars($website_name); ?></span>
            </a>
            
            <!-- 导航菜单 -->
            <div class="nav-menu">
                <?php foreach ($navLinks as $nav): ?>
                    <a href="<?php echo htmlspecialchars($nav['url']); ?>"><?php echo htmlspecialchars($nav['label']); ?></a>
                <?php endforeach; ?>
                <a href="/privacy.php">隐私政策</a>
                <a href="/terms.php">服务条款</a>
            </div>
            
            <!-- 认证按钮 - 修复版 -->
            <div class="auth-buttons">
                <?php if ($is_logged_in && !empty($_SESSION['user_id'])): ?>
                    <!-- 用户头像 + 用户名 -->
                    <a href="profile.php" class="d-flex align-items-center text-decoration-none me-2" title="用户中心" style="color: var(--text);">
                        <img src="<?php echo htmlspecialchars($user_avatar); ?>" alt="头像" class="user-avatar"
                             onerror="this.src='data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 32 32%22><circle cx=%2216%22 cy=%2216%22 r=%2214%22 fill=%22%234361ee%22 opacity=%220.1%22/><text x=%2216%22 y=%2220%22 font-size=%2214%22 text-anchor=%22middle%22 fill=%22%234361ee%22><?php echo strtoupper(substr($user_username, 0, 1)); ?></text></svg>'">
                        <span class="ms-2 fw-medium d-none d-lg-inline"><?php echo htmlspecialchars($user_username); ?></span>
                    </a>
                    
                    <!-- 积分徽章 -->
                    <span class="user-badge d-none d-md-inline">
                        <i class="fas fa-coins me-1"></i><?php echo number_format($user_points); ?>
                    </span>
                    
                    <!-- 管理员面板（仅管理员可见） -->
                    <?php if ($is_admin): ?>
                        <a href="admin.php" class="btn-register btn-sm me-2" title="管理面板">
                            <i class="fas fa-cog me-1"></i><span class="d-none d-lg-inline">管理面板</span>
                        </a>
                    <?php endif; ?>
                    
                    <!-- 用户中心按钮 -->
                    <a href="profile.php" class="btn-login btn-sm me-2" title="用户中心">
                        <i class="fas fa-user me-1"></i><span class="d-none d-lg-inline">用户中心</span>
                    </a>
                    
                    <!-- 退出登录按钮 -->
                    <a href="logout.php" class="btn btn-outline-danger btn-sm rounded-pill px-3" title="退出登录" style="border-color: #ef4444; color: #ef4444 !important;">
                        <i class="fas fa-sign-out-alt me-1"></i><span class="d-none d-lg-inline">退出</span>
                    </a>
                <?php else: ?>
                    <!-- 未登录：显示登录/注册 -->
                    <a href="login.php" class="btn-login btn-sm">
                        <i class="fas fa-sign-in-alt me-1"></i><span class="d-none d-lg-inline">登录</span>
                    </a>
                    <a href="register.php" class="btn-register btn-sm">
                        <i class="fas fa-user-plus me-1"></i><span class="d-none d-lg-inline">注册</span>
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </nav>

    <!-- 英雄区域 -->
    <div class="hero-section">
        <?php if (!empty($heroConfig['video_path']) && file_exists($heroConfig['video_path'])): ?>
            <video class="hero-bg" autoplay muted loop playsinline>
                <source src="<?php echo htmlspecialchars($heroConfig['video_path']); ?>" type="video/mp4">
            </video>
        <?php elseif (!empty($heroConfig['image_path']) && file_exists($heroConfig['image_path'])): ?>
            <img src="<?php echo htmlspecialchars($heroConfig['image_path']); ?>" alt="背景" class="hero-bg">
        <?php endif; ?>
        <div class="hero-overlay"></div>
        <div class="hero-content">
            <h1 class="hero-title"><?php echo htmlspecialchars($heroConfig['title']); ?></h1>
            <p class="hero-subtitle"><?php echo htmlspecialchars($heroConfig['subtitle']); ?></p>
            <div class="hero-btns">
                <a href="<?php echo htmlspecialchars($heroConfig['button_link']); ?>" class="btn-primary-large">
                    <i class="fas fa-rocket"></i>
                    <?php echo htmlspecialchars($heroConfig['button_text']); ?>
                </a>
                <a href="#products" class="btn-secondary-large">
                    <i class="fas fa-boxes"></i>
                    浏览产品
                </a>
            </div>
        </div>
    </div>

    <!-- 优势区域 -->
    <div class="section" id="features">
        <div class="container">
            <h2 class="section-title">我们的优势</h2>
            <div class="row g-4">
                <div class="col-md-3 col-6">
                    <div class="feature-card">
                        <div class="feature-icon"><i class="fas fa-headset"></i></div>
                        <h4>极速响应</h4>
                        <p>7×24 小时客服支持，问题分钟级响应</p>
                    </div>
                </div>
                <div class="col-md-3 col-6">
                    <div class="feature-card">
                        <div class="feature-icon"><i class="fas fa-tag"></i></div>
                        <h4>价格透明</h4>
                        <p>无隐形消费，续费同价，新用户专享优惠</p>
                    </div>
                </div>
                <div class="col-md-3 col-6">
                    <div class="feature-card">
                        <div class="feature-icon"><i class="fas fa-shield-alt"></i></div>
                        <h4>安全保障</h4>
                        <p>BGP 高防网络，多层防护体系</p>
                    </div>
                </div>
                <div class="col-md-3 col-6">
                    <div class="feature-card">
                        <div class="feature-icon"><i class="fas fa-cogs"></i></div>
                        <h4>灵活管理</h4>
                        <p>在线控制台，一键扩容重置，简单高效</p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- 产品展示 -->
    <div class="section section-gray" id="products">
        <div class="container">
            <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
                <h2 class="section-title mb-0" style="margin: 0 !important; text-align: left;">热门云电脑产品</h2>
                <?php if ($is_logged_in): ?>
                    <span class="user-badge">
                        <i class="fas fa-coins me-1"></i>余额：<?php echo number_format($user_points); ?>
                    </span>
                <?php endif; ?>
            </div>
            <div class="product-grid">
                <?php if (empty($products)): ?>
                    <div class="col-12 text-center py-5 text-muted">
                        <i class="fas fa-inbox fa-2x mb-3 d-block"></i>
                        暂无可用产品，请联系管理员添加。
                    </div>
                <?php else: ?>
                    <?php foreach ($products as $product): ?>
                    <div class="product-card">
                        <div class="product-header">
                            <h5><?php echo htmlspecialchars($product['name']); ?></h5>
                        </div>
                        <div class="product-body">
                            <p><?php echo htmlspecialchars($product['description']); ?></p>
                            <div class="product-price">
                                <i class="fas fa-coins"></i><?php echo number_format($product['price_points']); ?> 积分
                                <span class="text-muted small ms-2">
                                    <i class="fas fa-calendar-day"></i><?php echo $product['duration_days']; ?>天
                                </span>
                            </div>
                            <?php if ($is_logged_in): ?>
                                <?php if ($user_points >= $product['price_points']): ?>
                                    <button class="btn btn-buy" onclick="purchaseProduct(<?php echo $product['id']; ?>, <?php echo $product['price_points']; ?>)">
                                        <i class="fas fa-shopping-cart"></i>立即购买
                                    </button>
                                <?php else: ?>
                                    <button class="btn btn-require-login" disabled>
                                        <i class="fas fa-times"></i>积分不足
                                    </button>
                                <?php endif; ?>
                            <?php else: ?>
                                <button class="btn btn-require-login" onclick="showLoginRequired()">
                                    <i class="fas fa-lock"></i>登录后购买
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- 快捷功能区 -->
    <div class="section" id="quick-actions">
        <div class="container">
            <h2 class="section-title">快捷功能</h2>
            <div class="row justify-content-center">
                <div class="col-lg-8">
                    <div class="sidebar-cards">
                        <!-- 签到 -->
                        <div class="sidebar-card">
                            <h5><i class="fas fa-calendar-check" style="color: var(--primary);"></i> 每日签到</h5>
                            <?php if ($is_logged_in): ?>
                                <?php if (!$hasSignedIn): ?>
                                    <div class="text-center">
                                        <div class="signin-points">+<?php echo $signInPoints; ?></div>
                                        <p class="text-muted small mb-3">今日签到可获得积分奖励</p>
                                        <?php if ($consecutiveDays >= (MAX_CONSECUTIVE_DAYS ?? 7) - 1): ?>
                                            <span class="badge bg-success mb-3">
                                                <i class="fas fa-fire me-1"></i>连签奖励触发
                                            </span>
                                        <?php endif; ?>
                                        <button class="signin-btn" onclick="doSignIn()" id="signinBtn">
                                            <i class="fas fa-fingerprint"></i> 立即签到
                                        </button>
                                    </div>
                                <?php else: ?>
                                    <div class="text-center signed-in">
                                        <i class="fas fa-check-circle"></i> 今日已签到
                                    </div>
                                    <p class="text-muted mt-3 small text-center">
                                        已连续签到 <strong><?php echo $consecutiveDays; ?></strong> 天
                                    </p>
                                    <?php if ($consecutiveDays >= (MAX_CONSECUTIVE_DAYS ?? 7)): ?>
                                        <div class="text-center mt-2">
                                            <span class="badge bg-warning text-dark">
                                                <i class="fas fa-trophy me-1"></i>签到达人！
                                            </span>
                                        </div>
                                    <?php endif; ?>
                                <?php endif; ?>
                            <?php else: ?>
                                <div class="text-center">
                                    <p class="text-muted mb-3">登录后即可领取每日福利</p>
                                    <button class="btn btn-primary w-100 rounded-pill" onclick="showLoginRequired()">
                                        <i class="fas fa-sign-in-alt me-1"></i>去登录
                                    </button>
                                </div>
                            <?php endif; ?>
                        </div>
                        
                        <!-- 兑换码 -->
                        <div class="sidebar-card">
                            <h5><i class="fas fa-percentage" style="color: var(--secondary);"></i> 兑换优惠码</h5>
                            <?php if ($is_logged_in): ?>
                                <form id="redeemForm" onsubmit="redeemCode(event)">
                                    <div class="input-group input-group-lg">
                                        <input type="text" class="form-control" id="discountCode" placeholder="输入优惠码" required>
                                        <button class="btn btn-primary" type="submit">
                                            <i class="fas fa-gift"></i> 兑换
                                        </button>
                                    </div>
                                </form>
                            <?php else: ?>
                                <div class="text-center">
                                    <p class="text-muted mb-3">登录后输入代码兑换积分</p>
                                    <button class="btn btn-primary w-100 rounded-pill" onclick="showLoginRequired()">
                                        <i class="fas fa-sign-in-alt me-1"></i>去登录
                                    </button>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- 公告 -->
                        <div class="sidebar-card">
                            <h5><i class="fas fa-bullhorn" style="color: #ef4444;"></i> 最新公告</h5>
                            <div style="max-height: 200px; overflow-y: auto;">
                                <?php if (empty($announcements)): ?>
                                    <div class="text-center text-muted p-3 small">
                                        <i class="fas fa-info-circle me-1"></i>暂无新公告
                                    </div>
                                <?php else: ?>
                                    <?php foreach ($announcements as $notice): ?>
                                        <div class="announcement-item">
                                            <div class="fw-bold"><?php echo htmlspecialchars($notice['title']); ?></div>
                                            <div class="text-muted small"><?php echo htmlspecialchars(mb_substr(strip_tags($notice['content']), 0, 50)); ?>...</div>
                                            <small class="text-muted d-block mt-1" style="font-size: 0.75rem;">
                                                <i class="fas fa-clock me-1"></i><?php echo date('Y-m-d H:i', strtotime($notice['created_at'])); ?>
                                            </small>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- 页脚 -->
    <footer>
        <div class="container">
            <div class="footer-links">
                <a href="/privacy.php">隐私政策</a>
                <a href="/terms.php">服务条款</a>
                <a href="#">联系我们</a>
            </div>
            <p>Copyright © 2020-<?php echo date('Y'); ?> <?php echo htmlspecialchars($website_name); ?>. All Rights Reserved.</p>
            <?php if (!empty($icpNumber)): ?>
                <span class="icp-number"><?php echo htmlspecialchars($icpNumber); ?></span>
            <?php endif; ?>
            <div class="footer-tagline">
                <i class="fas fa-check-circle" style="color: #22c55e;"></i>
                <span>安全 · 高速 · 稳定 · 值得信赖</span>
            </div>
        </div>
    </footer>

    <!-- Toast 容器 -->
    <div class="toast-container position-fixed bottom-0 end-0 p-3"></div>

    <!-- Scripts -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // 登录提示
        function showLoginRequired() {
            showToast('请先登录才能使用该功能', 'info');
        }

        // 签到逻辑
        function doSignIn() {
            const btn = document.getElementById('signinBtn');
            const originalText = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>签到中...';
            
            fetch('api/signin.php', { method: 'POST', headers: {'Content-Type': 'application/json'}})
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    showToast('签到成功！获得 ' + data.points + ' 积分', 'success');
                    setTimeout(() => location.reload(), 1000);
                } else {
                    showToast('签到失败：' + data.message, 'danger');
                    btn.disabled = false;
                    btn.innerHTML = originalText;
                }
            })
            .catch(err => {
                showToast('网络错误，请刷新重试', 'danger');
                btn.disabled = false;
                btn.innerHTML = originalText;
            });
        }

        // 购买逻辑
        function purchaseProduct(id, price) {
            if (!confirm('确认购买？将消耗 ' + price + ' 积分')) return;
            
            const btn = event.target.closest('button');
            const originalText = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>处理中...';
            
            fetch('api/purchase.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({product_id: id})
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    showToast('购买成功！', 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showToast('购买失败：' + data.message, 'danger');
                    btn.disabled = false;
                    btn.innerHTML = originalText;
                }
            })
            .catch(err => {
                showToast('请求出错', 'danger');
                btn.disabled = false;
                btn.innerHTML = originalText;
            });
        }

        // 兑换逻辑
        function redeemCode(e) {
            e.preventDefault();
            const code = document.getElementById('discountCode').value.trim();
            const btn = e.target.querySelector('button[type="submit"]');
            const originalText = btn.innerHTML;
            
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>兑换中...';
            
            fetch('api/redeem.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({code: code})
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    showToast('兑换成功！获得 ' + data.points + ' 积分', 'success');
                    document.getElementById('discountCode').value = '';
                    setTimeout(() => location.reload(), 1000);
                } else {
                    showToast('兑换失败：' + data.message, 'danger');
                    btn.disabled = false;
                    btn.innerHTML = originalText;
                }
            })
            .catch(err => {
                showToast('网络错误', 'danger');
                btn.disabled = false;
                btn.innerHTML = originalText;
            });
        }

        // Toast 封装
        function showToast(message, type) {
            if (type === void 0) { type = 'info'; }
            const container = document.querySelector('.toast-container');
            const id = 'toast-' + Date.now();
            const delay = type === 'info' ? 3000 : 3000;
            
            const bgClass = type === 'success' ? 'bg-success' : (type === 'danger' ? 'bg-danger' : 'bg-primary');
            const icon = type === 'success' ? 'fa-check-circle' : (type === 'danger' ? 'fa-exclamation-circle' : 'fa-info-circle');
            
            const html = '<div id="' + id + '" class="toast align-items-center text-white border-0 ' + bgClass + ' fade show" role="alert">' +
                '<div class="d-flex">' +
                '<div class="toast-body">' +
                '<i class="fas ' + icon + ' me-2"></i>' + message +
                '</div>' +
                '<button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>' +
                '</div>' +
                '</div>';
            
            container.insertAdjacentHTML('beforeend', html);
            setTimeout(function() {
                const toast = document.getElementById(id);
                if (toast) {
                    toast.classList.remove('show');
                    setTimeout(function() { toast.remove(); }, 300);
                }
            }, delay);
        }
    </script>
</body>
</html>