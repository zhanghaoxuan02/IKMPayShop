<?php
/**
 * 全局助手函数
 * ------------------------------------------------------------
 * 所有页面统一 require app/bootstrap.php 后即可直接使用这里的函数。
 */
declare(strict_types=1);

use App\Database;

/** 取得数据库连接（PDO） */
function db(): PDO
{
    return Database::pdo();
}

/** HTML 转义，输出到页面的所有动态内容都必须经过它 */
function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** 金额格式化为两位小数 */
function money($amount): string
{
    return number_format((float) $amount, 2, '.', '');
}

/** 当前时间（数据库统一使用该格式） */
function now(): string
{
    return date('Y-m-d H:i:s');
}

/* ============================================================
 * 系统设置（存储在 settings 表，带进程内缓存）
 * ============================================================ */

/** @return array<string,string> */
function settings_cache(): array
{
    if (!isset($GLOBALS['__settings']) || !is_array($GLOBALS['__settings'])) {
        $cache = [];
        foreach (db()->query('SELECT key, value FROM settings')->fetchAll() as $row) {
            $cache[$row['key']] = (string) $row['value'];
        }
        $GLOBALS['__settings'] = $cache;
    }
    return $GLOBALS['__settings'];
}

function setting(string $key, string $default = ''): string
{
    $all = settings_cache();
    return array_key_exists($key, $all) ? $all[$key] : $default;
}

function set_setting(string $key, string $value): void
{
    $stmt = db()->prepare(
        'INSERT INTO settings (key, value) VALUES (:k, :v)
         ON CONFLICT(key) DO UPDATE SET value = excluded.value'
    );
    $stmt->execute([':k' => $key, ':v' => $value]);

    // 同步刷新进程内缓存
    settings_cache();
    $GLOBALS['__settings'][$key] = $value;
}

/* ============================================================
 * URL / 请求
 * ============================================================ */

/** 站内相对地址，自动带上部署目录前缀 */
function url(string $path = ''): string
{
    return BASE_URL . '/' . ltrim($path, '/');
}

/** 绝对地址（支付回调等需要完整 URL 的场景） */
function site_url(string $path = ''): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $scheme = $https ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return $scheme . '://' . $host . url($path);
}

function redirect(string $path): void
{
    header('Location: ' . (str_starts_with($path, 'http') ? $path : url($path)));
    exit;
}

/**
 * 校验回跳地址：只允许站内相对路径，防止开放重定向漏洞
 * 例如 login.php?redirect=/checkout.php
 */
function safe_redirect(string $target, string $fallback = 'index.php'): string
{
    $target = trim($target);

    if ($target === '' || !str_starts_with($target, '/') || str_starts_with($target, '//')) {
        return $fallback;
    }

    $target = ltrim($target, '/');

    // 部署在子目录时，去掉自动带上的目录前缀，避免重复拼接
    if (BASE_URL !== '') {
        $prefix = ltrim(BASE_URL, '/') . '/';
        if (str_starts_with($target, $prefix)) {
            $target = substr($target, strlen($prefix));
        }
    }

    return $target !== '' ? $target : $fallback;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/** 读取请求参数（POST 优先，其次 GET），并去除首尾空白 */
function input(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($value) ? trim($value) : $default;
}

function int_input(string $key, int $default = 0): int
{
    $value = $_POST[$key] ?? $_GET[$key] ?? null;
    return is_numeric($value) ? (int) $value : $default;
}

/** 客户端 IP（仅作记录用途，可被伪造，不用于安全决策） */
function client_ip(): string
{
    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
    if (str_contains($ip, ',')) {
        $ip = trim(explode(',', $ip)[0]);
    }
    return substr($ip, 0, 45);
}

/* ============================================================
 * CSRF 防护
 * ============================================================ */

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** 输出隐藏域，直接嵌在表单里 */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function check_csrf(): bool
{
    $token = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return $token !== '' && hash_equals(csrf_token(), $token);
}

/** POST 请求统一校验 CSRF，失败直接 403 */
function require_csrf(): void
{
    if (!check_csrf()) {
        http_response_code(403);
        exit('CSRF 校验失败，请返回上一页刷新后重试。');
    }
}

/* ============================================================
 * 一次性提示（Flash Message）
 * ============================================================ */

function flash(string $type, string $message): void
{
    $_SESSION['flashes'][] = ['type' => $type, 'message' => $message];
}

/** @return array<int,array{type:string,message:string}> */
function flashes(): array
{
    $flashes = $_SESSION['flashes'] ?? [];
    unset($_SESSION['flashes']);
    return $flashes;
}

/* ============================================================
 * 业务小工具
 * ============================================================ */

/** 生成订单号：IKM + 日期时间 + 4 位随机数 */
function generate_order_no(): string
{
    return 'IKM' . date('YmdHis') . str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
}

/** 按字符集生成随机字符串 */
function random_string(int $length, string $charset = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'): string
{
    $max = strlen($charset) - 1;
    $out = '';
    for ($i = 0; $i < $length; $i++) {
        $out .= $charset[$max === 0 ? 0 : random_int(0, $max)];
    }
    return $out;
}

/** 商品可用库存（未售卡密数量） */
function product_stock(int $productId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM cards WHERE product_id = ? AND status = 0');
    $stmt->execute([$productId]);
    return (int) $stmt->fetchColumn();
}

/** 商品展示库存：未售 + 已锁定（锁定中的卡密仍可能被释放） */
function product_total_stock(int $productId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM cards WHERE product_id = ? AND status IN (0, 1)');
    $stmt->execute([$productId]);
    return (int) $stmt->fetchColumn();
}

function order_status_text(int $status): string
{
    return [
        0 => '待支付',
        1 => '已支付',
        2 => '已取消',
        3 => '已退款',
    ][$status] ?? '未知';
}

function order_status_class(int $status): string
{
    return [
        0 => 'badge-warn',
        1 => 'badge-ok',
        2 => 'badge-muted',
        3 => 'badge-danger',
    ][$status] ?? 'badge-muted';
}

function pay_type_text(string $type): string
{
    return [
        'alipay'  => '支付宝',
        'wxpay'   => '微信支付',
        'qqpay'   => 'QQ 钱包',
        'sandbox' => '模拟支付',
        'manual'  => '后台手动确认',
    ][$type] ?? ($type === '' ? '未选择' : $type);
}

/** 输出 JSON 并结束请求（AJAX 接口用） */
function json_response(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/* ============================================================
 * 分页
 * ============================================================ */

/**
 * 简单分页计算
 * @return array{page:int,pages:int,offset:int,limit:int,total:int}
 */
function paginate(int $total, int $perPage = 20): array
{
    $pages = max(1, (int) ceil($total / $perPage));
    $page  = min($pages, max(1, int_input('page', 1)));

    return [
        'page'   => $page,
        'pages'  => $pages,
        'offset' => ($page - 1) * $perPage,
        'limit'  => $perPage,
        'total'  => $total,
    ];
}

/** 生成分页链接（保留当前筛选参数） */
function pagination_links(array $pg, string $basePath): string
{
    if ($pg['pages'] <= 1) {
        return '';
    }

    $query = $_GET;
    unset($query['page']);
    $prefix = $query === [] ? '?' : '?' . http_build_query($query) . '&';

    $html = '<div class="pagination">';
    $html .= $pg['page'] > 1
        ? '<a class="btn btn-outline btn-sm" href="' . e(url($basePath . $prefix . 'page=' . ($pg['page'] - 1))) . '">上一页</a>'
        : '<span class="btn btn-outline btn-sm disabled">上一页</span>';

    $html .= '<span class="pagination-info">第 ' . $pg['page'] . ' / ' . $pg['pages'] . ' 页，共 ' . $pg['total'] . ' 条</span>';

    $html .= $pg['page'] < $pg['pages']
        ? '<a class="btn btn-outline btn-sm" href="' . e(url($basePath . $prefix . 'page=' . ($pg['page'] + 1))) . '">下一页</a>'
        : '<span class="btn btn-outline btn-sm disabled">下一页</span>';
    $html .= '</div>';

    return $html;
}
