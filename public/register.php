<?php
/**
 * 注册账号（邮箱 + 邮件验证码 + 密码）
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

    $password = (string) ($_POST['password'] ?? '');
    $confirm  = (string) ($_POST['confirm_password'] ?? '');

    if ($password !== $confirm) {
        $error = '两次输入的密码不一致';
    } else {
        $result = Auth::register(input('email'), $password, input('code'));
        if ($result['ok']) {
            flash('success', '注册成功');
            redirect($redirect);
        }
        $error = $result['message'];
    }
}

$pageTitle = '注册账号';
require __DIR__ . '/partials/header.php';
?>

<div class="card" style="max-width:460px;margin:24px auto">
    <div class="card-header"><h2>注册账号</h2></div>
    <div class="card-body">
        <?php if ($error !== ''): ?>
            <div class="alert alert-error"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" action="<?= e(url('register.php')) ?>" id="registerForm">
            <?= csrf_field() ?>
            <input type="hidden" name="redirect" value="<?= e(input('redirect')) ?>">

            <div class="form-group">
                <label class="form-label" for="email">邮箱 <span class="req">*</span></label>
                <input class="form-control" type="email" id="email" name="email"
                       value="<?= e(input('email')) ?>" required autocomplete="email">
            </div>

            <div class="form-group">
                <label class="form-label" for="code">邮箱验证码 <span class="req">*</span></label>
                <div class="flex gap-1">
                    <input class="form-control" type="text" id="code" name="code"
                           maxlength="6" inputmode="numeric" placeholder="6 位数字" required>
                    <button class="btn btn-outline" type="button" id="sendCodeBtn" data-purpose="register">
                        获取验证码
                    </button>
                </div>
                <div class="form-hint" id="codeHint">验证码 10 分钟内有效。</div>
            </div>

            <div class="form-group">
                <label class="form-label" for="password">密码 <span class="req">*</span></label>
                <input class="form-control" type="password" id="password" name="password"
                       minlength="8" required autocomplete="new-password" placeholder="至少 8 位">
            </div>

            <div class="form-group">
                <label class="form-label" for="confirm_password">确认密码 <span class="req">*</span></label>
                <input class="form-control" type="password" id="confirm_password" name="confirm_password"
                       minlength="8" required autocomplete="new-password">
            </div>

            <button type="submit" class="btn btn-primary btn-lg btn-block">注册并登录</button>
        </form>

        <p class="text-center mt-2 mb-0">
            已有账号？<a href="<?= e(url('login.php')) ?>">直接登录</a>
        </p>
    </div>
</div>

<script>
    // 发送验证码（AJAX），成功后进入 60 秒倒计时
    (function () {
        var btn = document.getElementById('sendCodeBtn');
        var hint = document.getElementById('codeHint');
        var emailInput = document.getElementById('email');
        if (!btn) { return; }

        var token = window.IKM ? window.IKM.csrfToken : '';

        btn.addEventListener('click', function () {
            var email = (emailInput.value || '').trim();
            if (!email) {
                hint.textContent = '请先填写邮箱';
                hint.className = 'form-hint text-danger';
                emailInput.focus();
                return;
            }

            btn.disabled = true;
            var body = new URLSearchParams({
                email: email,
                purpose: btn.getAttribute('data-purpose') || 'register',
                csrf_token: token
            });

            fetch('<?= e(url('api/send_code.php')) ?>', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                    'X-CSRF-Token': token
                },
                body: body.toString(),
                credentials: 'same-origin'
            })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    hint.textContent = res.message || '';
                    hint.className = res.ok ? 'form-hint text-success' : 'form-hint text-danger';

                    if (!res.ok) {
                        btn.disabled = false;
                        return;
                    }

                    // 开发模式下自动填入验证码，方便本地联调
                    if (res.dev_code) {
                        document.getElementById('code').value = res.dev_code;
                    }

                    var left = 60;
                    btn.textContent = left + ' 秒后重发';
                    var timer = setInterval(function () {
                        left--;
                        if (left <= 0) {
                            clearInterval(timer);
                            btn.disabled = false;
                            btn.textContent = '获取验证码';
                        } else {
                            btn.textContent = left + ' 秒后重发';
                        }
                    }, 1000);
                })
                .catch(function () {
                    hint.textContent = '网络异常，请稍后重试';
                    hint.className = 'form-hint text-danger';
                    btn.disabled = false;
                });
        });
    })();
</script>

<?php require __DIR__ . '/partials/footer.php'; ?>
