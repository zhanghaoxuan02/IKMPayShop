<?php
/**
 * 系统设置：站点信息、易支付参数、订单超时、模拟支付开关，以及管理员密码修改
 */
declare(strict_types=1);

require_once __DIR__ . '/_init.php';

$admin = require_admin();

$pdo = db();

/* ============================================================
 * 1. 表单提交处理
 * ============================================================ */
if (is_post()) {
    require_csrf();
    $action = input('action');

    if ($action === 'save_settings') {
        $textFields = [
            'site_name'     => input('site_name'),
            'site_subtitle' => input('site_subtitle'),
            'announcement'  => input('announcement'),
            'contact_info'  => input('contact_info'),
            'epay_url'      => input('epay_url'),
            'epay_pid'      => input('epay_pid'),
            'epay_key'      => input('epay_key'),
            // 邮件设置
            'smtp_host'      => input('smtp_host'),
            'smtp_port'      => input('smtp_port', '465'),
            'smtp_secure'    => input('smtp_secure', 'ssl'),
            'smtp_user'      => input('smtp_user'),
            'mail_from'      => input('mail_from'),
            'mail_from_name' => input('mail_from_name'),
        ];

        // SMTP 密码：留空表示不修改（避免页面回显明文密码被误覆盖）
        $smtpPass = (string) ($_POST['smtp_pass'] ?? '');
        if ($smtpPass !== '') {
            $textFields['smtp_pass'] = $smtpPass;
        }

        foreach ($textFields as $key => $value) {
            set_setting($key, $value);
        }

        // 订单超时：限制在 1-1440 分钟
        $expire = max(1, min(1440, int_input('order_expire_minutes', 15)));
        set_setting('order_expire_minutes', (string) $expire);

        // 模拟支付开关
        set_setting('sandbox_pay', input('sandbox_pay') === '1' ? '1' : '0');

        flash('success', '设置已保存');
        redirect('admin/settings.php');
    }

    if ($action === 'test_mail') {
        $to = input('test_mail_to');
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            flash('error', '请输入正确的收件邮箱');
        } else {
            $result = \App\Services\Mailer::send(
                $to,
                '【' . setting('site_name', 'IKMPayShop') . '】邮件发送测试',
                '<p>这是一封测试邮件，说明您的 SMTP 配置可以正常发信。</p>'
            );
            flash($result['ok'] ? 'success' : 'error', $result['message']);
        }
        redirect('admin/settings.php');
    }

    if ($action === 'change_password') {
        $current = (string) ($_POST['current_password'] ?? '');
        $new     = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');

        $stmt = $pdo->prepare('SELECT password_hash FROM admins WHERE id = ?');
        $stmt->execute([(int) $admin['id']]);
        $hash = (string) $stmt->fetchColumn();

        if (!password_verify($current, $hash)) {
            flash('error', '当前密码不正确');
        } elseif (strlen($new) < 8) {
            flash('error', '新密码长度至少 8 位');
        } elseif ($new !== $confirm) {
            flash('error', '两次输入的新密码不一致');
        } else {
            $pdo->prepare('UPDATE admins SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($new, PASSWORD_DEFAULT), (int) $admin['id']]);
            session_regenerate_id(true);
            flash('success', '密码已修改');
        }

        redirect('admin/settings.php');
    }
}

/* ============================================================
 * 2. 展示
 * ============================================================ */
admin_header('系统设置');
?>

<div class="form-section">
    <form method="post" action="<?= e(url('admin/settings.php')) ?>" id="settingsForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_settings">

        <!-- 站点信息 -->
        <section class="card mb-2">
            <div class="card-header"><h3>站点信息</h3></div>
            <div class="card-body">
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">站点名称</label>
                        <input class="form-control" type="text" name="site_name"
                               value="<?= e(setting('site_name')) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label">站点副标题</label>
                        <input class="form-control" type="text" name="site_subtitle"
                               value="<?= e(setting('site_subtitle')) ?>">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">首页公告</label>
                    <textarea class="form-control" name="announcement" rows="2"><?= e(setting('announcement')) ?></textarea>
                </div>

                <div class="form-group mb-0">
                    <label class="form-label">客服联系方式</label>
                    <input class="form-control" type="text" name="contact_info"
                           value="<?= e(setting('contact_info')) ?>">
                </div>
            </div>
        </section>

        <!-- 支付设置 -->
        <section class="card mb-2">
            <div class="card-header"><h3>易支付设置</h3></div>
            <div class="card-body">
                <div class="help-box mb-2">
                    回调地址（填到易支付后台）：<br>
                    异步通知 <code><?= e(site_url('notify.php')) ?></code><br>
                    同步跳转 <code><?= e(site_url('return.php')) ?></code>
                </div>

                <div class="form-group">
                    <label class="form-label">接口地址</label>
                    <input class="form-control" type="text" name="epay_url"
                           value="<?= e(setting('epay_url')) ?>" placeholder="https://pay.example.com/">
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">商户 PID</label>
                        <input class="form-control" type="text" name="epay_pid"
                               value="<?= e(setting('epay_pid')) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label">商户密钥 KEY</label>
                        <input class="form-control" type="text" name="epay_key"
                               value="<?= e(setting('epay_key')) ?>">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">订单超时时间（分钟）</label>
                        <input class="form-control" type="number" name="order_expire_minutes" min="1" max="1440"
                               value="<?= (int) setting('order_expire_minutes', '15') ?>">
                        <div class="form-hint">超时未支付自动取消并释放卡密。</div>
                    </div>
                    <div class="form-group">
                        <label class="form-label">模拟支付</label>
                        <div class="checkbox-row mt-1">
                            <input type="checkbox" id="sandbox_pay" name="sandbox_pay" value="1"
                                <?= setting('sandbox_pay', '1') === '1' ? 'checked' : '' ?>>
                            <label for="sandbox_pay">启用模拟支付（未配置易支付时用于联调）</label>
                        </div>
                        <div class="form-hint">正式上线前请取消勾选。</div>
                    </div>
                </div>
            </div>
        </section>

        <button type="submit" class="btn btn-primary">保存设置</button>
    </form>

    <!-- 邮件设置（注册验证码 / 找回密码） -->
    <section class="card mt-3">
        <div class="card-header"><h3>邮件设置</h3></div>
        <div class="card-body">
            <div class="help-box mb-2">
                注册与找回密码的验证码通过这里配置的 SMTP 发送。
                <strong>留空则进入开发模式</strong>：验证码会写入 <code>data/mail.log</code>，并在注册页直接提示（仅在 <code>debug=true</code> 时）。
                <br>常用配置：QQ 邮箱 <code>smtp.qq.com:465 (ssl)</code>，163 邮箱 <code>smtp.163.com:465 (ssl)</code>，Gmail <code>smtp.gmail.com:465 (ssl)</code>。
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">SMTP 服务器</label>
                    <input class="form-control" type="text" name="smtp_host" form="settingsForm"
                           value="<?= e(setting('smtp_host')) ?>" placeholder="如 smtp.qq.com">
                </div>
                <div class="form-group" style="max-width:120px">
                    <label class="form-label">端口</label>
                    <input class="form-control" type="number" name="smtp_port" form="settingsForm"
                           value="<?= e(setting('smtp_port', '465')) ?>">
                </div>
                <div class="form-group" style="max-width:140px">
                    <label class="form-label">加密方式</label>
                    <select class="form-select" name="smtp_secure" form="settingsForm">
                        <?php foreach (['ssl' => 'SSL', 'tls' => 'STARTTLS', 'none' => '不加密'] as $value => $label): ?>
                            <option value="<?= e($value) ?>" <?= setting('smtp_secure', 'ssl') === $value ? 'selected' : '' ?>>
                                <?= e($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">发件邮箱（mail_from）</label>
                    <input class="form-control" type="email" name="mail_from" form="settingsForm"
                           value="<?= e(setting('mail_from')) ?>" placeholder="如 shop@yourdomain.com">
                </div>
                <div class="form-group">
                    <label class="form-label">发件人显示名</label>
                    <input class="form-control" type="text" name="mail_from_name" form="settingsForm"
                           value="<?= e(setting('mail_from_name', 'IKMPayShop')) ?>">
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">SMTP 用户名</label>
                    <input class="form-control" type="text" name="smtp_user" form="settingsForm"
                           value="<?= e(setting('smtp_user')) ?>" placeholder="通常与发件邮箱相同">
                </div>
                <div class="form-group">
                    <label class="form-label">SMTP 密码 / 授权码</label>
                    <input class="form-control" type="password" name="smtp_pass" form="settingsForm"
                           placeholder="<?= setting('smtp_pass') !== '' ? '已配置，留空则不修改' : '邮箱授权码' ?>">
                </div>
            </div>

            <button type="submit" form="settingsForm" class="btn btn-outline">保存邮件设置</button>

            <!-- 发送测试邮件 -->
            <form method="post" action="<?= e(url('admin/settings.php')) ?>" class="form-row mt-2">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="test_mail">
                <div class="form-group">
                    <label class="form-label">发送测试邮件到</label>
                    <input class="form-control" type="email" name="test_mail_to" placeholder="your@example.com" required>
                </div>
                <div class="form-group" style="align-self:flex-end">
                    <button type="submit" class="btn btn-ghost">发送测试</button>
                </div>
            </form>
        </div>
    </section>

    <!-- 修改密码 -->
    <form method="post" action="<?= e(url('admin/settings.php')) ?>" class="mt-3">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="change_password">

        <section class="card">
            <div class="card-header"><h3>修改管理员密码</h3></div>
            <div class="card-body">
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">当前密码</label>
                        <input class="form-control" type="password" name="current_password" required
                               autocomplete="current-password">
                    </div>
                    <div class="form-group">
                        <label class="form-label">新密码（至少 8 位）</label>
                        <input class="form-control" type="password" name="new_password" required minlength="8"
                               autocomplete="new-password">
                    </div>
                    <div class="form-group">
                        <label class="form-label">确认新密码</label>
                        <input class="form-control" type="password" name="confirm_password" required minlength="8"
                               autocomplete="new-password">
                    </div>
                </div>

                <button type="submit" class="btn btn-outline">修改密码</button>
            </div>
        </section>
    </form>
</div>

<?php admin_footer(); ?>
