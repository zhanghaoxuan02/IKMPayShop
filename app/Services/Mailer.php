<?php
/**
 * 邮件发送（原生 SMTP 客户端，不依赖第三方库）
 * ------------------------------------------------------------
 * 参数全部来自后台「系统设置 → 邮件设置」。
 * 若未配置 SMTP，会进入「开发模式」：把邮件内容写入 data/mail.log，
 * 方便本地联调（此时注册页会提示验证码）。
 */
declare(strict_types=1);

namespace App\Services;

use App\ConfigLoader;

final class Mailer
{
    /** 是否已配置 SMTP */
    public static function configured(): bool
    {
        return setting('smtp_host') !== '' && setting('mail_from') !== '';
    }

    /**
     * 发送 HTML 邮件
     * @return array{ok:bool,message:string,dev?:bool}
     */
    public static function send(string $to, string $subject, string $html): array
    {
        if (!self::configured()) {
            self::writeLog($to, $subject, $html, 'DEV');
            return [
                'ok'      => true,
                'dev'     => true,
                'message' => '邮件服务未配置，已写入本地日志（开发模式）',
            ];
        }

        try {
            self::smtpSend($to, $subject, $html);
            return ['ok' => true, 'message' => '邮件已发送'];
        } catch (\Throwable $e) {
            error_log('[Mailer] ' . $e->getMessage());
            self::writeLog($to, $subject, $html, 'FAILED: ' . $e->getMessage());
            return ['ok' => false, 'message' => '邮件发送失败，请稍后重试或联系管理员'];
        }
    }

    /* ============================================================
     * SMTP 协议实现
     * ============================================================ */

    private static function smtpSend(string $to, string $subject, string $html): void
    {
        $host   = setting('smtp_host');
        $port   = (int) setting('smtp_port', '465');
        $secure = strtolower(setting('smtp_secure', 'ssl'));
        $user   = setting('smtp_user');
        $pass   = setting('smtp_pass');
        $from   = setting('mail_from');
        $name   = setting('mail_from_name', 'IKMPayShop');

        // ssl 直接加密连接；tls / none 先明文连接（tls 之后升级）
        $transport = $secure === 'ssl' ? "ssl://{$host}:{$port}" : "tcp://{$host}:{$port}";

        $fp = @stream_socket_client($transport, $errno, $errstr, 10);
        if ($fp === false) {
            throw new \RuntimeException("SMTP 连接失败：{$errstr} ({$errno})");
        }
        stream_set_timeout($fp, 10);

        try {
            self::expect($fp, 220);
            self::command($fp, 'EHLO ' . ($_SERVER['HTTP_HOST'] ?? 'localhost'), 250);

            if ($secure === 'tls') {
                self::command($fp, 'STARTTLS', 220);
                $ok = stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                if ($ok !== true) {
                    throw new \RuntimeException('STARTTLS 加密升级失败');
                }
                self::command($fp, 'EHLO ' . ($_SERVER['HTTP_HOST'] ?? 'localhost'), 250);
            }

            if ($user !== '') {
                self::command($fp, 'AUTH LOGIN', 334);
                self::command($fp, base64_encode($user), 334);
                self::command($fp, base64_encode($pass), 235);
            }

            self::command($fp, "MAIL FROM:<{$from}>", 250);
            self::command($fp, "RCPT TO:<{$to}>", 250);
            self::command($fp, 'DATA', 354);

            $headers = [
                'From: ' . self::encodeHeader($name) . ' <' . $from . '>',
                'To: <' . $to . '>',
                'Subject: ' . self::encodeHeader($subject),
                'MIME-Version: 1.0',
                'Content-Type: text/html; charset=UTF-8',
                'Content-Transfer-Encoding: base64',
            ];

            $body = implode("\r\n", $headers) . "\r\n\r\n"
                . chunk_split(base64_encode($html), 76, "\r\n");

            fwrite($fp, $body . "\r\n.\r\n");
            self::expect($fp, 250);

            // QUIT 失败不影响结果，忽略响应
            @fwrite($fp, "QUIT\r\n");
        } finally {
            @fclose($fp);
        }
    }

    /** 发送命令并校验响应码 */
    private static function command($fp, string $command, int $expectCode): void
    {
        if (@fwrite($fp, $command . "\r\n") === false) {
            throw new \RuntimeException('SMTP 写入失败：' . $command);
        }
        self::expect($fp, $expectCode);
    }

    /** 读取（可能多行的）响应并校验状态码 */
    private static function expect($fp, int $expectCode): void
    {
        $response = '';
        while (($line = @fgets($fp, 515)) !== false) {
            $response .= $line;
            // 形如 "250 OK" 表示最后一行；"250-XXX" 表示还有后续
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }

        $code = (int) substr(trim($response), 0, 3);
        if ($code !== $expectCode) {
            throw new \RuntimeException("SMTP 响应异常（期望 {$expectCode}）：" . trim($response));
        }
    }

    /** 邮件头中的中文需要 RFC 2047 编码 */
    private static function encodeHeader(string $text): string
    {
        if (preg_match('/^[\x20-\x7E]*$/', $text)) {
            return $text;
        }
        return '=?UTF-8?B?' . base64_encode($text) . '?=';
    }

    /* ============================================================
     * 开发模式日志
     * ============================================================ */

    private static function writeLog(string $to, string $subject, string $html, string $status): void
    {
        $dir = dirname((string) ConfigLoader::get('db_path'));
        $file = $dir . '/mail.log';

        $entry = sprintf(
            "==== %s | %s ====\nTo: %s\nSubject: %s\n%s\n\n",
            date('Y-m-d H:i:s'),
            $status,
            $to,
            $subject,
            trim(strip_tags($html))
        );

        @file_put_contents($file, $entry, FILE_APPEND | LOCK_EX);
    }
}
