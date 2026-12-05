<?php
/**
 * 管理员登录
 * ------------------------------------------------------------
 * 安全措施：CSRF 校验、密码哈希比对、Session ID 重生、失败次数限制
 */
declare(strict_types=1);

require_once __DIR__ . '/_init.php';

if (current_admin()) {
    redirect('admin/index.php');
}

$error = '';

if (is_post()) {
    require_csrf();

    $username = input('username');
    $password = (string) ($_POST['password'] ?? '');

    // 失败限制：5 分钟内最多 5 次
    $attempts = $_SESSION['login_attempts'] ?? ['count' => 0, 'first' => 0];
    $locked   = $attempts['count'] >= 5 && (time() - (int) $attempts['first']) < 300;

    if ($locked) {
        $error = '登录失败次数过多，请 5 分钟后再试';
    } else {
        $stmt = db()->prepare('SELECT * FROM admins WHERE username = ?');
        $stmt->execute([$username]);
        $admin = $stmt->fetch();

        if ($admin && password_verify($password, $admin['password_hash'])) {
            // 登录成功：重置失败计数并重生成 Session ID，防止会话固定攻击
            unset($_SESSION['login_attempts']);
            session_regenerate_id(true);
            $_SESSION['admin_id'] = (int) $admin['id'];

            db()->prepare('UPDATE admins SET last_login_at = ? WHERE id = ?')
                ->execute([now(), (int) $admin['id']]);

            redirect('admin/index.php');
        }

        // 记录失败
        if ($attempts['count'] === 0 || (time() - (int) $attempts['first']) >= 300) {
            $attempts = ['count' => 0, 'first' => time()];
        }
        $attempts['count']++;
        $_SESSION['login_attempts'] = $attempts;

        $error = '用户名或密码错误';
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>登录 - <?= e(setting('site_name', 'IKMPayShop')) ?> 后台</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/style.css')) ?>">
    <link rel="stylesheet" href="<?= e(url('admin/assets/admin.css')) ?>">
</head>
<body>
<div class="login-wrap">
    <div class="login-card">
        <span class="brand-mark">IKM</span>
        <h1>管理后台</h1>
        <p class="text-muted"><?= e(setting('site_name', 'IKMPayShop')) ?></p>

        <?php if ($error !== ''): ?>
            <div class="alert alert-error"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" action="<?= e(url('admin/login.php')) ?>">
            <?= csrf_field() ?>
            <div class="form-group">
                <label class="form-label" for="username">用户名</label>
                <input class="form-control" type="text" id="username" name="username"
                       value="<?= e(input('username')) ?>" required autofocus autocomplete="username">
            </div>

            <div class="form-group">
                <label class="form-label" for="password">密码</label>
                <input class="form-control" type="password" id="password" name="password"
                       required autocomplete="current-password">
            </div>

            <button type="submit" class="btn btn-primary btn-lg btn-block">登录</button>
        </form>

        <p class="form-hint text-center mt-2 mb-0">
            首次使用默认账号 admin / admin123，登录后请立即修改密码。
        </p>
    </div>
</div>
</body>
</html>
