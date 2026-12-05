<?php
/**
 * 数据库连接管理（PDO + SQLite）
 * ------------------------------------------------------------
 * 首次访问时会自动创建数据库文件、建表，并写入默认设置与默认管理员。
 */
declare(strict_types=1);

namespace App;

use PDO;

final class Database
{
    private static ?PDO $pdo = null;

    /** 取得全局唯一的 PDO 连接 */
    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $path = (string) ConfigLoader::get('db_path');
        $dir  = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建数据目录：' . $dir);
        }

        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);

        // WAL 模式：读写并发更友好；busy_timeout 避免高并发时直接报 database is locked
        $pdo->exec('PRAGMA journal_mode = WAL;');
        $pdo->exec('PRAGMA foreign_keys = ON;');
        $pdo->exec('PRAGMA busy_timeout = 5000;');

        self::$pdo = $pdo;
        self::migrate($pdo);

        return $pdo;
    }

    /** 首次运行时建表并写入初始数据 */
    private static function migrate(PDO $pdo): void
    {
        $exists = $pdo->query(
            "SELECT name FROM sqlite_master WHERE type='table' AND name='settings'"
        )->fetchColumn();

        if (!$exists) {
            $schemaFile = dirname(__DIR__) . '/schema/schema.sql';
            if (!is_file($schemaFile)) {
                throw new \RuntimeException('缺少数据库结构文件：' . $schemaFile);
            }

            $sql = file_get_contents($schemaFile);
            if ($sql === false) {
                throw new \RuntimeException('读取数据库结构文件失败');
            }
            $pdo->exec($sql);

            self::seed($pdo);
        }

        // 无论新旧数据库，都要跑一遍增量升级
        self::runMigrations($pdo);
    }

    /**
     * 增量升级：老版本数据库不会丢数据，只补新表 / 新字段
     * 每新增一次结构变更，在 migrations() 里追加一个版本号即可
     */
    private static function runMigrations(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version    INTEGER PRIMARY KEY,
                applied_at TEXT NOT NULL
             )'
        );

        $applied = $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);

        foreach (self::migrations() as $version => $migration) {
            if (in_array($version, $applied, true)) {
                continue;
            }
            $migration($pdo);
            $pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)')
                ->execute([$version, date('Y-m-d H:i:s')]);
        }
    }

    /**
     * 升级脚本列表：版本号 => 回调
     * @return array<int,callable(PDO):void>
     */
    private static function migrations(): array
    {
        return [
            // v1：账号体系 + 卡密核销 API
            1 => static function (PDO $pdo): void {
                $pdo->exec(
                    "CREATE TABLE IF NOT EXISTS users (
                        id             INTEGER PRIMARY KEY AUTOINCREMENT,
                        email          TEXT NOT NULL UNIQUE,
                        password_hash  TEXT NOT NULL,
                        email_verified INTEGER NOT NULL DEFAULT 1,
                        status         INTEGER NOT NULL DEFAULT 1,
                        last_login_at  TEXT,
                        created_at     TEXT NOT NULL
                     )"
                );
                $pdo->exec(
                    "CREATE TABLE IF NOT EXISTS email_codes (
                        id         INTEGER PRIMARY KEY AUTOINCREMENT,
                        email      TEXT NOT NULL,
                        code       TEXT NOT NULL,
                        purpose    TEXT NOT NULL DEFAULT 'register',
                        expire_at  TEXT NOT NULL,
                        used       INTEGER NOT NULL DEFAULT 0,
                        ip         TEXT NOT NULL DEFAULT '',
                        created_at TEXT NOT NULL
                     )"
                );
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_email_codes_lookup ON email_codes(email, purpose, used)');
                $pdo->exec(
                    "CREATE TABLE IF NOT EXISTS api_logs (
                        id         INTEGER PRIMARY KEY AUTOINCREMENT,
                        ip         TEXT NOT NULL DEFAULT '',
                        action     TEXT NOT NULL DEFAULT '',
                        card_code  TEXT NOT NULL DEFAULT '',
                        result     TEXT NOT NULL DEFAULT '',
                        message    TEXT NOT NULL DEFAULT '',
                        created_at TEXT NOT NULL
                     )"
                );
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_api_logs_created ON api_logs(created_at)');
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_api_logs_card ON api_logs(card_code)');

                // 订单归属用户
                if (!self::columnExists($pdo, 'orders', 'user_id')) {
                    $pdo->exec('ALTER TABLE orders ADD COLUMN user_id INTEGER');
                }
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_orders_user ON orders(user_id, id)');

                // 卡密核销信息
                foreach (['activated_at' => 'TEXT', 'machine_code' => "TEXT NOT NULL DEFAULT ''", 'activate_ip' => "TEXT NOT NULL DEFAULT ''"] as $column => $type) {
                    if (!self::columnExists($pdo, 'cards', $column)) {
                        $pdo->exec("ALTER TABLE cards ADD COLUMN {$column} {$type}");
                    }
                }
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cards_activated ON cards(activated_at)');

                // 新增默认设置
                $stmt = $pdo->prepare('INSERT OR IGNORE INTO settings (key, value) VALUES (?, ?)');
                foreach (self::extraDefaultSettings() as $key => $value) {
                    $stmt->execute([$key, $value]);
                }
            },

            // v2：开放管理 API（卡密管理 / 统计 / 订单）
            2 => static function (PDO $pdo): void {
                // api_logs 增加 scope（card=核销接口 / manage=管理接口）与 detail（关键参数摘要）
                foreach (['scope' => "TEXT NOT NULL DEFAULT 'card'", 'detail' => "TEXT NOT NULL DEFAULT ''"] as $column => $type) {
                    if (!self::columnExists($pdo, 'api_logs', $column)) {
                        $pdo->exec("ALTER TABLE api_logs ADD COLUMN {$column} {$type}");
                    }
                }
                $pdo->exec("UPDATE api_logs SET scope = 'card' WHERE scope = ''");
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_api_logs_scope ON api_logs(scope, created_at)');

                $stmt = $pdo->prepare('INSERT OR IGNORE INTO settings (key, value) VALUES (?, ?)');
                foreach (self::manageApiDefaultSettings() as $key => $value) {
                    $stmt->execute([$key, $value]);
                }
            },
        ];
    }

    /** 判断某张表是否已有指定字段 */
    private static function columnExists(PDO $pdo, string $table, string $column): bool
    {
        $stmt = $pdo->query("PRAGMA table_info({$table})");
        foreach ($stmt->fetchAll() as $row) {
            if (($row['name'] ?? '') === $column) {
                return true;
            }
        }
        return false;
    }

    /**
     * 账号体系与核销 API 相关的默认设置
     * @return array<string,string>
     */
    private static function extraDefaultSettings(): array
    {
        return [
            // 邮件发送（留空则进入开发模式：验证码写入 data/mail.log）
            'smtp_host'      => '',
            'smtp_port'      => '465',
            'smtp_secure'    => 'ssl',      // ssl / tls / none
            'smtp_user'      => '',
            'smtp_pass'      => '',
            'mail_from'      => '',
            'mail_from_name' => 'IKMPayShop',

            // 卡密核销 API
            'api_enabled'    => '0',
            'api_key'        => bin2hex(random_bytes(24)),
            'api_rate_limit' => '60',        // 每分钟每 IP 最大请求数
        ] + self::manageApiDefaultSettings();
    }

    /**
     * 开放管理 API 的默认设置
     * @return array<string,string>
     */
    private static function manageApiDefaultSettings(): array
    {
        return [
            // 开放管理 API（站长工具调用，权限远高于核销接口，默认关闭）
            'manage_api_enabled'     => '0',
            'manage_api_key'         => bin2hex(random_bytes(24)),
            'manage_api_rate_limit'  => '120',   // 每分钟每 IP 最大请求数
            'manage_api_allow_write' => '1',     // 0=只读（禁止新增/修改/删除类操作）
        ];
    }

    /** 写入默认设置与默认管理员账号 */
    private static function seed(PDO $pdo): void
    {
        $now = date('Y-m-d H:i:s');

        // 默认系统设置（可在后台「系统设置」中修改）
        $defaults = [
            'site_name'            => 'IKMPayShop',
            'site_subtitle'        => '自动发卡 · 7×24 小时即时交付',
            'announcement'         => '本站为自动发卡商城，支付成功后订单页即可查看卡密。',
            'contact_info'         => '客服邮箱：support@example.com',
            'epay_url'             => 'https://pay.example.com/',   // 易支付接口地址
            'epay_pid'             => '',
            'epay_key'             => '',
            'order_expire_minutes' => '15',                          // 订单未支付自动取消时间
            'sandbox_pay'          => '1',                           // 未配置易支付时启用模拟支付（上线前请关闭）
        ];

        // 账号体系与核销 API 的默认设置
        $defaults += self::extraDefaultSettings();

        $stmt = $pdo->prepare('INSERT OR IGNORE INTO settings (key, value) VALUES (:k, :v)');
        foreach ($defaults as $k => $v) {
            $stmt->execute([':k' => $k, ':v' => $v]);
        }

        // 默认管理员：admin / admin123（登录后请立即修改）
        $count = (int) $pdo->query('SELECT COUNT(*) FROM admins')->fetchColumn();
        if ($count === 0) {
            $stmt = $pdo->prepare(
                'INSERT INTO admins (username, password_hash, created_at) VALUES (:u, :p, :c)'
            );
            $stmt->execute([
                ':u' => 'admin',
                ':p' => password_hash('admin123', PASSWORD_DEFAULT),
                ':c' => $now,
            ]);
        }
    }
}
