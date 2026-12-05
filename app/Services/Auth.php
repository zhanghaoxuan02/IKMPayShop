<?php
/**
 * 用户账号服务：注册（邮箱验证码）、登录、找回密码、登录态
 * ------------------------------------------------------------
 * 购买、查看订单均要求登录，用户无需再记忆订单号。
 */
declare(strict_types=1);

namespace App\Services;

use App\ConfigLoader;

final class Auth
{
    private const SESSION_KEY = 'user_id';

    /** 验证码有效期（秒） */
    private const CODE_TTL = 600;

    /** 同一邮箱两次发送的最小间隔（秒） */
    private const SEND_INTERVAL = 60;

    /** 同一 IP 每小时最多发送次数 */
    private const IP_HOURLY_LIMIT = 20;

    /* ============================================================
     * 登录态
     * ============================================================ */

    /** 当前登录用户，未登录返回 null */
    public static function user(): ?array
    {
        if (empty($_SESSION[self::SESSION_KEY])) {
            return null;
        }

        $stmt = db()->prepare('SELECT id, email, status, created_at FROM users WHERE id = ?');
        $stmt->execute([(int) $_SESSION[self::SESSION_KEY]]);
        $user = $stmt->fetch();

        if (!$user || (int) $user['status'] !== 1) {
            unset($_SESSION[self::SESSION_KEY]);   // 账号被禁用或已删除
            return null;
        }
        return $user;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    /** 强制登录，未登录跳转到登录页并携带回跳地址 */
    public static function requireUser(string $redirectTo = ''): array
    {
        $user = self::user();
        if ($user) {
            return $user;
        }

        $target = $redirectTo !== '' ? $redirectTo : (string) ($_SERVER['REQUEST_URI'] ?? '');
        flash('warning', '请先登录账号');
        redirect('login.php?redirect=' . urlencode($target));
    }

    public static function logout(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
        session_regenerate_id(true);
    }

    /* ============================================================
     * 验证码
     * ============================================================ */

    /**
     * 发送邮箱验证码
     * @param string $purpose register=注册  reset=找回密码
     * @return array{ok:bool,message:string,dev?:bool,dev_code?:string}
     */
    public static function sendCode(string $email, string $purpose): array
    {
        $email = strtolower(trim($email));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 120) {
            return ['ok' => false, 'message' => '请输入正确的邮箱地址'];
        }
        if (!in_array($purpose, ['register', 'reset'], true)) {
            return ['ok' => false, 'message' => '验证码用途无效'];
        }

        $pdo = db();

        // 判断账号是否已存在
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $userExists = (bool) $stmt->fetch();

        if ($purpose === 'register' && $userExists) {
            return ['ok' => false, 'message' => '该邮箱已注册，请直接登录'];
        }
        if ($purpose === 'reset' && !$userExists) {
            return ['ok' => false, 'message' => '该邮箱尚未注册'];
        }

        // 发送频率限制
        $stmt = $pdo->prepare(
            'SELECT created_at FROM email_codes
             WHERE email = ? AND purpose = ?
             ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$email, $purpose]);
        $last = $stmt->fetchColumn();
        if ($last !== false && strtotime((string) $last) > time() - self::SEND_INTERVAL) {
            $wait = self::SEND_INTERVAL - (time() - strtotime((string) $last));
            return ['ok' => false, 'message' => "发送过于频繁，请 {$wait} 秒后再试"];
        }

        $ip = client_ip();
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM email_codes WHERE ip = ? AND created_at >= ?'
        );
        $stmt->execute([$ip, date('Y-m-d H:i:s', time() - 3600)]);
        if ((int) $stmt->fetchColumn() >= self::IP_HOURLY_LIMIT) {
            return ['ok' => false, 'message' => '今日验证码发送次数过多，请稍后再试'];
        }

        // 生成 6 位数字验证码
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $pdo->prepare(
            'INSERT INTO email_codes (email, code, purpose, expire_at, used, ip, created_at)
             VALUES (?, ?, ?, ?, 0, ?, ?)'
        )->execute([
            $email,
            $code,
            $purpose,
            date('Y-m-d H:i:s', time() + self::CODE_TTL),
            $ip,
            now(),
        ]);

        $siteName = setting('site_name', 'IKMPayShop');
        $subject  = '【' . $siteName . '】验证码 ' . $code;
        $html     = self::codeMailTemplate($siteName, $code, $purpose);

        $result = Mailer::send($email, $subject, $html);
        if (!$result['ok']) {
            return ['ok' => false, 'message' => $result['message']];
        }

        // 开发模式（未配置 SMTP）：把验证码直接返回给前端，方便本地联调
        if (!empty($result['dev']) && !empty(ConfigLoader::get('debug'))) {
            return [
                'ok'      => true,
                'dev'     => true,
                'dev_code' => $code,
                'message' => '邮件服务未配置（开发模式），验证码：' . $code,
            ];
        }

        return ['ok' => true, 'message' => '验证码已发送，请查收邮件（10 分钟内有效）'];
    }

    /** 校验验证码；校验通过后该验证码立即作废 */
    public static function verifyCode(string $email, string $code, string $purpose): bool
    {
        $email = strtolower(trim($email));
        $code  = trim($code);

        if ($code === '') {
            return false;
        }

        $pdo = db();
        $stmt = $pdo->prepare(
            'SELECT id, code FROM email_codes
             WHERE email = ? AND purpose = ? AND used = 0 AND expire_at > ?
             ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$email, $purpose, now()]);
        $row = $stmt->fetch();

        if (!$row || !hash_equals((string) $row['code'], $code)) {
            return false;
        }

        $pdo->prepare('UPDATE email_codes SET used = 1 WHERE id = ?')->execute([(int) $row['id']]);
        return true;
    }

    /* ============================================================
     * 注册 / 登录 / 找回密码
     * ============================================================ */

    /**
     * 注册并自动登录
     * @return array{ok:bool,message:string}
     */
    public static function register(string $email, string $password, string $code): array
    {
        $email = strtolower(trim($email));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 120) {
            return ['ok' => false, 'message' => '请输入正确的邮箱地址'];
        }
        if (strlen($password) < 8) {
            return ['ok' => false, 'message' => '密码长度至少 8 位'];
        }

        $pdo = db();
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            return ['ok' => false, 'message' => '该邮箱已注册，请直接登录'];
        }

        if (!self::verifyCode($email, $code, 'register')) {
            return ['ok' => false, 'message' => '验证码不正确或已过期'];
        }

        $pdo->prepare(
            'INSERT INTO users (email, password_hash, email_verified, status, last_login_at, created_at)
             VALUES (?, ?, 1, 1, ?, ?)'
        )->execute([
            $email,
            password_hash($password, PASSWORD_DEFAULT),
            now(),
            now(),
        ]);

        self::establishSession((int) $pdo->lastInsertId());

        return ['ok' => true, 'message' => '注册成功，已自动登录'];
    }

    /**
     * 邮箱 + 密码登录
     * @return array{ok:bool,message:string}
     */
    public static function login(string $email, string $password): array
    {
        $email = strtolower(trim($email));

        // 失败限制：5 分钟内最多 5 次
        $attempts = $_SESSION['user_login_attempts'] ?? ['count' => 0, 'first' => 0];
        if ($attempts['count'] >= 5 && (time() - (int) $attempts['first']) < 300) {
            return ['ok' => false, 'message' => '登录失败次数过多，请 5 分钟后再试'];
        }

        $stmt = db()->prepare('SELECT * FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, (string) $user['password_hash'])) {
            if ($attempts['count'] === 0 || (time() - (int) $attempts['first']) >= 300) {
                $attempts = ['count' => 0, 'first' => time()];
            }
            $attempts['count']++;
            $_SESSION['user_login_attempts'] = $attempts;

            return ['ok' => false, 'message' => '邮箱或密码错误'];
        }

        if ((int) $user['status'] !== 1) {
            return ['ok' => false, 'message' => '该账号已被禁用，请联系客服'];
        }

        unset($_SESSION['user_login_attempts']);
        db()->prepare('UPDATE users SET last_login_at = ? WHERE id = ?')
            ->execute([now(), (int) $user['id']]);

        self::establishSession((int) $user['id']);

        return ['ok' => true, 'message' => '登录成功'];
    }

    /**
     * 通过验证码重置密码
     * @return array{ok:bool,message:string}
     */
    public static function resetPassword(string $email, string $code, string $newPassword): array
    {
        $email = strtolower(trim($email));

        if (strlen($newPassword) < 8) {
            return ['ok' => false, 'message' => '密码长度至少 8 位'];
        }

        $pdo = db();
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user) {
            return ['ok' => false, 'message' => '该邮箱尚未注册'];
        }
        if (!self::verifyCode($email, $code, 'reset')) {
            return ['ok' => false, 'message' => '验证码不正确或已过期'];
        }

        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($newPassword, PASSWORD_DEFAULT), (int) $user['id']]);

        // 作废该邮箱所有未使用的验证码
        $pdo->prepare('UPDATE email_codes SET used = 1 WHERE email = ? AND used = 0')->execute([$email]);

        return ['ok' => true, 'message' => '密码已重置，请使用新密码登录'];
    }

    /* ============================================================
     * 内部
     * ============================================================ */

    /** 建立登录会话（重生成 Session ID 防止会话固定） */
    private static function establishSession(int $userId): void
    {
        session_regenerate_id(true);
        $_SESSION[self::SESSION_KEY] = $userId;
    }

    /** 验证码邮件模板 */
    private static function codeMailTemplate(string $siteName, string $code, string $purpose): string
    {
        $action = $purpose === 'reset' ? '重置密码' : '注册账号';
        $minutes = (int) (self::CODE_TTL / 60);

        return <<<HTML
<div style="font-family:-apple-system,'Segoe UI','Microsoft YaHei',sans-serif;max-width:520px;margin:0 auto;padding:24px;color:#1c2030">
    <h2 style="margin:0 0 12px">{$siteName}</h2>
    <p>您正在进行<strong>{$action}</strong>操作，验证码为：</p>
    <div style="font-size:28px;font-weight:700;letter-spacing:6px;color:#4f46e5;background:#eef2ff;padding:14px 18px;border-radius:10px;text-align:center">{$code}</div>
    <p style="color:#6b7280;font-size:13px;margin-top:16px">验证码 {$minutes} 分钟内有效，请勿泄露给他人。如非本人操作，请忽略本邮件。</p>
</div>
HTML;
    }
}
