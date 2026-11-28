<?php
require_once 'config.php';
require_once 'includes/mailer.php';

$error = '';
$success = '';
$step = isset($_GET['token']) ? 'reset' : 'request';
$token = $_GET['token'] ?? '';

// === 步骤 1: 请求重置密码 ===
if ($step === 'request' && $_POST) {
    $email = trim($_POST['email'] ?? '');
    
    if (empty($email)) {
        $error = "请输入邮箱地址";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "邮箱格式不正确";
    } else {
        try {
            $db = getDB();
            $stmt = $db->prepare("SELECT id, username, email FROM users WHERE email = ?");
            $stmt->execute([$email]);
            $user = $stmt->fetch();
            
            if ($user) {
                // 生成重置令牌
                $resetToken = generateVerificationToken();
                $expiresAt = date('Y-m-d H:i:s', time() + PASSWORD_RESET_EXPIRE);
                
                // 保存令牌到数据库
                $stmt = $db->prepare("INSERT INTO password_resets (user_id, token, expires_at, created_at) VALUES (?, ?, ?, NOW())");
                $stmt->execute([$user['id'], $resetToken, $expiresAt]);
                
                // 发送重置邮件
                if (sendPasswordResetEmail($user['email'], $user['username'], $resetToken)) {
                    $success = "密码重置链接已发送到您的邮箱，请查收！";
                } else {
                    $error = "邮件发送失败，请稍后重试";
                }
            } else {
                // 为安全起见，不提示邮箱是否存在
                $success = "如果该邮箱已注册，您将收到密码重置邮件。";
            }
        } catch (Exception $e) {
            error_log("密码重置请求失败：" . $e->getMessage());
            $error = "系统错误，请稍后重试";
        }
    }
}

// === 步骤 2: 重置密码 ===
if ($step === 'reset' && $_POST) {
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';
    
    if (empty($token)) {
        $error = "无效的链接";
    } elseif (empty($password)) {
        $error = "请输入新密码";
    } elseif (strlen($password) < 6) {
        $error = "密码长度至少 6 位";
    } elseif ($password !== $confirm_password) {
        $error = "两次密码输入不一致";
    } else {
        try {
            $db = getDB();
            
            // 验证令牌
            $stmt = $db->prepare("
                SELECT pr.user_id, u.email, u.username 
                FROM password_resets pr 
                JOIN users u ON pr.user_id = u.id 
                WHERE pr.token = ? AND pr.expires_at > NOW() AND pr.used = 0
            ");
            $stmt->execute([$token]);
            $reset = $stmt->fetch();
            
            if ($reset) {
                // 更新密码
                $hashedPassword = hashPassword($password);
                $stmt = $db->prepare("UPDATE users SET password = ? WHERE id = ?");
                $stmt->execute([$hashedPassword, $reset['user_id']]);
                
                // 标记令牌已使用
                $stmt = $db->prepare("UPDATE password_resets SET used = 1, used_at = NOW() WHERE token = ?");
                $stmt->execute([$token]);
                
                $success = "密码重置成功！3 秒后跳转到登录页面...";
                header('refresh:3;url=login.php');
            } else {
                $error = "重置链接已过期或已使用";
            }
        } catch (Exception $e) {
            error_log("密码重置失败：" . $e->getMessage());
            $error = "系统错误，请稍后重试";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>密码重置 - <?php echo htmlspecialchars($website_name); ?></title>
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
        
        .topbar {
            background: var(--white);
            border-bottom: 1px solid var(--border);
            padding: 1rem 2rem;
        }
        
        .brand {
            font-weight: 700;
            font-size: 1.25rem;
            color: var(--primary);
            text-decoration: none;
        }
        
        .main {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 2rem 1rem;
        }
        
        .card {
            width: 100%;
            max-width: 450px;
            background: var(--white);
            border-radius: var(--radius);
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            padding: 2rem;
            border: 1px solid var(--border);
        }
        
        .card-header {
            text-align: center;
            margin-bottom: 1.5rem;
        }
        
        .card-title {
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--text);
            margin-bottom: 0.5rem;
        }
        
        .card-subtitle {
            color: var(--text-muted);
            font-size: 0.9rem;
        }
        
        .form-group { margin-bottom: 1rem; }
        
        .form-label {
            display: block;
            font-weight: 500;
            margin-bottom: 0.5rem;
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
        }
        
        .form-control:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(67, 97, 238, 0.1);
        }
        
        .btn-submit {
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
            margin-top: 1rem;
        }
        
        .btn-submit:hover {
            transform: translateY(-1px);
            box-shadow: 0 10px 40px rgba(67,97,238,0.15);
        }
        
        .alert {
            border-radius: 8px;
            padding: 1rem;
            margin-bottom: 1rem;
            display: flex;
            align-items: center;
            gap: 10px;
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
        
        .back-link {
            display: block;
            text-align: center;
            margin-top: 1.5rem;
            color: var(--primary);
            text-decoration: none;
            font-size: 0.9rem;
        }
        
        .back-link:hover { text-decoration: underline; }
    </style>
</head>
<body>
    <header class="topbar">
        <a href="index.php" class="brand"><?php echo htmlspecialchars($website_name); ?></a>
    </header>

    <main class="main">
        <div class="card">
            <div class="card-header">
                <h1 class="card-title">
                    <?php echo $step === 'request' ? '🔐 密码重置' : '✏️ 设置新密码'; ?>
                </h1>
                <p class="card-subtitle">
                    <?php echo $step === 'request' ? '输入您的邮箱地址' : '请输入新密码'; ?>
                </p>
            </div>
            
            <?php if (!empty($error)): ?>
                <div class="alert alert-danger">
                    <i class="fas fa-exclamation-circle"></i>
                    <div><?php echo htmlspecialchars($error); ?></div>
                </div>
            <?php endif; ?>
            
            <?php if (!empty($success)): ?>
                <div class="alert alert-success">
                    <i class="fas fa-check-circle"></i>
                    <div><?php echo htmlspecialchars($success); ?></div>
                </div>
            <?php endif; ?>
            
            <?php if ($step === 'request'): ?>
                <!-- 步骤 1: 请求重置 -->
                <form method="POST">
                    <div class="form-group">
                        <label class="form-label">邮箱地址</label>
                        <input type="email" class="form-control" name="email" 
                               placeholder="请输入注册邮箱" required 
                               value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>">
                    </div>
                    
                    <button type="submit" class="btn-submit">
                        <i class="fas fa-paper-plane me-1"></i>发送重置链接
                    </button>
                </form>
            <?php else: ?>
                <!-- 步骤 2: 重置密码 -->
                <form method="POST">
                    <div class="form-group">
                        <label class="form-label">新密码</label>
                        <input type="password" class="form-control" name="password" 
                               placeholder="至少 6 位字符" required minlength="6">
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">确认密码</label>
                        <input type="password" class="form-control" name="confirm_password" 
                               placeholder="再次输入密码" required>
                    </div>
                    
                    <button type="submit" class="btn-submit">
                        <i class="fas fa-key me-1"></i>重置密码
                    </button>
                </form>
            <?php endif; ?>
            
            <a href="login.php" class="back-link">
                <i class="fas fa-arrow-left me-1"></i>返回登录
            </a>
        </div>
    </main>
</body>
</html>