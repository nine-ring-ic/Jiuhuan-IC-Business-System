<?php
require_once 'config.php';

$website_name = defined('WEBSITE_NAME') ? WEBSITE_NAME : '润知云业务系统';

// 获取页脚备案号
$icpNumber = '';
try {
    $db = getDB();
    $stmt = $db->prepare("SELECT setting_value FROM settings WHERE setting_key = 'icp_number'");
    $stmt->execute();
    $icpNumber = $stmt->fetchColumn() ?: '';
} catch (Exception $e) {
    $icpNumber = '';
}

$error = '';
$success = '';
$formState = 'normal';

if ($_POST) {
    $username = trim($_POST['username'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';
    
    // 输入验证
    if (empty($username)) {
        $error = "请输入用户名";
        $formState = 'error';
    } elseif (empty($email)) {
        $error = "请输入邮箱";
        $formState = 'error';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "邮箱格式不正确";
        $formState = 'error';
    } elseif (empty($password)) {
        $error = "请输入密码";
        $formState = 'error';
    } elseif ($password !== $confirm_password) {
        $error = "两次密码输入不一致";
        $formState = 'error';
    } elseif (strlen($password) < 6) {
        $error = "密码长度至少 6 位";
        $formState = 'error';
    } elseif (strlen($username) < 3) {
        $error = "用户名至少 3 个字符";
        $formState = 'error';
    } elseif (strlen($username) > 20) {
        $error = "用户名不能超过 20 个字符";
        $formState = 'error';
    } else {
        try {
            $db = getDB();
            
            // 检查用户名或邮箱是否已存在
            $stmt = $db->prepare("SELECT id FROM users WHERE username = ? OR email = ?");
            $stmt->execute([$username, $email]);
            
            if ($stmt->fetch()) {
                $error = "用户名或邮箱已被使用";
                $formState = 'error';
            } else {
                // 创建用户
                $hashedPassword = hashPassword($password);
                $stmt = $db->prepare("INSERT INTO users (username, email, password, points, created_at) VALUES (?, ?, ?, 100, NOW())");
                
                if ($stmt->execute([$username, $email, $hashedPassword])) {
                    $success = "注册成功！正在跳转到登录页面...";
                    $formState = 'success';
                    header('refresh:2;url=login.php');
                } else {
                    $error = "注册失败，请稍后重试";
                    $formState = 'error';
                }
            }
        } catch (Exception $e) {
            $error = "注册失败，请稍后重试";
            $formState = 'error';
            error_log('Register Error: ' . $e->getMessage());
        }
    }
}
?>

<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>注册 - <?php echo htmlspecialchars($website_name); ?></title>
    <meta name="description" content="注册 <?php echo htmlspecialchars($website_name); ?> 账户">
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
        
        /* 注册表单区域 */
        .register-card {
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
        
        .login-link {
            display: block;
            text-align: center;
            margin-top: 0.5rem;
            font-size: 0.875rem;
            color: var(--text-muted);
        }
        
        .login-link a {
            color: var(--primary);
            text-decoration: none;
            font-weight: 600;
        }
        
        .login-link a:hover { text-decoration: underline; }
        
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
        
        .invalid-feedback {
            display: block;
            color: #dc2626;
            font-size: 0.75rem;
            margin-top: 0.25rem;
        }
        
        /* 密码强度 */
        .password-strength {
            margin-top: 0.5rem;
            font-size: 0.75rem;
            color: var(--text-muted);
        }
        
        .password-strength .strength-bar {
            height: 4px;
            background: var(--border);
            border-radius: 2px;
            margin-top: 0.25rem;
            overflow: hidden;
        }
        
        .password-strength .strength-fill {
            height: 100%;
            width: 0%;
            transition: all 0.3s;
        }
        
        .strength-weak { background: #ef4444; }
        .strength-medium { background: #f59e0b; }
        .strength-strong { background: #22c55e; }
        
        /* 条款同意 */
        .terms-check {
            display: flex;
            align-items: flex-start;
            gap: 6px;
            margin: 0.75rem 0 1.25rem;
            font-size: 0.85rem;
            color: var(--text-muted);
        }
        
        .terms-check input {
            width: 14px;
            height: 14px;
            cursor: pointer;
            accent-color: var(--primary);
            margin-top: 2px;
        }
        
        .terms-check a {
            color: var(--primary);
            text-decoration: none;
        }
        
        .terms-check a:hover { text-decoration: underline; }
        
        .btn-register {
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
        
        .btn-register:hover {
            transform: translateY(-1px);
            box-shadow: var(--shadow-lg);
        }
        
        .btn-register:active { transform: translateY(0); }
        
        .divider {
            display: flex;
            align-items: center;
            margin: 1.25rem 0;
            color: var(--text-muted);
            font-size: 0.8rem;
        }
        
        .divider::before,
        .divider::after {
            content: '';
            flex: 1;
            height: 1px;
            background: var(--border);
        }
        
        .divider span { padding: 0 0.75rem; }
        
        .btn-social {
            width: 100%;
            padding: 0.625rem;
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            font-weight: 500;
            color: var(--text);
            cursor: pointer;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            text-decoration: none;
            font-size: 0.9rem;
        }
        
        .btn-social:hover {
            border-color: var(--primary);
            background: var(--bg);
        }
        
        .btn-social.google { color: #ea4335; }
        .btn-social.google i { color: #ea4335; font-size: 1.1rem; }
        
        .login-prompt {
            text-align: center;
            margin-top: 1.25rem;
            padding-top: 1.25rem;
            border-top: 1px solid var(--border);
            font-size: 0.875rem;
            color: var(--text-muted);
        }
        
        .login-prompt a {
            color: var(--primary);
            text-decoration: none;
            font-weight: 600;
        }
        
        .login-prompt a:hover { text-decoration: underline; }
        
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
            
            .register-card {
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
            .register-card { padding: 1.5rem; }
            .form-title-main { font-size: 1.3rem; }
            .login-prompt { flex-direction: column; gap: 0.5rem; text-align: center; }
            .robot-wrapper { width: 180px; height: 220px; }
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
                    <span id="bubbleText">欢迎注册！🤖</span>
                </div>
            </div>
        </div>
        
        <!-- 右侧：注册表单 -->
        <div class="register-card">
            <div class="form-title">
                <h1 class="form-title-main">创建账户</h1>
                <p class="form-title-sub">开始您的 30 天免费试用</p>
                <div class="login-link">
                    已有账户？<a href="login.php">立即登录</a>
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
            
            <form method="POST" id="registerForm">
                <div class="form-group">
                    <label for="username" class="form-label">用户名</label>
                    <input type="text" class="form-control" id="username" name="username" 
                           value="<?php echo htmlspecialchars($_POST['username'] ?? ''); ?>" 
                           placeholder="3-20 个字符" required 
                           minlength="3" maxlength="20" autocomplete="username">
                </div>
                
                <div class="form-group">
                    <label for="email" class="form-label">邮箱地址</label>
                    <input type="email" class="form-control" id="email" name="email" 
                           value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>" 
                           placeholder="请输入有效邮箱" required autocomplete="email">
                </div>
                
                <div class="form-group">
                    <label for="password" class="form-label">登录密码</label>
                    <input type="password" class="form-control" id="password" name="password" 
                           placeholder="至少 6 位字符" required 
                           minlength="6" autocomplete="new-password">
                    <div class="password-strength">
                        <div class="strength-bar">
                            <div class="strength-fill" id="strengthFill"></div>
                        </div>
                        <span id="strengthText">密码强度</span>
                    </div>
                </div>
                
                <div class="form-group">
                    <label for="confirm_password" class="form-label">确认密码</label>
                    <input type="password" class="form-control" id="confirm_password" name="confirm_password" 
                           placeholder="请再次输入密码" required autocomplete="new-password">
                </div>
                
                <div class="terms-check">
                    <input type="checkbox" id="terms" name="terms" value="1" required>
                    <label for="terms">
                        我同意 <a href="terms.php">服务条款</a> 和 <a href="privacy.php">隐私政策</a>
                    </label>
                </div>
                
                <button type="submit" class="btn-register">
                    <i class="fas fa-user-plus"></i>
                    立即注册
                </button>
            </form>
            
            <div class="divider">
                <span>or</span>
            </div>
            
            <a href="#" class="btn-social google" onclick="showSocialLogin('Google'); return false;">
                <i class="fab fa-google"></i>
                使用 Google 注册
            </a>
            
            <div class="login-prompt">
                已有账户？
                <a href="login.php">立即登录</a>
            </div>
        </div>
    </main>

    <!-- 页脚 -->
    <footer class="footer">
        <div class="footer-links">
            <a href="privacy.php">隐私政策</a>
            <a href="terms.php">服务条款</a>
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
                    bubbleText.textContent = message || '欢迎注册！🤖';
                    speechBubble.classList.add('show');
                    armRight.classList.add('waving');
                    break;
                case 'error':
                    robotMouth.classList.add('error');
                    bubbleText.textContent = message || '请检查输入~ ⚠️';
                    speechBubble.classList.add('show', 'error');
                    break;
                case 'success':
                    robotMouth.classList.add('success');
                    bubbleText.textContent = message || '注册成功！🎉';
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
        
        // 密码强度检测
        const passwordInput = document.getElementById('password');
        const strengthFill = document.getElementById('strengthFill');
        const strengthText = document.getElementById('strengthText');
        
        passwordInput?.addEventListener('input', function() {
            const password = this.value;
            let strength = 0;
            
            if (password.length >= 6) strength++;
            if (password.length >= 10) strength++;
            if (/[a-z]/.test(password) && /[A-Z]/.test(password)) strength++;
            if (/\d/.test(password)) strength++;
            if (/[^a-zA-Z0-9]/.test(password)) strength++;
            
            const percentages = [0, 20, 40, 60, 80, 100];
            const labels = ['太弱', '弱', '中等', '强', '很强'];
            const classes = ['', 'strength-weak', 'strength-weak', 'strength-medium', 'strength-strong', 'strength-strong'];
            
            strengthFill.style.width = percentages[strength] + '%';
            strengthFill.className = 'strength-fill ' + classes[strength];
            strengthText.textContent = labels[strength] || '密码强度';
            
            // 实时反馈给机器人
            if (strength >= 4) {
                updateRobotState('normal', '密码很安全！🔐');
            } else if (strength >= 2) {
                updateRobotState('normal', '还可以更强~ 💪');
            }
        });
        
        // 密码匹配验证
        const confirmPasswordInput = document.getElementById('confirm_password');
        confirmPasswordInput?.addEventListener('input', function() {
            if (this.value && passwordInput.value !== this.value) {
                this.classList.add('is-invalid');
                if (!this.nextElementSibling || !this.nextElementSibling.classList.contains('invalid-feedback')) {
                    const feedback = document.createElement('div');
                    feedback.className = 'invalid-feedback';
                    feedback.textContent = '两次密码不一致';
                    this.parentNode.appendChild(feedback);
                }
                updateRobotState('error', '密码不匹配~ 🔐');
            } else if (this.value) {
                this.classList.remove('is-invalid');
                const feedback = this.nextElementSibling;
                if (feedback && feedback.classList.contains('invalid-feedback')) {
                    feedback.remove();
                }
                updateRobotState('normal', '密码匹配！✓');
            }
        });
        
        // 表单输入反馈
        const usernameInput = document.getElementById('username');
        const emailInput = document.getElementById('email');
        
        [usernameInput, emailInput, passwordInput, confirmPasswordInput].forEach(input => {
            input?.addEventListener('focus', () => {
                updateRobotState('normal', '慢慢填写~ ✍️');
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
        document.getElementById('registerForm')?.addEventListener('submit', function(e) {
            if (passwordInput.value !== confirmPasswordInput.value) {
                e.preventDefault();
                confirmPasswordInput.classList.add('is-invalid');
                updateRobotState('error', '密码不匹配~ 🔐');
                return;
            }
            
            const btn = this.querySelector('.btn-register');
            const originalText = btn.innerHTML;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> 注册中...';
            btn.disabled = true;
            
            updateRobotState('normal', '正在创建账户... 🔄');
            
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
        const phpSuccess = '<?php echo htmlspecialchars($success); ?>';
        
        if (phpFormState === 'error' && phpError) {
            const errorMsg = phpError.toLowerCase();
            let robotMsg = '注册失败~ ⚠️';
            if (errorMsg.includes('用户名')) robotMsg = '用户名不可用~ 👤';
            else if (errorMsg.includes('邮箱')) robotMsg = '邮箱格式不对~ 📧';
            else if (errorMsg.includes('密码')) robotMsg = '密码要求未满足~ 🔐';
            updateRobotState('error', robotMsg);
        } else if (phpFormState === 'success') {
            updateRobotState('success', '注册成功！跳转中... 🚀');
        }
        
        // 第三方登录提示
        function showSocialLogin(provider) {
            updateRobotState('normal', '即将支持~ ⏳');
            alert(`${provider} 注册即将上线，请先使用邮箱注册。`);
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