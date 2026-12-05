<?php
/**
 * 用户登录（邮箱 + 密码）
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\Auth;

if (Auth::check()) {
    redirect('account.php');
}

$redirect = safe_redirect(input('redirect'), 'account.php');
$error    = '';

if (is_post()) {
    require_csrf();

    $result = Auth::login(input('email'), (string) ($_POST['password'] ?? ''));
    if ($result['ok']) {
        flash('success', '欢迎回来');
        redirect($redirect);
    }
    $error = $result['message'];
}

$pageTitle = '登录';
require __DIR__ . '/partials/header.php';
?>

<div class="card" style="max-width:440px;margin:24px auto">
    <div class="card-header"><h2>登录账号</h2></div>
    <div class="card-body">
        <?php if ($error !== ''): ?>
            <div class="alert alert-error"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" action="<?= e(url('login.php')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="redirect" value="<?= e(input('redirect')) ?>">

            <div class="form-group">
                <label class="form-label" for="email">邮箱</label>
                <input class="form-control" type="email" id="email" name="email"
                       value="<?= e(input('email')) ?>" required autofocus autocomplete="email">
            </div>

            <div class="form-group">
                <label class="form-label" for="password">密码</label>
                <input class="form-control" type="password" id="password" name="password"
                       required autocomplete="current-password">
            </div>

            <button type="submit" class="btn btn-primary btn-lg btn-block">登录</button>
        </form>

        <div class="flex-between wrap mt-2">
            <a href="<?= e(url('register.php')) ?>">注册账号</a>
            <a href="<?= e(url('forgot.php')) ?>">忘记密码？</a>
        </div>
    </div>
</div>

<?php require __DIR__ . '/partials/footer.php'; ?>
