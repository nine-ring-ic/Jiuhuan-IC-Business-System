<?php
/**
 * 九环互联业务系统 - 安装向导 (分层智能版)
 * 严格兼容：PHP 7.4.x | MySQL 5.7.x
 */

session_start();

$active_step = 1; // 默认第一步：欢迎页

// === 0. 页面加载时的已安装检测 (基于本地 config.php) ===
if (file_exists('config.php')) {
    include 'config.php';
    if (defined('DB_HOST') && defined('DB_NAME')) {
        try {
            $test_pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME, DB_USER, DB_PASS);
            $tables = $test_pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
            if (in_array('users', $tables)) {
                $active_step = 0; // 标记为已安装
            }
        } catch (Exception $e) {}
    }
}

// === AJAX 路由处理 ===
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    
    // 1. 环境检测
    if (isset($_POST['action']) && $_POST['action'] === 'check_env') {
        $results = [];
        $php_ok = version_compare(PHP_VERSION, '7.4.0', '>=') && version_compare(PHP_VERSION, '8.0.0', '<');
        $results[] = ['name' => 'PHP 版本 (7.4.x)', 'status' => $php_ok ? 1 : 0];
        
        $exts = ['pdo', 'pdo_mysql', 'mbstring', 'openssl', 'json', 'curl', 'fileinfo'];
        $pass = true;
        foreach ($exts as $ext) {
            $loaded = extension_loaded($ext);
            $results[] = ['name' => "PHP 扩展: $ext", 'status' => $loaded ? 1 : 0];
            if (!$loaded) $pass = false;
        }
        
        $dirs = [__DIR__, __DIR__.'/runtime', __DIR__.'/logs', __DIR__.'/public/uploads'];
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            $writable = is_writable($dir);
            $label = str_replace(__DIR__, '根目录', $dir);
            $results[] = ['name' => "目录权限: $label", 'status' => $writable ? 1 : 0];
            if (!$writable) $pass = false;
        }
        echo json_encode(['code' => $pass ? 1 : 0, 'list' => $results]);
        exit();
    }

    // 2. 数据库预检测 (检查是否已有数据)
    if (isset($_POST['action']) && $_POST['action'] === 'check_db') {
        try {
            $pdo = new PDO("mysql:host=".$_POST['db_host'].";charset=utf8mb4", $_POST['db_user'], $_POST['db_pass']);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec("USE `".$_POST['db_name']."`");
            $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
            
            // 检查核心表是否存在
            $has_data = in_array('users', $tables);
            echo json_encode(['code' => $has_data ? 2 : 1, 'msg' => $has_data ? '数据库已有数据' : '数据库为空，可以安装']);
        } catch (Exception $e) {
            echo json_encode(['code' => 0, 'msg' => '数据库连接失败: ' . $e->getMessage()]);
        }
        exit();
    }

    // 3. 执行安装
    if (isset($_POST['action']) && $_POST['action'] === 'install') {
        $db_host = trim($_POST['db_host']);
        $db_name = trim($_POST['db_name']);
        $db_user = trim($_POST['db_user']);
        $db_pass = $_POST['db_pass'];
        $admin_user = trim($_POST['admin_user']);
        $admin_email = trim($_POST['admin_email']);
        $admin_pass = $_POST['admin_pass'];
        $force_install = isset($_POST['force_install']) && $_POST['force_install'] == '1';
        
        try {
            $pdo = new PDO("mysql:host=$db_host;charset=utf8mb4", $db_user, $db_pass);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `$db_name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo->exec("USE `$db_name`");
            
            // 如果用户选择强制覆盖，先清空旧表
            if ($force_install) {
                $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($tables as $table) {
                    $pdo->exec("DROP TABLE IF EXISTS `$table`");
                }
            }
            
            // 执行 SQL 脚本
            if (file_exists(__DIR__ . '/install.sql')) {
                $sql = file_get_contents(__DIR__ . '/install.sql');
                $sql = preg_replace('/--.*$/m', '', $sql);
                $sql = preg_replace('/\/\*.*?\*\//s', '', $sql);
                foreach (explode(';', $sql) as $q) {
                    $q = trim($q);
                    if ($q) $pdo->exec($q);
                }
            } else {
                throw new Exception("找不到 install.sql 文件");
            }
            
            // 初始化管理员
            $hash = password_hash($admin_pass, PASSWORD_DEFAULT, ['cost'=>12]);
            $stmt = $pdo->prepare("INSERT INTO users (username, email, password, points, is_admin, created_at) VALUES (?, ?, ?, 10000, 1, NOW())");
            $stmt->execute([$admin_user, $admin_email, $hash]);
            
            // 生成 config.php
            $cfg = "<?php\n";
            $cfg .= "define('WEBSITE_NAME', '九环互联业务系统');\n";
            $cfg .= "define('APP_PATH', __DIR__ . '/application/');\n";
            $cfg .= "define('RUNTIME_PATH', __DIR__ . '/runtime/');\n";
            $cfg .= "define('SIGN_IN_POINTS', 10);\ndefine('MAX_CONSECUTIVE_DAYS', 7);\ndefine('CONSECUTIVE_BONUS', 5);\n";
            $cfg .= "if (session_status() === PHP_SESSION_NONE) { session_start(); }\n";
            $cfg .= "define('DB_HOST', '".addslashes($db_host)."');\n";
            $cfg .= "define('DB_NAME', '".addslashes($db_name)."');\n";
            $cfg .= "define('DB_USER', '".addslashes($db_user)."');\n";
            $cfg .= "define('DB_PASS', '".addslashes($db_pass)."');\n";
            $cfg .= "define('DB_CHARSET', 'utf8mb4');\n";
            $cfg .= "define('SYSTEM_VERSION', '2.0.0');\n";
            $cfg .= "define('ACCESS_ALLOWED', true);\n";
            $cfg .= "function getDB() { static \$p=null; if(!\$p){ \$p=new PDO('mysql:host='.DB_HOST.';dbname='.DB_NAME,DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]); } return \$p; }\n";
            $cfg .= "function verifyPassword(\$p,\$h){return password_verify(\$p,\$h);}\n";
            $cfg .= "error_reporting(0); date_default_timezone_set('Asia/Shanghai');\n?>";
            
            file_put_contents(__DIR__ . '/config.php', $cfg);
            @chmod(__DIR__ . '/config.php', 0444);
            
            echo json_encode(['code' => 1, 'msg' => '安装成功', 'data' => [
                'admin_url' => 'admin.php',
                'user' => $admin_user,
                'pass' => $admin_pass
            ]]);
        } catch (Exception $e) {
            echo json_encode(['code' => 0, 'msg' => $e->getMessage()]);
        }
        exit();
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>九环互联业务系统 - 安装程序</title>
    <style>
        body {
            margin: 0; padding: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background: url('logo/installbeijin.png') no-repeat center center fixed;
            background-size: cover;
            height: 100vh;
            display: flex; align-items: center; justify-content: center;
            overflow: hidden;
        }
        body::before {
            content: ''; position: absolute; top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0, 0, 0, 0.15); z-index: -1;
        }
        .install-container {
            width: 900px; height: 600px; display: flex; border-radius: 12px; overflow: hidden;
            box-shadow: 0 20px 50px rgba(0,0,0,0.3);
            background: rgba(255, 255, 255, 0.85);
            backdrop-filter: blur(20px); -webkit-backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.5);
        }
        .sidebar {
            width: 240px; background: rgba(248, 250, 252, 0.5);
            border-right: 1px solid rgba(0,0,0,0.05); padding: 30px 0; display: flex; flex-direction: column;
        }
        .menu-item {
            padding: 15px 30px; display: flex; align-items: center; color: #666;
            cursor: default; transition: all 0.3s; font-size: 14px; font-weight: 500;
        }
        .menu-item.active {
            background: #fff; color: #0052d9; border-left: 4px solid #0052d9;
            font-weight: 600; box-shadow: 0 2px 8px rgba(0,0,0,0.05);
        }
        .menu-icon {
            width: 20px; height: 20px; margin-right: 10px; background: #ddd;
            border-radius: 50%; display: flex; align-items: center; justify-content: center;
            font-size: 10px; color: #fff;
        }
        .menu-item.active .menu-icon { background: #0052d9; }
        
        .content-area { flex: 1; padding: 40px; overflow-y: auto; position: relative; }
        .top-logo { position: absolute; top: 20px; right: 30px; height: 40px; opacity: 0.9; }
        .page-title { font-size: 24px; font-weight: 600; color: #333; margin-bottom: 30px; margin-top: 10px; }
        
        .form-group { margin-bottom: 20px; }
        .form-label { display: block; margin-bottom: 8px; color: #555; font-size: 14px; }
        .form-input {
            width: 100%; padding: 10px 12px; border: 1px solid #dcdcdc; border-radius: 6px;
            font-size: 14px; transition: border 0.2s; box-sizing: border-box; background: rgba(255,255,255,0.9);
        }
        .form-input:focus { border-color: #0052d9; outline: none; box-shadow: 0 0 0 2px rgba(0,82,217,0.1); }
        
        .btn {
            padding: 10px 24px; border-radius: 6px; border: none; cursor: pointer;
            font-size: 14px; transition: all 0.2s;
        }
        .btn-primary { background: #0052d9; color: white; }
        .btn-primary:hover { background: #003cab; }
        .btn-default { background: #fff; border: 1px solid #dcdcdc; color: #666; margin-right: 10px; }
        .btn-default:hover { color: #0052d9; border-color: #0052d9; }
        .btn-danger { background: #e34d59; color: white; }
        .btn-danger:hover { background: #c43c48; }
        
        .check-list { list-style: none; padding: 0; }
        .check-item { display: flex; justify-content: space-between; padding: 12px 0; border-bottom: 1px solid #eee; }
        .status-ok { color: #00a870; }
        .status-fail { color: #e34d59; }
        
        .step-panel { display: none; animation: fadeIn 0.4s ease; }
        .step-panel.active { display: block; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }
        
        .warning-box {
            background: #fffce6; border: 1px solid #ffe58f; padding: 15px; border-radius: 6px;
            color: #876800; margin-bottom: 20px; display: flex; align-items: center;
        }

        /* 覆盖确认弹窗样式 */
        .modal-overlay {
            display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(0, 0, 0, 0.5); backdrop-filter: blur(4px);
            z-index: 9999; align-items: center; justify-content: center;
        }
        .modal-overlay.show { display: flex; }
        .modal-box {
            background: #fff; border-radius: 12px; padding: 30px; width: 420px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.3); text-align: center;
            animation: modalIn 0.3s ease;
        }
        @keyframes modalIn { from { opacity: 0; transform: scale(0.9); } to { opacity: 1; transform: scale(1); } }
        .modal-icon { font-size: 48px; color: #e34d59; margin-bottom: 15px; }
        .modal-title { font-size: 18px; font-weight: 600; color: #333; margin-bottom: 10px; }
        .modal-desc { font-size: 14px; color: #666; line-height: 1.6; margin-bottom: 25px; }
        .modal-btns { display: flex; gap: 12px; justify-content: center; }
    </style>
</head>
<body>

<div class="install-container">
    <div class="sidebar">
        <div class="menu-item" id="menu-1"><span class="menu-icon">1</span> 欢迎使用</div>
        <div class="menu-item" id="menu-2"><span class="menu-icon">2</span> 环境检测</div>
        <div class="menu-item" id="menu-3"><span class="menu-icon">3</span> 配置与安装</div>
        <div class="menu-item" id="menu-4"><span class="menu-icon">4</span> 安装完成</div>
    </div>

    <div class="content-area">
        <img src="logo/logo.png" alt="Logo" class="top-logo" onerror="this.style.display='none'">

        <!-- 步骤 0: 已安装 -->
        <div class="step-panel" id="step-0">
            <div class="page-title">系统已安装</div>
            <div class="warning-box">
                <span style="margin-right:8px; font-size:20px;">⚠️</span>
                检测到系统已完成安装，无需重复操作。
            </div>
            <button class="btn btn-primary" onclick="window.location.href='index.php'">进入系统首页</button>
        </div>

        <!-- 步骤 1: 欢迎页 -->
        <div class="step-panel active" id="step-1">
            <div class="page-title">欢迎安装九环互联业务系统</div>
            <p style="color:#666; line-height: 1.8;">
                感谢您选择本系统。在安装之前，请确保您已准备好以下信息：<br>
                1. 数据库地址 (通常为 localhost 或 127.0.0.1)<br>
                2. 数据库名称、用户名及密码<br>
                3. 管理员账号及邮箱信息
            </p>
            <div style="margin-top: 40px;">
                <button class="btn btn-primary" onclick="goToStep(2)">立刻开始</button>
            </div>
        </div>

        <!-- 步骤 2: 环境检测 -->
        <div class="step-panel" id="step-2">
            <div class="page-title">运行环境检测</div>
            <ul class="check-list" id="env-list">
                <li style="text-align:center; padding:20px; color:#999;">请点击下方按钮开始检测</li>
            </ul>
            <div style="margin-top: 30px; text-align: right;">
                <button class="btn btn-default" onclick="goToStep(1)">上一步</button>
                <button class="btn btn-primary" id="btn-check-env" onclick="runEnvCheck()">开始检测</button>
                <button class="btn btn-primary" id="btn-next-config" style="display:none;" onclick="goToStep(3)">下一步</button>
            </div>
        </div>

        <!-- 步骤 3: 配置安装 -->
        <div class="step-panel" id="step-3">
            <div class="page-title">系统配置</div>
            <form id="install-form" onsubmit="return false;">
                <div style="display:flex; gap:30px;">
                    <div style="flex:1;">
                        <h4 style="border-bottom:1px solid #eee; padding-bottom:10px; margin-bottom:15px; color:#333;">数据库信息</h4>
                        <div class="form-group">
                            <label class="form-label">数据库地址</label>
                            <input type="text" class="form-input" name="db_host" value="localhost" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">数据库名称</label>
                            <input type="text" class="form-input" name="db_name" placeholder="例如: jiuhuan_db" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">数据库用户名</label>
                            <input type="text" class="form-input" name="db_user" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">数据库密码</label>
                            <input type="password" class="form-input" name="db_pass">
                        </div>
                    </div>
                    <div style="flex:1;">
                        <h4 style="border-bottom:1px solid #eee; padding-bottom:10px; margin-bottom:15px; color:#333;">管理员信息</h4>
                        <div class="form-group">
                            <label class="form-label">管理员账号</label>
                            <input type="text" class="form-input" name="admin_user" value="admin" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">管理员邮箱</label>
                            <input type="email" class="form-input" name="admin_email" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">登录密码 (至少8位)</label>
                            <input type="password" class="form-input" name="admin_pass" minlength="8" required>
                        </div>
                    </div>
                </div>
                
                <div id="install-error" style="color:#e34d59; margin-top:10px; display:none; font-size:14px;"></div>

                <div style="margin-top: 30px; text-align: right;">
                    <button class="btn btn-default" onclick="goToStep(2)">上一步</button>
                    <button class="btn btn-primary" id="btn-submit-install" onclick="checkDbAndInstall()">立即安装</button>
                </div>
            </form>
        </div>

        <!-- 步骤 4: 安装完成 -->
        <div class="step-panel" id="step-4">
            <div class="page-title">🎉 安装成功</div>
            <div style="text-align: center; padding: 30px 0;">
                <div style="font-size: 60px; color: #00a870; margin-bottom: 20px;">✔</div>
                <h3>系统已成功部署！</h3>
                <p style="color:#666; margin-bottom: 30px;">正在为您跳转到感谢页面...</p>
                
                <div style="background:#f5f5f5; padding:20px; border-radius:8px; display:inline-block; text-align:left; min-width:320px; border: 1px solid #e0e0e0;">
                    <p style="margin: 8px 0;"><strong>后台地址：</strong> admin.php</p>
                    <p style="margin: 8px 0;"><strong>管理员账号：</strong> <span id="final-user" style="color:#0052d9;"></span></p>
                    <p style="margin: 8px 0;"><strong>管理员密码：</strong> <span id="final-pass" style="color:#0052d9;"></span></p>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- 覆盖确认弹窗 -->
<div class="modal-overlay" id="db-warning-modal">
    <div class="modal-box">
        <div class="modal-icon">⚠️</div>
        <div class="modal-title">检测到数据库中已有数据</div>
        <div class="modal-desc">
            该数据库中已存在系统表。<br>
            继续安装将 <strong style="color:#e34d59;">清空并覆盖</strong> 现有所有数据，此操作不可逆。<br>
            请确认是否继续？
        </div>
        <div class="modal-btns">
            <button class="btn btn-default" onclick="closeModal()">取消，返回修改</button>
            <button class="btn btn-danger" onclick="doInstall(true)">确认覆盖并安装</button>
        </div>
    </div>
</div>

<script>
    let currentStep = 1;
    let pendingFormData = null; // 暂存待提交的表单数据

    function goToStep(step) {
        document.querySelectorAll('.step-panel').forEach(el => el.classList.remove('active'));
        document.querySelectorAll('.menu-item').forEach(el => el.classList.remove('active'));
        document.getElementById('step-' + step).classList.add('active');
        document.getElementById('menu-' + step).classList.add('active');
        if(step === 0) document.querySelectorAll('.menu-item').forEach(el => el.classList.remove('active'));
        currentStep = step;
    }

    goToStep(<?php echo $active_step; ?>);

    function runEnvCheck() {
        const btn = document.getElementById('btn-check-env');
        const list = document.getElementById('env-list');
        btn.innerText = '检测中...';
        btn.disabled = true;

        const formData = new FormData();
        formData.append('action', 'check_env');

        fetch('', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(data => {
            btn.style.display = 'none';
            document.getElementById('btn-next-config').style.display = 'inline-block';
            
            let html = '';
            let allPass = true;
            data.list.forEach(item => {
                if(item.status === 0) allPass = false;
                const icon = item.status === 1 ? '<span class="status-ok">✔ 通过</span>' : '<span class="status-fail">✖ 失败</span>';
                html += `<li class="check-item"><span>${item.name}</span>${icon}</li>`;
            });
            
            if (!allPass) {
                html += `<li style="color:#e34d59; padding:15px 0; font-weight:600;">⚠️ 存在不满足项，请修复后重新检测</li>`;
                btn.style.display = 'inline-block';
                btn.innerText = '重新检测';
                btn.disabled = false;
                document.getElementById('btn-next-config').style.display = 'none';
            }
            list.innerHTML = html;
        })
        .catch(err => {
            list.innerHTML = '<li class="status-fail">检测请求失败，请检查网络或 PHP 配置</li>';
            btn.innerText = '重新检测';
            btn.disabled = false;
        });
    }

    // 1. 先检查数据库
    function checkDbAndInstall() {
        const form = document.getElementById('install-form');
        if (!form.checkValidity()) {
            form.reportValidity();
            return;
        }

        const btn = document.getElementById('btn-submit-install');
        const errorDiv = document.getElementById('install-error');
        errorDiv.style.display = 'none';
        
        btn.innerText = '连接检测中...';
        btn.disabled = true;

        const formData = new FormData(form);
        formData.append('action', 'check_db');
        pendingFormData = formData; // 保存起来供后续使用

        fetch('', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(data => {
            if (data.code === 0) {
                errorDiv.innerText = data.msg;
                errorDiv.style.display = 'block';
                btn.innerText = '立即安装';
                btn.disabled = false;
            } else if (data.code === 2) {
                // 已有数据，弹出确认框
                document.getElementById('db-warning-modal').classList.add('show');
                btn.innerText = '立即安装';
                btn.disabled = false;
            } else {
                // 数据库为空，直接安装
                doInstall(false);
            }
        })
        .catch(err => {
            errorDiv.innerText = '网络请求失败，请重试';
            errorDiv.style.display = 'block';
            btn.innerText = '立即安装';
            btn.disabled = false;
        });
    }

    // 关闭弹窗
    function closeModal() {
        document.getElementById('db-warning-modal').classList.remove('show');
    }

    // 2. 执行安装
    function doInstall(force) {
        const btn = document.getElementById('btn-submit-install');
        const errorDiv = document.getElementById('install-error');
        
        btn.innerText = '安装中 (请勿关闭或刷新)...';
        btn.disabled = true;
        closeModal();
        errorDiv.style.display = 'none';
        
        // 重新构建 FormData 确保数据最新
        const formData = new FormData(document.getElementById('install-form'));
        formData.append('action', 'install');
        if (force) {
            formData.append('force_install', '1');
        }

        fetch('', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(data => {
            if (data.code === 1) {
                goToStep(4);
                document.getElementById('final-user').innerText = data.data.user;
                document.getElementById('final-pass').innerText = data.data.pass;
                
                // 需求：安装成功发送提示语并且跳转至指定链接(新标签页)
                setTimeout(() => {
                    window.open('https://jiuhuanicyewu.mysxl.cn/thanks', '_blank');
                }, 2500);
            } else {
                errorDiv.innerText = '安装失败: ' + data.msg;
                errorDiv.style.display = 'block';
                btn.innerText = '重试安装';
                btn.disabled = false;
            }
        })
        .catch(err => {
            errorDiv.innerText = '网络错误，请检查控制台';
            errorDiv.style.display = 'block';
            btn.innerText = '重试安装';
            btn.disabled = false;
        });
    }
</script>

</body>
</html>
