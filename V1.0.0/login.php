<?php
session_start();
require_once 'config.php';
require_once 'auth.php';

$website_name = defined('WEBSITE_NAME') ? WEBSITE_NAME : '润知云业务系统';

// === 1. 检查是否已登录 ===
if (isset($_SESSION['user_id'])) {
    // 已登录，返回来源页面或首页
    $redirect_url = isset($_GET['redirect']) ? $_GET['redirect'] : (isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : 'index.php');
    // 安全验证：只允许内部跳转
    if (strpos($redirect_url, $_SERVER['HTTP_HOST']) !== false || strpos($redirect_url, '/') === 0) {
        header('Location: ' . $redirect_url);
    } else {
        header('Location: index.php');
    }
    exit();
}

// === 2. 获取页脚备案号 ===
$icpNumber = '';
try {
    $db = getDB();
    $stmt = $db->prepare("SELECT setting_value FROM settings WHERE setting_key = 'icp_number'");
    $stmt->execute();
    $icpNumber = $stmt->fetchColumn() ?: '';
} catch (Exception $e) {
    $icpNumber = '';
}

// === 3. 验证码生成函数 ===
function generateCaptcha() {
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ'; // 排除易混淆字符
    $code = '';
    for ($i = 0; $i < 4; $i++) {
        $code .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $code;
}

// === 4. 创建验证码图片 ===
function createCaptchaImage($code) {
    $width = 120;
    $height = 40;
    $image = imagecreatetruecolor($width, $height);
    
    // 背景色
    $bgColor = imagecolorallocate($image, 248, 250, 252);
    imagefill($image, 0, 0, $bgColor);
    
    // 添加干扰线
    for ($i = 0; $i < 5; $i++) {
        $lineColor = imagecolorallocate($image, random_int(100, 200), random_int(100, 200), random_int(100, 200));
        imageline($image, random_int(0, $width), random_int(0, $height), random_int(0, $width), random_int(0, $height), $lineColor);
    }
    
    // 添加验证码文字
    for ($i = 0; $i < strlen($code); $i++) {
        $charColor = imagecolorallocate($image, random_int(50, 150), random_int(50, 150), random_int(50, 150));
        $fontSize = 5;
        $x = ($i * 25) + 10;
        $y = random_int(5, 15);
        imagestring($image, $fontSize, $x, $y, $code[$i], $charColor);
    }
    
    // 添加干扰点
    for ($i = 0; $i < 100; $i++) {
        $pointColor = imagecolorallocate($image, random_int(150, 220), random_int(150, 220), random_int(150, 220));
        imagesetpixel($image, random_int(0, $width), random_int(0, $height), $pointColor);
    }
    
    // 输出图片
    header('Content-Type: image/png');
    imagepng($image);
    imagedestroy($image);
}

// === 5. 处理验证码请求 ===
if (isset($_GET['action']) && $_GET['action'] === 'captcha') {
    $captchaCode = generateCaptcha();
    $_SESSION['captcha_code'] = $captchaCode;
    $_SESSION['captcha_time'] = time();
    createCaptchaImage($captchaCode);
    exit();
}

// === 6. 处理登录提交 ===
$error = '';
$success = '';
$formState = 'normal';

if ($_POST) {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $captcha = trim($_POST['captcha'] ?? '');
    $remember = isset($_POST['remember']);
    $is_admin_login = isset($_POST['admin_login']);
    $redirect_url = $_POST['redirect_url'] ?? 'index.php';
    
    // 验证验证码
    if (empty($_SESSION['captcha_code']) || empty($captcha)) {
        $error = "请输入验证码";
        $formState = 'error';
    } elseif (time() - ($_SESSION['captcha_time'] ?? 0) > 300) {
        $error = "验证码已过期，请刷新";
        $formState = 'error';
        unset($_SESSION['captcha_code']);
    } elseif (strtoupper($captcha) !== strtoupper($_SESSION['captcha_code'])) {
        $error = "验证码错误";
        $formState = 'error';
        unset($_SESSION['captcha_code']);
    } elseif (empty($email)) {
        $error = "请输入邮箱";
        $formState = 'error';
    } elseif (empty($password)) {
        $error = "请输入密码";
        $formState = 'error';
    } else {
        try {
            $db = getDB();
            $stmt = $db->prepare("SELECT id, password, is_admin FROM users WHERE email = ?");
            $stmt->execute([$email]);
            $user = $stmt->fetch();
            
            if ($user && verifyPassword($password, $user['password'])) {
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['is_admin'] = $user['is_admin'];
                $_SESSION['username'] = $user['username'];
                
                // 记住登录（30 天）
                if ($remember) {
                    setcookie('remember_email', $email, time() + 30*24*60*60, '/');
                    setcookie('remember_token', bin2hex(random_bytes(32)), time() + 30*24*60*60, '/');
                }
                
                // 更新最后登录时间
                $stmt = $db->prepare("UPDATE users SET last_login = NOW() WHERE id = ?");
                $stmt->execute([$user['id']]);
                
                // 记录登录日志
                $stmt = $db->prepare("INSERT INTO login_logs (user_id, ip_address, user_agent, login_time) VALUES (?, ?, ?, NOW())");
                $stmt->execute([$user['id'], $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT'] ?? '']);
                
                // 清除验证码
                unset($_SESSION['captcha_code']);
                unset($_SESSION['captcha_time']);
                
                if ($is_admin_login && !$user['is_admin']) {
                    $error = "该账户不是管理员账户";
                    $formState = 'error';
                    session_destroy();
                } else {
                    $formState = 'success';
                    // 优先使用提交的重定向 URL，否则使用 referer 或首页
                    $final_redirect = !empty($redirect_url) && strpos($redirect_url, $_SERVER['HTTP_HOST']) !== false ? $redirect_url : 'index.php';
                    header('Location: ' . $final_redirect);
                    exit();
                }
            } else {
                $error = "邮箱或密码错误";
                $formState = 'error';
            }
        } catch (Exception $e) {
            $error = "登录失败，请稍后重试";
            $formState = 'error';
            error_log('Login Error: ' . $e->getMessage());
        }
    }
}

// 预填充记住的邮箱
$rememberedEmail = $_COOKIE['remember_email'] ?? '';
// 获取来源页面
$currentRedirect = isset($_GET['redirect']) ? $_GET['redirect'] : (isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : 'index.php');
?>

<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($website_name); ?> - 用户登录</title>
    <meta name="description" content="登录 <?php echo htmlspecialchars($website_name); ?> 账户，管理您的云服务">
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
            --shadow: 0 1px 3px rgba(0,0,0,0.1);
            --shadow-lg: 0 10px 40px rgba(67,97,238,0.15);
            --radius: 12px;
            --robot-primary: #6366f1;
            --robot-secondary: #8b5cf6;
            --robot-accent: #22d3ee;
            --robot-dark: #1e293b;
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
        
        /* 顶部栏 */
        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 1rem 2rem;
            background: var(--white);
            border-bottom: 1px solid var(--border);
        }
        
        .logo {
            font-weight: 700;
            font-size: 1.25rem;
            color: var(--primary);
            text-decoration: none;
        }
        
        .back-link {
            color: var(--text-muted);
            text-decoration: none;
            font-size: 0.875rem;
            transition: color 0.2s;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        
        .back-link:hover { color: var(--primary); }
        
        /* 主内容区 */
        .main-container {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 2rem 1rem;
            gap: 3rem;
        }
        
        /* 机器人插图区域 */
        .illustration-panel {
            flex: 1;
            max-width: 400px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            position: relative;
        }
        
        .robot-wrapper {
            position: relative;
            width: 280px;
            height: 320px;
            transition: transform 0.3s ease;
        }
        
        /* 机器人造型 */
        .robot-antenna {
            position: absolute;
            width: 4px;
            height: 30px;
            background: var(--robot-dark);
            top: -25px;
            left: 50%;
            transform: translateX(-50%);
            border-radius: 2px;
            z-index: 10;
        }
        
        .robot-antenna::after {
            content: '';
            position: absolute;
            width: 12px;
            height: 12px;
            background: var(--robot-accent);
            border-radius: 50%;
            top: -8px;
            left: 50%;
            transform: translateX(-50%);
            box-shadow: 0 0 10px var(--robot-accent);
            animation: blink 2s ease-in-out infinite;
        }
        
        @keyframes blink {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.5; }
        }
        
        .robot-head {
            position: absolute;
            width: 160px;
            height: 140px;
            background: linear-gradient(145deg, #e2e8f0, #cbd5e1);
            border: 3px solid var(--robot-dark);
            border-radius: 20px;
            top: 10px;
            left: 50%;
            transform: translateX(-50%);
            z-index: 5;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
        }
        
        .robot-visor {
            width: 130px;
            height: 60px;
            background: linear-gradient(180deg, #1e293b, #334155);
            border-radius: 12px;
            margin-bottom: 15px;
            position: relative;
            overflow: hidden;
            border: 2px solid var(--robot-dark);
        }
        
        .robot-eyes {
            display: flex;
            justify-content: center;
            gap: 25px;
            padding-top: 15px;
        }
        
        .robot-eye {
            width: 30px;
            height: 30px;
            background: var(--white);
            border-radius: 50%;
            position: relative;
            border: 2px solid var(--robot-dark);
            overflow: hidden;
        }
        
        .robot-pupil {
            width: 16px;
            height: 16px;
            background: var(--robot-primary);
            border-radius: 50%;
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            transition: transform 0.1s ease;
            box-shadow: 0 0 8px var(--robot-primary);
        }
        
        .robot-eye-glow {
            position: absolute;
            width: 8px;
            height: 8px;
            background: rgba(255,255,255,0.8);
            border-radius: 50%;
            top: 25%;
            left: 25%;
        }
        
        .robot-mouth {
            width: 50px;
            height: 8px;
            background: var(--robot-dark);
            border-radius: 4px;
            margin-top: 5px;
            transition: all 0.3s ease;
        }
        
        .robot-mouth.error {
            width: 40px;
            transform: rotate(180deg);
            background: #ef4444;
        }
        
        .robot-mouth.success {
            width: 60px;
            height: 12px;
            background: #22c55e;
            border-radius: 0 0 8px 8px;
        }
        
        .robot-neck {
            width: 40px;
            height: 20px;
            background: linear-gradient(145deg, #cbd5e1, #94a3b8);
            border: 3px solid var(--robot-dark);
            border-top: none;
            border-radius: 0 0 8px 8px;
            position: absolute;
            bottom: -20px;
            left: 50%;
            transform: translateX(-50%);
            z-index: 4;
        }
        
        .robot-body {
            position: absolute;
            width: 140px;
            height: 100px;
            background: linear-gradient(145deg, var(--robot-primary), var(--robot-secondary));
            border: 3px solid var(--robot-dark);
            border-radius: 16px 16px 8px 8px;
            bottom: -110px;
            left: 50%;
            transform: translateX(-50%);
            z-index: 3;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        
        .robot-chest-light {
            width: 40px;
            height: 40px;
            background: var(--robot-accent);
            border-radius: 50%;
            border: 3px solid var(--robot-dark);
            box-shadow: 0 0 15px var(--robot-accent);
            animation: pulse 2s ease-in-out infinite;
        }
        
        @keyframes pulse {
            0%, 100% { opacity: 1; transform: scale(1); }
            50% { opacity: 0.8; transform: scale(0.95); }
        }
        
        .robot-arm {
            position: absolute;
            width: 24px;
            height: 70px;
            background: linear-gradient(145deg, #e2e8f0, #cbd5e1);
            border: 3px solid var(--robot-dark);
            border-radius: 12px;
            bottom: -90px;
            z-index: 2;
            transition: transform 0.3s ease;
        }
        
        .robot-arm.left {
            left: 10px;
            transform: rotate(10deg);
        }
        
        .robot-arm.right {
            right: 10px;
            transform: rotate(-10deg);
        }
        
        .robot-arm.waving {
            animation: robot-wave 1s ease-in-out infinite;
            transform-origin: top center;
        }
        
        @keyframes robot-wave {
            0%, 100% { transform: rotate(-10deg); }
            50% { transform: rotate(-50deg); }
        }
        
        .robot-hand {
            position: absolute;
            width: 30px;
            height: 20px;
            background: linear-gradient(145deg, #cbd5e1, #94a3b8);
            border: 3px solid var(--robot-dark);
            border-radius: 10px 10px 15px 15px;
            bottom: -18px;
            left: 50%;
            transform: translateX(-50%);
        }
        
        .robot-base {
            position: absolute;
            width: 100px;
            height: 30px;
            background: var(--robot-dark);
            border-radius: 8px 8px 4px 4px;
            bottom: -145px;
            left: 50%;
            transform: translateX(-50%);
            z-index: 1;
        }
        
        .robot-base::before,
        .robot-base::after {
            content: '';
            position: absolute;
            width: 20px;
            height: 12px;
            background: var(--robot-accent);
            border-radius: 50%;
            bottom: -6px;
            border: 2px solid var(--robot-dark);
        }
        
        .robot-base::before { left: 15px; }
        .robot-base::after { right: 15px; }
        
        /* 表情气泡 */
        .speech-bubble {
            position: absolute;
            background: var(--white);
            border: 2px solid var(--border);
            border-radius: 12px;
            padding: 0.75rem 1rem;
            font-size: 0.85rem;
            color: var(--text);
            box-shadow: var(--shadow);
            max-width: 200px;
            text-align: center;
            opacity: 0;
            transform: translateY(10px);
            transition: all 0.3s ease;
            z-index: 20;
            top: -60px;
            left: 50%;
            transform: translateX(-50%) translateY(10px);
        }
        
        .speech-bubble.show {
            opacity: 1;
            transform: translateX(-50%) translateY(0);
        }
        
        .speech-bubble::after {
            content: '';
            position: absolute;
            bottom: -8px;
            left: 50%;
            transform: translateX(-50%);
            border: 8px solid transparent;
            border-top-color: var(--white);
        }
        
        .speech-bubble.error {
            border-color: #ef4444;
            color: #dc2626;
        }
        
        .speech-bubble.success {
            border-color: #22c55e;
            color: #16a34a;
        }
        
        /* 登录表单区域 */
        .login-card {
            width: 100%;
            max-width: 400px;
            background: var(--white);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            padding: 2rem;
            border: 1px solid var(--border);
        }
        
        .form-title {
            text-align: center;
            margin-bottom: 1.5rem;
        }
        
        .form-title-main {
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--text);
            margin-bottom: 0.25rem;
        }
        
        .form-title-sub {
            color: var(--text-muted);
            font-size: 0.9rem;
        }
        
        .register-link {
            display: block;
            text-align: center;
            margin-top: 0.5rem;
            font-size: 0.875rem;
            color: var(--text-muted);
        }
        
        .register-link a {
            color: var(--primary);
            text-decoration: none;
            font-weight: 600;
        }
        
        .register-link a:hover { text-decoration: underline; }
        
        .form-group { margin-bottom: 1rem; }
        
        .form-label {
            display: block;
            font-weight: 500;
            margin-bottom: 0.375rem;
            color: var(--text);
            font-size: 0.875rem;
        }
        
        .form-control {
            width: 100%;
            padding: 0.625rem 0.875rem;
            border: 1px solid var(--border);
            border-radius: 8px;
            font-size: 0.9rem;
            transition: border-color 0.2s;
            background: var(--white);
        }
        
        .form-control:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(67, 97, 238, 0.1);
        }
        
        .form-control.is-invalid {
            border-color: #ef4444;
        }
        
        /* 验证码样式 */
        .captcha-group {
            display: flex;
            gap: 10px;
            align-items: center;
        }
        
        .captcha-input {
            flex: 1;
        }
        
        .captcha-image {
            width: 120px;
            height: 40px;
            border: 1px solid var(--border);
            border-radius: 8px;
            cursor: pointer;
            transition: opacity 0.2s;
        }
        
        .captcha-image:hover {
            opacity: 0.8;
        }
        
        .captcha-refresh {
            width: 40px;
            height: 40px;
            padding: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            background: var(--bg);
            border: 1px solid var(--border);
            border-radius: 8px;
            cursor: pointer;
            transition: all 0.2s;
        }
        
        .captcha-refresh:hover {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
        }
        
        .btn-login {
            width: 100%;
            padding: 0.75rem;
            background: var(--gradient);
            color: white;
            border: none;
            border-radius: 8px;
            font-weight: 600;
            font-size: 0.9rem;
            cursor: pointer;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            margin-top: 0.5rem;
        }
        
        .btn-login:hover {
            transform: translateY(-1px);
            box-shadow: var(--shadow-lg);
        }
        
        .btn-login:active { transform: translateY(0); }
        
        .additional-links {
            display: flex;
            justify-content: space-between;
            margin-top: 1rem;
            padding-top: 1rem;
            border-top: 1px solid var(--border);
            font-size: 0.85rem;
        }
        
        .additional-links a {
            color: var(--primary);
            text-decoration: none;
            font-weight: 500;
        }
        
        .additional-links a:hover { text-decoration: underline; }
        
        .alert-custom {
            border-radius: 8px;
            padding: 0.75rem;
            margin-bottom: 1rem;
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 0.85rem;
            border: none;
        }
        
        .alert-danger {
            background: #fef2f2;
            color: #dc2626;
            border-left: 3px solid #ef4444;
        }
        
        .alert-success {
            background: #f0fdf4;
            color: #16a34a;
            border-left: 3px solid #22c55e;
        }
        
        /* 页脚 */
        .footer {
            background: var(--white);
            border-top: 1px solid var(--border);
            padding: 1rem 2rem;
            text-align: center;
            font-size: 0.8rem;
            color: var(--text-muted);
        }
        
        .footer a {
            color: var(--text-muted);
            text-decoration: none;
            margin: 0 0.5rem;
            transition: color 0.2s;
        }
        
        .footer a:hover { color: var(--primary); }
        
        .icp-number {
            display: block;
            margin-top: 0.25rem;
            font-size: 0.75rem;
        }
        
        /* 响应式 */
        @media (max-width: 992px) {
            .main-container {
                flex-direction: column;
                gap: 2rem;
            }
            
            .illustration-panel {
                order: 2;
                max-width: 100%;
            }
            
            .login-card {
                order: 1;
                max-width: 100%;
            }
            
            .robot-wrapper {
                width: 220px;
                height: 260px;
            }
        }
        
        @media (max-width: 576px) {
            .header { padding: 0.75rem 1rem; }
            .logo { font-size: 1.1rem; }
            .main-container { padding: 1rem 0.5rem; }
            .login-card { padding: 1.5rem; }
            .form-title-main { font-size: 1.3rem; }
            .additional-links { flex-direction: column; gap: 0.5rem; text-align: center; }
            .robot-wrapper { width: 180px; height: 220px; }
            .captcha-group { flex-direction: column; }
            .captcha-image { width: 100%; }
        }
    </style>
</head>
<body>
    <!-- 顶部栏 -->
    <header class="header">
        <a href="index.php" class="logo"><?php echo htmlspecialchars($website_name); ?></a>
        <a href="index.php" class="back-link">
            <i class="fas fa-arrow-left"></i>
            回到首页
        </a>
    </header>

    <!-- 主内容区 -->
    <main class="main-container">
        <!-- 左侧：动态机器人插图 -->
        <div class="illustration-panel">
            <div class="robot-wrapper" id="robotWrapper">
                <!-- 天线 -->
                <div class="robot-antenna"></div>
                
                <!-- 头部 -->
                <div class="robot-head">
                    <div class="robot-visor"></div>
                    <div class="robot-eyes">
                        <div class="robot-eye">
                            <div class="robot-pupil" id="pupilLeft">
                                <div class="robot-eye-glow"></div>
                            </div>
                        </div>
                        <div class="robot-eye">
                            <div class="robot-pupil" id="pupilRight">
                                <div class="robot-eye-glow"></div>
                            </div>
                        </div>
                    </div>
                    <div class="robot-mouth" id="robotMouth"></div>
                </div>
                
                <!-- 颈部 -->
                <div class="robot-neck"></div>
                
                <!-- 身体 -->
                <div class="robot-body">
                    <div class="robot-chest-light"></div>
                </div>
                
                <!-- 手臂 -->
                <div class="robot-arm left" id="armLeft">
                    <div class="robot-hand"></div>
                </div>
                <div class="robot-arm right" id="armRight">
                    <div class="robot-hand"></div>
                </div>
                
                <!-- 底座 -->
                <div class="robot-base"></div>
                
                <!-- 表情气泡 -->
                <div class="speech-bubble" id="speechBubble">
                    <span id="bubbleText">系统就绪！🤖</span>
                </div>
            </div>
        </div>
        
        <!-- 右侧：登录表单 -->
        <div class="login-card">
            <div class="form-title">
                <h1 class="form-title-main">用户登录</h1>
                <p class="form-title-sub">请输入您的账户信息</p>
                <div class="register-link">
                    没有账户？<a href="register.php">立即注册</a>
                </div>
            </div>
            
            <?php if (!empty($error)): ?>
                <div class="alert alert-danger alert-custom">
                    <i class="fas fa-exclamation-circle"></i>
                    <div><?php echo htmlspecialchars($error); ?></div>
                </div>
            <?php endif; ?>
            
            <?php if (!empty($success)): ?>
                <div class="alert alert-success alert-custom">
                    <i class="fas fa-check-circle"></i>
                    <div><?php echo htmlspecialchars($success); ?></div>
                </div>
            <?php endif; ?>
            
            <form method="POST" id="loginForm">
                <!-- 隐藏的重定向 URL -->
                <input type="hidden" name="redirect_url" value="<?php echo htmlspecialchars($currentRedirect); ?>">
                
                <div class="form-group">
                    <label for="email" class="form-label">邮箱地址</label>
                    <input type="email" class="form-control" id="email" name="email" 
                           value="<?php echo htmlspecialchars($_POST['email'] ?? $rememberedEmail); ?>" 
                           placeholder="请输入您的邮箱" required 
                           autocomplete="email">
                </div>
                
                <div class="form-group">
                    <label for="password" class="form-label">登录密码</label>
                    <input type="password" class="form-control" id="password" name="password" 
                           placeholder="请输入您的密码" required 
                           autocomplete="current-password">
                </div>
                
                <!-- 验证码 -->
                <div class="form-group">
                    <label class="form-label">验证码</label>
                    <div class="captcha-group">
                        <input type="text" class="form-control captcha-input" id="captcha" name="captcha" 
                               placeholder="输入验证码" required maxlength="4" autocomplete="off">
                        <img src="?action=captcha&t=<?php echo time(); ?>" alt="验证码" class="captcha-image" id="captchaImage" onclick="refreshCaptcha()" title="点击刷新">
                        <button type="button" class="captcha-refresh" onclick="refreshCaptcha()" title="刷新验证码">
                            <i class="fas fa-sync-alt"></i>
                        </button>
                    </div>
                    <small class="text-muted" style="font-size: 0.75rem;">验证码 5 分钟后过期</small>
                </div>
                
                <div class="form-group">
                    <label class="remember-me" style="display: flex; align-items: center; gap: 6px; font-size: 0.85rem; color: var(--text-muted);">
                        <input type="checkbox" name="remember" value="1" <?php echo $rememberedEmail ? 'checked' : ''; ?>>
                        <span>记住我（30 天）</span>
                    </label>
                </div>
                
                <button type="submit" class="btn-login">
                    <i class="fas fa-sign-in-alt"></i>
                    立即登录
                </button>
            </form>
            
            <div class="additional-links">
                <a href="./admin">
                    <i class="fas fa-user-shield me-1"></i>
                    管理员登录
                </a>
    <a href="reset_password.php" class="forgot-link">Forgot password?</a>
            </div>
        </div>
    </main>

    <!-- 页脚 -->
    <footer class="footer">
        <div class="footer-links">
            <a href="terms.php">服务条款</a>
            <a href="privacy.php">隐私政策</a>
            <a href="#">联系我们</a>
        </div>
        <span>© 2020-<?php echo date('Y'); ?> <?php echo htmlspecialchars($website_name); ?>. All Rights Reserved.</span>
        <?php if (!empty($icpNumber)): ?>
            <div class="icp-number">
                <?php echo htmlspecialchars($icpNumber); ?>
            </div>
        <?php endif; ?>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // === 机器人交互逻辑 ===
        const robotWrapper = document.getElementById('robotWrapper');
        const pupilLeft = document.getElementById('pupilLeft');
        const pupilRight = document.getElementById('pupilRight');
        const robotMouth = document.getElementById('robotMouth');
        const speechBubble = document.getElementById('speechBubble');
        const bubbleText = document.getElementById('bubbleText');
        const armRight = document.getElementById('armRight');
        
        // 鼠标跟随 - 机器人眼睛移动
        document.addEventListener('mousemove', (e) => {
            if (!robotWrapper) return;
            
            const rect = robotWrapper.getBoundingClientRect();
            const centerX = rect.left + rect.width / 2;
            const centerY = rect.top + rect.height / 2;
            
            const deltaX = (e.clientX - centerX) / 25;
            const deltaY = (e.clientY - centerY) / 25;
            
            const maxMove = 8;
            const moveX = Math.max(-maxMove, Math.min(maxMove, deltaX));
            const moveY = Math.max(-maxMove, Math.min(maxMove, deltaY));
            
            pupilLeft.style.transform = `translate(calc(-50% + ${moveX}px), calc(-50% + ${moveY}px))`;
            pupilRight.style.transform = `translate(calc(-50% + ${moveX}px), calc(-50% + ${moveY}px))`;
            
            robotWrapper.style.transform = `translate(${deltaX/4}px, ${deltaY/4}px)`;
        });
        
        // 机器人状态反馈
        function updateRobotState(state, message) {
            robotMouth.classList.remove('error', 'success');
            speechBubble.classList.remove('show', 'error', 'success');
            armRight.classList.remove('waving');
            
            switch(state) {
                case 'normal':
                    bubbleText.textContent = message || '系统就绪！🤖';
                    speechBubble.classList.add('show');
                    armRight.classList.add('waving');
                    break;
                case 'error':
                    robotMouth.classList.add('error');
                    bubbleText.textContent = message || '验证失败，请重试~ ⚠️';
                    speechBubble.classList.add('show', 'error');
                    break;
                case 'success':
                    robotMouth.classList.add('success');
                    bubbleText.textContent = message || '验证通过！🎉';
                    speechBubble.classList.add('show', 'success');
                    break;
            }
            
            if (state !== 'normal') {
                setTimeout(() => {
                    speechBubble.classList.remove('show');
                    robotMouth.classList.remove('error', 'success');
                }, 3000);
            }
        }
        
        // 初始化
        setTimeout(() => {
            updateRobotState('normal');
        }, 800);
        
        // 刷新验证码
        function refreshCaptcha() {
            const captchaImage = document.getElementById('captchaImage');
            captchaImage.src = '?action=captcha&t=' + new Date().getTime();
            document.getElementById('captcha').value = '';
            document.getElementById('captcha').focus();
            updateRobotState('normal', '验证码已刷新~ 🔄');
        }
        
        // 表单输入反馈
        const emailInput = document.getElementById('email');
        const passwordInput = document.getElementById('password');
        const captchaInput = document.getElementById('captcha');
        
        [emailInput, passwordInput, captchaInput].forEach(input => {
            input?.addEventListener('focus', () => {
                updateRobotState('normal', '请输入信息~ ⌨️');
            });
            
            input?.addEventListener('blur', () => {
                if (input.value && input.validity.valid) {
                    updateRobotState('normal', '格式正确！✓');
                }
            });
            
            input?.addEventListener('invalid', () => {
                updateRobotState('error', '格式有误~ 🔧');
            });
        });
        
        // 表单提交
        document.getElementById('loginForm')?.addEventListener('submit', function(e) {
            const btn = this.querySelector('.btn-login');
            const originalText = btn.innerHTML;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> 登录中...';
            btn.disabled = true;
            
            updateRobotState('normal', '正在验证... 🔍');
            
            setTimeout(() => {
                if (!btn.disabled) {
                    btn.innerHTML = originalText;
                    btn.disabled = false;
                }
            }, 5000);
        });
        
        // PHP 传递的表单状态
        const phpFormState = '<?php echo $formState; ?>';
        const phpError = '<?php echo htmlspecialchars($error); ?>';
        
        if (phpFormState === 'error' && phpError) {
            const errorMsg = phpError.toLowerCase();
            let robotMsg = '验证失败~ ⚠️';
            if (errorMsg.includes('验证码')) robotMsg = '验证码错误~ 🔢';
            else if (errorMsg.includes('邮箱')) robotMsg = '邮箱格式不对~ 📧';
            else if (errorMsg.includes('密码')) robotMsg = '密码不正确~ 🔐';
            updateRobotState('error', robotMsg);
        } else if (phpFormState === 'success') {
            updateRobotState('success', '登录成功！跳转中... 🚀');
        }
        
        // 忘记密码
        function showForgotPassword() {
            updateRobotState('normal', '联系管理员找回~ 📩');
            alert('请联系管理员重置密码，或通过注册邮箱找回。');
        }
        
        // 输入框聚焦效果
        document.querySelectorAll('.form-control').forEach(input => {
            input.addEventListener('focus', function() {
                this.parentElement.classList.add('focused');
            });
            input.addEventListener('blur', function() {
                this.parentElement.classList.remove('focused');
            });
        });
    </script>
</body>
</html>