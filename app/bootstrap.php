<?php
/**
 * 应用引导文件
 * ------------------------------------------------------------
 * 所有 PHP 入口（前台 / 后台 / 接口）第一行都应：
 *     require_once dirname(__DIR__) . '/app/bootstrap.php';  // 视目录层级调整
 * 它负责：错误级别、时区、自动加载、Session、数据库初始化。
 */
declare(strict_types=1);

use App\ConfigLoader;
use App\Database;

// 1. 载入配置
require_once __DIR__ . '/ConfigLoader.php';
$__config = ConfigLoader::all();

// 2. 错误处理与时区
date_default_timezone_set((string) ($__config['timezone'] ?? 'Asia/Shanghai'));
if (!empty($__config['debug'])) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
}

// 3. 类自动加载：App\Services\OrderService -> app/Services/OrderService.php
spl_autoload_register(function (string $class): void {
    $prefix = 'App\\';
    if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

// 4. 助手函数
require_once __DIR__ . '/helpers.php';

// 5. Session
if (session_status() === PHP_SESSION_NONE) {
    session_name((string) ($__config['session_name'] ?? 'IKMPAYSHOPSID'));
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,          // 禁止 JS 读取 Cookie，降低 XSS 窃取风险
        'samesite' => 'Lax',         // 防止跨站携带 Session
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    ]);
    session_start();
}

// 6. 基础安全响应头
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

// 7. 计算站点根路径前缀（部署在子目录时也能正确拼接 URL）
$__scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php')), '/');
if (str_ends_with($__scriptDir, '/admin')) {
    $__scriptDir = substr($__scriptDir, 0, -strlen('/admin'));
}
define('BASE_URL', ($__scriptDir === '' || $__scriptDir === '/') ? '' : $__scriptDir);

// 8. 触发数据库初始化（首次访问自动建库建表）
Database::pdo();
