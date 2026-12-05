<?php
/**
 * 开放管理 API 服务（供站长工具 / 自动化脚本调用）
 * ------------------------------------------------------------
 * 与核销接口（CardApi）分离：核销接口面向终端软件，权限极小；
 * 本接口面向站长本人，拥有卡密、订单、统计的读写权限，必须使用独立密钥。
 *
 * 鉴权：api_key 参数或 X-API-Key 请求头（与 manage_api_key 比对）
 * 开关：manage_api_enabled；写操作额外受 manage_api_allow_write 控制
 * 限流：manage_api_rate_limit（每分钟每 IP）
 *
 * 读操作（GET / POST 均可）：
 *   stats        全站概览（库存 / 订单 / 销售额 / 核销 / 调用量）
 *   products     商品列表 + 库存与核销统计
 *   cards        卡密列表（多条件筛选 + 分页，含每张卡密的核销调用次数）
 *   card         单张卡密详情（含调用次数与最近调用记录）
 *   card_logs    某张卡密的核销调用明细
 *   orders       订单列表
 *   order        订单详情（含明细与卡密）
 *   coupons      优惠码列表
 *   logs         API 调用日志（核销 / 管理）
 *
 * 写操作（仅 POST）：
 *   card_create     批量生成卡密
 *   card_import     批量导入卡密
 *   card_update     修改备注 / 恢复未售 / 标记已售
 *   card_delete     删除卡密（默认仅未售，force=1 可删已售/锁定）
 *   card_activate   强制激活（可指定机器码）
 *   card_deactivate 取消激活
 *   order_cancel    取消待支付订单并释放卡密
 *   order_mark_paid 手动确认支付并发卡
 *   order_refund    标记退款
 *   coupon_create   新建优惠码
 *   coupon_toggle   启用 / 停用优惠码
 *
 * 返回码：0 成功 / 400 参数错误 / 401 密钥无效 / 403 接口或写权限关闭 /
 *         404 对象不存在 / 405 写操作必须用 POST / 409 冲突 / 422 状态不允许 / 429 限流
 */
declare(strict_types=1);

namespace App\Services;

use PDO;

final class ManageApi
{
    /** 读操作白名单 */
    private const READ_ACTIONS = [
        'stats', 'products', 'cards', 'card', 'card_logs',
        'orders', 'order', 'coupons', 'logs',
    ];

    /** 写操作白名单 */
    private const WRITE_ACTIONS = [
        'card_create', 'card_import', 'card_update', 'card_delete',
        'card_activate', 'card_deactivate',
        'order_cancel', 'order_mark_paid', 'order_refund',
        'coupon_create', 'coupon_toggle',
    ];

    /** 分页上限 */
    private const MAX_PAGE_SIZE = 200;

    /* ============================================================
     * 入口
     * ============================================================ */

    /**
     * 处理一次管理 API 请求
     *
     * @param array<string,mixed> $params 请求参数
     * @param string $ip 来源 IP
     * @param string $method HTTP 方法
     * @return array{code:int,msg:string,data?:array<string,mixed>}
     */
    public static function handle(array $params, string $ip, string $method = 'GET'): array
    {
        $action = strtolower(trim((string) ($params['action'] ?? '')));
        $apiKey = trim((string) ($params['api_key'] ?? ($params['apikey'] ?? '')));
        $cardCode = trim((string) ($params['card_code'] ?? ''));

        // 1) 接口开关
        if (setting('manage_api_enabled', '0') !== '1') {
            return self::respond(403, '开放管理 API 未启用', $action, $cardCode, $ip, $params);
        }

        // 2) 密钥校验
        if ($apiKey === '') {
            $apiKey = trim((string) ($_SERVER['HTTP_X_API_KEY'] ?? ''));
        }
        $realKey = setting('manage_api_key');
        if ($realKey === '' || !hash_equals($realKey, $apiKey)) {
            return self::respond(401, 'API Key 无效', $action, $cardCode, $ip, $params);
        }

        // 3) 限流（只统计管理接口自己的调用）
        $limit = max(1, (int) setting('manage_api_rate_limit', '120'));
        $stmt  = db()->prepare("SELECT COUNT(*) FROM api_logs WHERE scope = 'manage' AND ip = ? AND created_at >= ?");
        $stmt->execute([$ip, date('Y-m-d H:i:s', time() - 60)]);
        if ((int) $stmt->fetchColumn() >= $limit) {
            return self::respond(429, '请求过于频繁，请稍后再试', $action, $cardCode, $ip, $params);
        }

        // 4) action 校验
        $isWrite = in_array($action, self::WRITE_ACTIONS, true);
        if (!$isWrite && !in_array($action, self::READ_ACTIONS, true)) {
            return self::respond(
                400,
                'action 无效，可选：' . implode(' / ', array_merge(self::READ_ACTIONS, self::WRITE_ACTIONS)),
                $action,
                $cardCode,
                $ip,
                $params
            );
        }

        // 5) 写操作必须是 POST，且未被后台关闭
        if ($isWrite) {
            if (strtoupper($method) !== 'POST') {
                return self::respond(405, '写操作必须使用 POST 请求', $action, $cardCode, $ip, $params);
            }
            if (setting('manage_api_allow_write', '1') !== '1') {
                return self::respond(403, '管理 API 当前为只读模式，写操作已被禁用', $action, $cardCode, $ip, $params);
            }
        }

        // 6) 分发
        try {
            $result = self::dispatch($action, $params);
        } catch (\Throwable $e) {
            error_log('[ManageApi] ' . $action . ' ' . $e->getMessage());
            return self::respond(500, '服务器内部错误', $action, $cardCode, $ip, $params);
        }

        return self::respond(
            $result['code'],
            $result['msg'],
            $action,
            $cardCode,
            $ip,
            $params,
            $result['data'] ?? null
        );
    }

    /**
     * @param array<string,mixed> $params
     * @return array{code:int,msg:string,data?:array<string,mixed>}
     */
    private static function dispatch(string $action, array $params): array
    {
        switch ($action) {
            case 'stats':            return self::stats($params);
            case 'products':         return self::products();
            case 'cards':            return self::cards($params);
            case 'card':             return self::cardDetail($params);
            case 'card_logs':        return self::cardLogs($params);
            case 'orders':           return self::orders($params);
            case 'order':            return self::orderDetail($params);
            case 'coupons':          return self::coupons();
            case 'logs':             return self::logs($params);

            case 'card_create':      return self::cardCreate($params);
            case 'card_import':      return self::cardImport($params);
            case 'card_update':      return self::cardUpdate($params);
            case 'card_delete':      return self::cardDelete($params);
            case 'card_activate':    return self::cardActivate($params);
            case 'card_deactivate':  return self::cardDeactivate($params);
            case 'order_cancel':     return self::orderCancel($params);
            case 'order_mark_paid':  return self::orderMarkPaid($params);
            case 'order_refund':     return self::orderRefund($params);
            case 'coupon_create':    return self::couponCreate($params);
            case 'coupon_toggle':    return self::couponToggle($params);
        }

        return ['code' => 400, 'msg' => 'action 无效'];
    }

    /* ============================================================
     * 读操作
     * ============================================================ */

    /** 全站概览 */
    private static function stats(array $params): array
    {
        $pdo = db();
        $today = date('Y-m-d 00:00:00');

        $cardStats = $pdo->query(
            'SELECT COUNT(*) AS total,
                    SUM(CASE WHEN status = 0 THEN 1 ELSE 0 END) AS unsold,
                    SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) AS locked,
                    SUM(CASE WHEN status = 2 THEN 1 ELSE 0 END) AS sold,
                    SUM(CASE WHEN activated_at IS NOT NULL THEN 1 ELSE 0 END) AS activated
             FROM cards'
        )->fetch() ?: [];

        $orderStats = $pdo->query(
            'SELECT COUNT(*) AS total,
                    SUM(CASE WHEN status = 0 THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) AS paid,
                    SUM(CASE WHEN status = 2 THEN 1 ELSE 0 END) AS cancelled,
                    SUM(CASE WHEN status = 3 THEN 1 ELSE 0 END) AS refunded,
                    COALESCE(SUM(CASE WHEN status = 1 THEN pay_amount ELSE 0 END), 0) AS paid_amount
             FROM orders'
        )->fetch() ?: [];

        $todayRow = $pdo->prepare(
            'SELECT COUNT(*) AS orders, COALESCE(SUM(pay_amount), 0) AS amount
             FROM orders WHERE status = 1 AND paid_at >= ?'
        );
        $todayRow->execute([$today]);
        $todayStats = $todayRow->fetch() ?: ['orders' => 0, 'amount' => 0];

        $activatedToday = $pdo->prepare('SELECT COUNT(*) FROM cards WHERE activated_at >= ?');
        $activatedToday->execute([$today]);

        $callStats = $pdo->query(
            "SELECT
                SUM(CASE WHEN scope = 'card' THEN 1 ELSE 0 END) AS card_calls,
                SUM(CASE WHEN scope = 'manage' THEN 1 ELSE 0 END) AS manage_calls,
                SUM(CASE WHEN scope = 'card' AND result = '0' THEN 1 ELSE 0 END) AS card_success
             FROM api_logs"
        )->fetch() ?: [];

        $callToday = $pdo->prepare("SELECT COUNT(*) FROM api_logs WHERE scope = 'card' AND created_at >= ?");
        $callToday->execute([$today]);

        // 低库存预警（阈值可传，默认 5）
        $threshold = max(0, (int) ($params['low_stock_threshold'] ?? 5));
        $lowStock = $pdo->prepare(
            'SELECT p.id, p.name,
                    (SELECT COUNT(*) FROM cards c WHERE c.product_id = p.id AND c.status = 0) AS stock
             FROM products p
             WHERE p.status = 1
               AND (SELECT COUNT(*) FROM cards c WHERE c.product_id = p.id AND c.status = 0) <= ?
             ORDER BY stock ASC, p.id ASC'
        );
        $lowStock->execute([$threshold]);

        return [
            'code' => 0,
            'msg'  => 'ok',
            'data' => [
                'server_time' => now(),
                'products'    => [
                    'total'    => (int) $pdo->query('SELECT COUNT(*) FROM products')->fetchColumn(),
                    'on_shelf' => (int) $pdo->query('SELECT COUNT(*) FROM products WHERE status = 1')->fetchColumn(),
                ],
                'cards' => [
                    'total'     => (int) ($cardStats['total'] ?? 0),
                    'unsold'    => (int) ($cardStats['unsold'] ?? 0),
                    'locked'    => (int) ($cardStats['locked'] ?? 0),
                    'sold'      => (int) ($cardStats['sold'] ?? 0),
                    'activated' => (int) ($cardStats['activated'] ?? 0),
                ],
                'orders' => [
                    'total'       => (int) ($orderStats['total'] ?? 0),
                    'pending'     => (int) ($orderStats['pending'] ?? 0),
                    'paid'        => (int) ($orderStats['paid'] ?? 0),
                    'cancelled'   => (int) ($orderStats['cancelled'] ?? 0),
                    'refunded'    => (int) ($orderStats['refunded'] ?? 0),
                    'paid_amount' => round((float) ($orderStats['paid_amount'] ?? 0), 2),
                ],
                'today' => [
                    'paid_orders'     => (int) ($todayStats['orders'] ?? 0),
                    'paid_amount'     => round((float) ($todayStats['amount'] ?? 0), 2),
                    'activated_cards' => (int) $activatedToday->fetchColumn(),
                    'card_api_calls'  => (int) $callToday->fetchColumn(),
                ],
                'users' => (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
                'api'   => [
                    'card_calls'   => (int) ($callStats['card_calls'] ?? 0),
                    'card_success' => (int) ($callStats['card_success'] ?? 0),
                    'manage_calls' => (int) ($callStats['manage_calls'] ?? 0),
                ],
                'low_stock' => [
                    'threshold' => $threshold,
                    'products'  => array_map(
                        static fn (array $r): array => [
                            'product_id' => (int) $r['id'],
                            'name'       => (string) $r['name'],
                            'stock'      => (int) $r['stock'],
                        ],
                        $lowStock->fetchAll()
                    ),
                ],
            ],
        ];
    }

    /** 商品列表 + 库存统计 */
    private static function products(): array
    {
        $rows = db()->query(
            'SELECT p.id, p.name, p.subtitle, p.price, p.status, p.sales, p.created_at,
                    (SELECT COUNT(*) FROM cards c WHERE c.product_id = p.id AND c.status = 0) AS unsold,
                    (SELECT COUNT(*) FROM cards c WHERE c.product_id = p.id AND c.status = 1) AS locked,
                    (SELECT COUNT(*) FROM cards c WHERE c.product_id = p.id AND c.status = 2) AS sold,
                    (SELECT COUNT(*) FROM cards c WHERE c.product_id = p.id AND c.activated_at IS NOT NULL) AS activated
             FROM products p
             ORDER BY p.sort_order ASC, p.id ASC'
        )->fetchAll();

        return [
            'code' => 0,
            'msg'  => 'ok',
            'data' => [
                'total' => count($rows),
                'items' => array_map(static fn (array $r): array => [
                    'product_id' => (int) $r['id'],
                    'name'       => (string) $r['name'],
                    'subtitle'   => (string) $r['subtitle'],
                    'price'      => round((float) $r['price'], 2),
                    'status'     => (int) $r['status'] === 1 ? 'on_shelf' : 'off_shelf',
                    'sales'      => (int) $r['sales'],
                    'stock'      => [
                        'unsold'    => (int) $r['unsold'],
                        'locked'    => (int) $r['locked'],
                        'sold'      => (int) $r['sold'],
                        'activated' => (int) $r['activated'],
                    ],
                    'created_at' => $r['created_at'],
                ], $rows),
            ],
        ];
    }

    /** 卡密列表 */
    private static function cards(array $params): array
    {
        $pdo = db();

        $where  = 'WHERE 1=1';
        $bind   = [];

        $productId = (int) ($params['product_id'] ?? 0);
        if ($productId > 0) {
            $where .= ' AND c.product_id = ?';
            $bind[] = $productId;
        }

        $status = (string) ($params['status'] ?? '');
        if ($status !== '' && in_array($status, ['0', '1', '2', 'unsold', 'locked', 'sold'], true)) {
            $where .= ' AND c.status = ?';
            $bind[] = self::statusToInt($status);
        }

        $activated = (string) ($params['activated'] ?? '');
        if ($activated === '1' || $activated === 'true') {
            $where .= ' AND c.activated_at IS NOT NULL';
        } elseif ($activated === '0' || $activated === 'false') {
            $where .= ' AND c.activated_at IS NULL';
        }

        $keyword = trim((string) ($params['q'] ?? ''));
        if ($keyword !== '') {
            $where .= ' AND (c.card_code LIKE ? OR c.note LIKE ? OR c.machine_code LIKE ?)';
            $like = '%' . $keyword . '%';
            $bind[] = $like;
            $bind[] = $like;
            $bind[] = $like;
        }

        $orderNo = trim((string) ($params['order_no'] ?? ''));
        if ($orderNo !== '') {
            $where .= ' AND o.order_no = ?';
            $bind[] = $orderNo;
        }

        foreach ([['date_from', '>='], ['date_to', '<=']] as [$key, $op]) {
            $value = trim((string) ($params[$key] ?? ''));
            if ($value !== '') {
                $where .= " AND c.created_at {$op} ?";
                $bind[] = self::normalizeDate($value, $op === '<=');
            }
        }

        $sort = (string) ($params['sort'] ?? 'id_desc');
        $orderBy = [
            'id_desc'      => 'c.id DESC',
            'id_asc'       => 'c.id ASC',
            'created_desc' => 'c.created_at DESC, c.id DESC',
            'sold_desc'    => 'c.sold_at DESC, c.id DESC',
            'calls_desc'   => 'call_count DESC, c.id DESC',
        ][$sort] ?? 'c.id DESC';

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM cards c LEFT JOIN orders o ON o.id = c.order_id {$where}");
        $countStmt->execute($bind);
        $total = (int) $countStmt->fetchColumn();

        [$page, $pageSize, $offset] = self::paging($params, $total);

        $sql = "SELECT c.*, p.name AS product_name, o.order_no,
                       (SELECT COUNT(*) FROM api_logs l WHERE l.scope = 'card' AND l.card_code = c.card_code) AS call_count,
                       (SELECT COUNT(*) FROM api_logs l WHERE l.scope = 'card' AND l.card_code = c.card_code AND l.action = 'activate') AS activate_calls,
                       (SELECT MAX(created_at) FROM api_logs l WHERE l.scope = 'card' AND l.card_code = c.card_code) AS last_call_at
                FROM cards c
                LEFT JOIN products p ON p.id = c.product_id
                LEFT JOIN orders o ON o.id = c.order_id
                {$where}
                ORDER BY {$orderBy}
                LIMIT {$pageSize} OFFSET {$offset}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($bind);

        return [
            'code' => 0,
            'msg'  => 'ok',
            'data' => [
                'items' => array_map([self::class, 'formatCardRow'], $stmt->fetchAll()),
                'pagination' => [
                    'page'      => $page,
                    'page_size' => $pageSize,
                    'total'     => $total,
                    'pages'     => (int) ceil($total / $pageSize),
                ],
            ],
        ];
    }

    /** 单张卡密详情（含核销调用次数与最近调用记录） */
    private static function cardDetail(array $params): array
    {
        $pdo  = db();
        $card = self::findCard($params);

        if (!$card) {
            return ['code' => 404, 'msg' => '卡密不存在'];
        }

        $code = (string) $card['card_code'];

        $countStmt = $pdo->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN action = 'verify' THEN 1 ELSE 0 END) AS verify_calls,
                    SUM(CASE WHEN action = 'activate' THEN 1 ELSE 0 END) AS activate_calls,
                    SUM(CASE WHEN result = '0' THEN 1 ELSE 0 END) AS success_calls,
                    MAX(created_at) AS last_call_at
             FROM api_logs WHERE scope = 'card' AND card_code = ?"
        );
        $countStmt->execute([$code]);
        $calls = $countStmt->fetch() ?: [];

        $logStmt = $pdo->prepare(
            "SELECT id, ip, action, result, message, created_at
             FROM api_logs WHERE scope = 'card' AND card_code = ?
             ORDER BY id DESC LIMIT 20"
        );
        $logStmt->execute([$code]);

        $order = null;
        if (!empty($card['order_id'])) {
            $oStmt = $pdo->prepare('SELECT id, order_no, contact, status, pay_amount, created_at, paid_at FROM orders WHERE id = ?');
            $oStmt->execute([(int) $card['order_id']]);
            $order = $oStmt->fetch() ?: null;
        }

        $data = self::formatCardRow($card);
        $data['calls'] = [
            'total'          => (int) ($calls['total'] ?? 0),
            'verify'         => (int) ($calls['verify_calls'] ?? 0),
            'activate'       => (int) ($calls['activate_calls'] ?? 0),
            'success'        => (int) ($calls['success_calls'] ?? 0),
            'last_call_at'   => $calls['last_call_at'] ?? null,
            'recent_logs'    => array_map(static fn (array $l): array => [
                'id'         => (int) $l['id'],
                'ip'         => (string) $l['ip'],
                'action'     => (string) $l['action'],
                'result'     => (string) $l['result'],
                'message'    => (string) $l['message'],
                'created_at' => (string) $l['created_at'],
            ], $logStmt->fetchAll()),
        ];
        $data['order'] = $order === null ? null : [
            'order_no'   => (string) $order['order_no'],
            'contact'    => (string) $order['contact'],
            'status'     => self::orderStatusName((int) $order['status']),
            'pay_amount' => round((float) $order['pay_amount'], 2),
            'created_at' => $order['created_at'],
            'paid_at'    => $order['paid_at'],
        ];

        return ['code' => 0, 'msg' => 'ok', 'data' => $data];
    }

    /** 某张卡密的核销调用明细 */
    private static function cardLogs(array $params): array
    {
        $cardCode = trim((string) ($params['card_code'] ?? ''));
        if ($cardCode === '') {
            return ['code' => 400, 'msg' => '缺少 card_code 参数'];
        }

        $pdo = db();
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM api_logs WHERE scope = 'card' AND card_code = ?");
        $countStmt->execute([$cardCode]);
        $total = (int) $countStmt->fetchColumn();

        [$page, $pageSize, $offset] = self::paging($params, $total);

        $stmt = $pdo->prepare(
            "SELECT id, ip, action, result, message, created_at
             FROM api_logs WHERE scope = 'card' AND card_code = ?
             ORDER BY id DESC LIMIT {$pageSize} OFFSET {$offset}"
        );
        $stmt->execute([$cardCode]);

        return [
            'code' => 0,
            'msg'  => 'ok',
            'data' => [
                'card_code'  => $cardCode,
                'items'      => array_map(static fn (array $l): array => [
                    'id'         => (int) $l['id'],
                    'ip'         => (string) $l['ip'],
                    'action'     => (string) $l['action'],
                    'result'     => (string) $l['result'],
                    'message'    => (string) $l['message'],
                    'created_at' => (string) $l['created_at'],
                ], $stmt->fetchAll()),
                'pagination' => [
                    'page'      => $page,
                    'page_size' => $pageSize,
                    'total'     => $total,
                    'pages'     => (int) ceil($total / $pageSize),
                ],
            ],
        ];
    }

    /** 订单列表 */
    private static function orders(array $params): array
    {
        $pdo   = db();
        $where = 'WHERE 1=1';
        $bind  = [];

        $status = (string) ($params['status'] ?? '');
        if ($status !== '' && in_array($status, ['0', '1', '2', '3', 'pending', 'paid', 'cancelled', 'refunded'], true)) {
            $where .= ' AND o.status = ?';
            $bind[] = self::orderStatusInt($status);
        }

        $keyword = trim((string) ($params['q'] ?? ''));
        if ($keyword !== '') {
            $where .= ' AND (o.order_no LIKE ? OR o.contact LIKE ? OR o.trade_no LIKE ?)';
            $like = '%' . $keyword . '%';
            $bind[] = $like;
            $bind[] = $like;
            $bind[] = $like;
        }

        $userId = (int) ($params['user_id'] ?? 0);
        if ($userId > 0) {
            $where .= ' AND o.user_id = ?';
            $bind[] = $userId;
        }

        foreach ([['date_from', '>='], ['date_to', '<=']] as [$key, $op]) {
            $value = trim((string) ($params[$key] ?? ''));
            if ($value !== '') {
                $where .= " AND o.created_at {$op} ?";
                $bind[] = self::normalizeDate($value, $op === '<=');
            }
        }

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM orders o {$where}");
        $countStmt->execute($bind);
        $total = (int) $countStmt->fetchColumn();

        [$page, $pageSize, $offset] = self::paging($params, $total);

        $stmt = $pdo->prepare(
            "SELECT o.*, u.email AS user_email,
                    (SELECT GROUP_CONCAT(product_name, '、') FROM order_items oi WHERE oi.order_id = o.id) AS item_names,
                    (SELECT COALESCE(SUM(quantity), 0) FROM order_items oi WHERE oi.order_id = o.id) AS item_qty,
                    (SELECT COUNT(*) FROM cards c WHERE c.order_id = o.id) AS card_count
             FROM orders o
             LEFT JOIN users u ON u.id = o.user_id
             {$where}
             ORDER BY o.id DESC
             LIMIT {$pageSize} OFFSET {$offset}"
        );
        $stmt->execute($bind);

        return [
            'code' => 0,
            'msg'  => 'ok',
            'data' => [
                'items'      => array_map([self::class, 'formatOrderRow'], $stmt->fetchAll()),
                'pagination' => [
                    'page'      => $page,
                    'page_size' => $pageSize,
                    'total'     => $total,
                    'pages'     => (int) ceil($total / $pageSize),
                ],
            ],
        ];
    }

    /** 订单详情 */
    private static function orderDetail(array $params): array
    {
        $pdo   = db();
        $where = '';
        $bind  = [];

        $orderNo = trim((string) ($params['order_no'] ?? ''));
        $orderId = (int) ($params['id'] ?? 0);

        if ($orderNo !== '') {
            $where = 'WHERE o.order_no = ?';
            $bind[] = $orderNo;
        } elseif ($orderId > 0) {
            $where = 'WHERE o.id = ?';
            $bind[] = $orderId;
        } else {
            return ['code' => 400, 'msg' => '缺少 order_no 或 id 参数'];
        }

        $stmt = $pdo->prepare(
            "SELECT o.*, u.email AS user_email,
                    (SELECT GROUP_CONCAT(product_name, '、') FROM order_items oi WHERE oi.order_id = o.id) AS item_names,
                    (SELECT COALESCE(SUM(quantity), 0) FROM order_items oi WHERE oi.order_id = o.id) AS item_qty,
                    (SELECT COUNT(*) FROM cards c WHERE c.order_id = o.id) AS card_count
             FROM orders o
             LEFT JOIN users u ON u.id = o.user_id
             {$where}
             LIMIT 1"
        );
        $stmt->execute($bind);
        $order = $stmt->fetch();

        if (!$order) {
            return ['code' => 404, 'msg' => '订单不存在'];
        }

        $orderId = (int) $order['id'];

        $itemStmt = $pdo->prepare('SELECT * FROM order_items WHERE order_id = ? ORDER BY id');
        $itemStmt->execute([$orderId]);

        $cardStmt = $pdo->prepare(
            'SELECT c.*, p.name AS product_name,
                    (SELECT COUNT(*) FROM api_logs l WHERE l.scope = \'card\' AND l.card_code = c.card_code) AS call_count
             FROM cards c
             LEFT JOIN products p ON p.id = c.product_id
             WHERE c.order_id = ?
             ORDER BY c.id'
        );
        $cardStmt->execute([$orderId]);

        $data = self::formatOrderRow($order);
        $data['items'] = array_map(static fn (array $r): array => [
            'product_id'   => $r['product_id'] === null ? null : (int) $r['product_id'],
            'product_name' => (string) $r['product_name'],
            'unit_price'   => round((float) $r['unit_price'], 2),
            'quantity'     => (int) $r['quantity'],
            'subtotal'     => round((float) $r['subtotal'], 2),
        ], $itemStmt->fetchAll());
        $data['cards'] = array_map([self::class, 'formatCardRow'], $cardStmt->fetchAll());

        return ['code' => 0, 'msg' => 'ok', 'data' => $data];
    }

    /** 优惠码列表 */
    private static function coupons(): array
    {
        $rows = db()->query('SELECT * FROM coupons ORDER BY id ASC')->fetchAll();

        return [
            'code' => 0,
            'msg'  => 'ok',
            'data' => [
                'total' => count($rows),
                'items' => array_map(static fn (array $r): array => [
                    'id'         => (int) $r['id'],
                    'code'       => (string) $r['code'],
                    'type'       => (string) $r['type'],
                    'value'      => round((float) $r['value'], 2),
                    'min_amount' => round((float) $r['min_amount'], 2),
                    'max_uses'   => (int) $r['max_uses'],
                    'used_count' => (int) $r['used_count'],
                    'status'     => (int) $r['status'] === 1 ? 'enabled' : 'disabled',
                    'expire_at'  => $r['expire_at'],
                    'created_at' => $r['created_at'],
                ], $rows),
            ],
        ];
    }

    /** API 调用日志 */
    private static function logs(array $params): array
    {
        $pdo   = db();
        $where = 'WHERE 1=1';
        $bind  = [];

        $scope = (string) ($params['scope'] ?? 'all');
        if (in_array($scope, ['card', 'manage'], true)) {
            $where .= ' AND scope = ?';
            $bind[] = $scope;
        }

        $action = trim((string) ($params['filter_action'] ?? ''));
        if ($action !== '') {
            $where .= ' AND action = ?';
            $bind[] = $action;
        }

        $cardCode = trim((string) ($params['card_code'] ?? ''));
        if ($cardCode !== '') {
            $where .= ' AND card_code = ?';
            $bind[] = $cardCode;
        }

        $ip = trim((string) ($params['ip'] ?? ''));
        if ($ip !== '') {
            $where .= ' AND ip = ?';
            $bind[] = $ip;
        }

        $result = (string) ($params['result'] ?? '');
        if ($result !== '') {
            $where .= ' AND result = ?';
            $bind[] = $result;
        }

        foreach ([['date_from', '>='], ['date_to', '<=']] as [$key, $op]) {
            $value = trim((string) ($params[$key] ?? ''));
            if ($value !== '') {
                $where .= " AND created_at {$op} ?";
                $bind[] = self::normalizeDate($value, $op === '<=');
            }
        }

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM api_logs {$where}");
        $countStmt->execute($bind);
        $total = (int) $countStmt->fetchColumn();

        [$page, $pageSize, $offset] = self::paging($params, $total);

        $stmt = $pdo->prepare(
            "SELECT * FROM api_logs {$where} ORDER BY id DESC LIMIT {$pageSize} OFFSET {$offset}"
        );
        $stmt->execute($bind);

        return [
            'code' => 0,
            'msg'  => 'ok',
            'data' => [
                'items'      => array_map(static fn (array $l): array => [
                    'id'         => (int) $l['id'],
                    'scope'      => (string) ($l['scope'] ?? 'card'),
                    'ip'         => (string) $l['ip'],
                    'action'     => (string) $l['action'],
                    'card_code'  => (string) $l['card_code'],
                    'result'     => (string) $l['result'],
                    'message'    => (string) $l['message'],
                    'detail'     => (string) ($l['detail'] ?? ''),
                    'created_at' => (string) $l['created_at'],
                ], $stmt->fetchAll()),
                'pagination' => [
                    'page'      => $page,
                    'page_size' => $pageSize,
                    'total'     => $total,
                    'pages'     => (int) ceil($total / $pageSize),
                ],
            ],
        ];
    }

    /* ============================================================
     * 写操作：卡密
     * ============================================================ */

    /** 批量生成卡密 */
    private static function cardCreate(array $params): array
    {
        $pdo = db();
        $product = self::findProduct((int) ($params['product_id'] ?? 0));
        if (!$product) {
            return ['code' => 404, 'msg' => '商品不存在'];
        }

        $count  = max(1, min(1000, (int) ($params['count'] ?? 10)));
        $length = max(8, min(32, (int) ($params['length'] ?? 16)));
        $prefix = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($params['prefix'] ?? '')) ?? '';
        $note   = mb_substr(trim((string) ($params['note'] ?? '')), 0, 100);

        $stmt = $pdo->prepare(
            'INSERT OR IGNORE INTO cards (product_id, card_code, note, status, created_at)
             VALUES (?, ?, ?, 0, ?)'
        );

        $created = [];
        $attempts = 0;
        $pdo->beginTransaction();
        try {
            while (count($created) < $count && $attempts < $count * 3) {
                $attempts++;
                $body = implode('-', str_split(random_string($length), 4));
                $code = $prefix !== '' ? $prefix . '-' . $body : $body;

                $stmt->execute([(int) $product['id'], $code, $note, now()]);
                if ($stmt->rowCount() > 0) {
                    $created[] = $code;
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'code' => 0,
            'msg'  => '已生成 ' . count($created) . ' 条卡密',
            'data' => [
                'product_id' => (int) $product['id'],
                'product'    => (string) $product['name'],
                'created'    => count($created),
                'card_codes' => $created,
            ],
        ];
    }

    /** 批量导入卡密 */
    private static function cardImport(array $params): array
    {
        $pdo = db();
        $product = self::findProduct((int) ($params['product_id'] ?? 0));
        if (!$product) {
            return ['code' => 404, 'msg' => '商品不存在'];
        }

        $raw = $params['codes'] ?? '';
        if (is_array($raw)) {
            $lines = array_map('strval', $raw);
        } else {
            $lines = preg_split('/\r\n|\r|\n/', (string) $raw) ?: [];
        }

        $note = mb_substr(trim((string) ($params['note'] ?? '')), 0, 100);

        $stmt = $pdo->prepare(
            'INSERT OR IGNORE INTO cards (product_id, card_code, note, status, created_at)
             VALUES (?, ?, ?, 0, ?)'
        );

        $inserted = [];
        $skipped  = [];
        $pdo->beginTransaction();
        try {
            foreach ($lines as $line) {
                $line = trim((string) $line);
                if ($line === '') {
                    continue;
                }

                // 支持「卡密----备注」「卡密<TAB>备注」「卡密,备注」
                $cardNote = $note;
                if (str_contains($line, '----')) {
                    [$code, $extra] = explode('----', $line, 2);
                    $code     = trim($code);
                    $cardNote = trim($extra) !== '' ? trim($extra) : $note;
                } elseif (str_contains($line, "\t")) {
                    [$code, $extra] = explode("\t", $line, 2);
                    $code     = trim($code);
                    $cardNote = trim($extra) !== '' ? trim($extra) : $note;
                } elseif (str_contains($line, ',')) {
                    [$code, $extra] = explode(',', $line, 2);
                    $code     = trim($code);
                    $cardNote = trim($extra) !== '' ? trim($extra) : $note;
                } else {
                    $code = $line;
                }

                if ($code === '' || mb_strlen($code) > 200) {
                    $skipped[] = $line;
                    continue;
                }

                $stmt->execute([(int) $product['id'], $code, mb_substr($cardNote, 0, 100), now()]);
                if ($stmt->rowCount() > 0) {
                    $inserted[] = $code;
                } else {
                    $skipped[] = $code;   // 重复
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'code' => 0,
            'msg'  => '导入完成：成功 ' . count($inserted) . ' 条，跳过 ' . count($skipped) . ' 条',
            'data' => [
                'product_id' => (int) $product['id'],
                'product'    => (string) $product['name'],
                'inserted'   => count($inserted),
                'skipped'    => count($skipped),
                'card_codes' => array_slice($inserted, 0, 200),
                'skipped_codes' => array_slice($skipped, 0, 200),
            ],
        ];
    }

    /** 修改卡密（备注 / 恢复未售 / 标记已售） */
    private static function cardUpdate(array $params): array
    {
        $pdo  = db();
        $card = self::findCard($params);
        if (!$card) {
            return ['code' => 404, 'msg' => '卡密不存在'];
        }

        $sets   = [];
        $bind   = [];
        $changes = [];

        if (array_key_exists('note', $params)) {
            $sets[]   = 'note = ?';
            $bind[]   = mb_substr(trim((string) $params['note']), 0, 100);
            $changes['note'] = $bind[count($bind) - 1];
        }

        $status = (string) ($params['status'] ?? '');
        if ($status !== '') {
            $target = self::statusToInt($status);
            if ($target === null) {
                return ['code' => 400, 'msg' => 'status 只能是 0(未售) / 2(已售) 或 unsold / sold'];
            }
            if ($target === 0) {
                // 恢复未售：同时清掉订单归属、售出时间与核销信息
                $sets[] = "status = 0, order_id = NULL, sold_at = NULL, activated_at = NULL, machine_code = '', activate_ip = ''";
                $changes['status'] = 'unsold';
            } else {
                $sets[] = 'status = 2';
                if (empty($card['sold_at'])) {
                    $sets[] = 'sold_at = ?';
                    $bind[] = now();
                }
                $changes['status'] = 'sold';
            }
        }

        if ($sets === []) {
            return ['code' => 400, 'msg' => '没有可更新的字段（支持 note / status）'];
        }

        $bind[] = (int) $card['id'];
        $pdo->prepare('UPDATE cards SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($bind);

        $fresh = self::findCard(['id' => (int) $card['id']]);

        return [
            'code' => 0,
            'msg'  => '卡密已更新',
            'data' => array_merge(self::formatCardRow($fresh ?? $card), ['changes' => $changes]),
        ];
    }

    /** 删除卡密 */
    private static function cardDelete(array $params): array
    {
        $pdo   = db();
        $force = (string) ($params['force'] ?? '0') === '1';

        $ids   = self::intList($params['ids'] ?? []);
        $codes = self::stringList($params['card_codes'] ?? ($params['codes'] ?? []));

        if ($ids === [] && $codes === []) {
            return ['code' => 400, 'msg' => '缺少 ids 或 card_codes 参数'];
        }

        $where = [];
        $bind  = [];
        if ($ids !== []) {
            $where[] = 'id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $bind = array_merge($bind, $ids);
        }
        if ($codes !== []) {
            $where[] = 'card_code IN (' . implode(',', array_fill(0, count($codes), '?')) . ')';
            $bind = array_merge($bind, $codes);
        }
        $whereSql = '(' . implode(' OR ', $where) . ')';

        // 先查出来，方便返回被跳过的那部分
        $found = $pdo->prepare("SELECT id, card_code, status FROM cards WHERE {$whereSql}");
        $found->execute($bind);
        $rows = $found->fetchAll();

        if ($rows === []) {
            return ['code' => 404, 'msg' => '没有匹配的卡密'];
        }

        $deletable = [];
        $skipped   = [];
        foreach ($rows as $row) {
            $status = (int) $row['status'];
            if ($status === 0 || $force) {
                $deletable[] = (int) $row['id'];
            } else {
                $skipped[] = [
                    'card_code' => (string) $row['card_code'],
                    'status'    => self::statusName($status),
                ];
            }
        }

        $deleted = 0;
        if ($deletable !== []) {
            $placeholders = implode(',', array_fill(0, count($deletable), '?'));
            $stmt = $pdo->prepare("DELETE FROM cards WHERE id IN ({$placeholders})");
            $stmt->execute($deletable);
            $deleted = $stmt->rowCount();
        }

        return [
            'code' => 0,
            'msg'  => '已删除 ' . $deleted . ' 条卡密' . ($skipped !== [] ? '，跳过 ' . count($skipped) . ' 条（已售或锁定中）' : ''),
            'data' => [
                'deleted' => $deleted,
                'skipped' => $skipped,
                'force'   => $force,
            ],
        ];
    }

    /** 强制激活（管理员操作，不受「必须已售」限制） */
    private static function cardActivate(array $params): array
    {
        $pdo  = db();
        $card = self::findCard($params);
        if (!$card) {
            return ['code' => 404, 'msg' => '卡密不存在'];
        }

        $machineCode = trim((string) ($params['machine_code'] ?? ''));
        if (mb_strlen($machineCode) > 120) {
            return ['code' => 400, 'msg' => 'machine_code 过长'];
        }

        $strict = (string) ($params['strict'] ?? '0') === '1';
        if ($strict && !empty($card['activated_at'])) {
            $bound = (string) $card['machine_code'];
            if ($bound !== '' && $machineCode !== '' && !hash_equals($bound, $machineCode)) {
                return ['code' => 409, 'msg' => '该卡密已在其它设备激活'];
            }
        }

        $ip = client_ip();
        $pdo->prepare(
            'UPDATE cards SET activated_at = ?, machine_code = ?, activate_ip = ? WHERE id = ?'
        )->execute([now(), $machineCode, $ip, (int) $card['id']]);

        $fresh = self::findCard(['id' => (int) $card['id']]);

        return [
            'code' => 0,
            'msg'  => '激活成功',
            'data' => self::formatCardRow($fresh ?? $card),
        ];
    }

    /** 取消激活（可重新激活） */
    private static function cardDeactivate(array $params): array
    {
        $pdo  = db();
        $card = self::findCard($params);
        if (!$card) {
            return ['code' => 404, 'msg' => '卡密不存在'];
        }

        $pdo->prepare(
            "UPDATE cards SET activated_at = NULL, machine_code = '', activate_ip = '' WHERE id = ?"
        )->execute([(int) $card['id']]);

        $fresh = self::findCard(['id' => (int) $card['id']]);

        return [
            'code' => 0,
            'msg'  => '已取消激活',
            'data' => self::formatCardRow($fresh ?? $card),
        ];
    }

    /* ============================================================
     * 写操作：订单
     * ============================================================ */

    private static function orderCancel(array $params): array
    {
        $order = self::findOrder($params);
        if (!$order) {
            return ['code' => 404, 'msg' => '订单不存在'];
        }
        if ((int) $order['status'] !== 0) {
            return ['code' => 422, 'msg' => '只有待支付订单可以取消'];
        }

        $ok = OrderService::cancel((string) $order['order_no']);
        if (!$ok) {
            return ['code' => 422, 'msg' => '取消失败，订单状态可能已变化'];
        }

        return [
            'code' => 0,
            'msg'  => '订单已取消，锁定的卡密已释放',
            'data' => ['order_no' => (string) $order['order_no']],
        ];
    }

    private static function orderMarkPaid(array $params): array
    {
        $order = self::findOrder($params);
        if (!$order) {
            return ['code' => 404, 'msg' => '订单不存在'];
        }
        if ((int) $order['status'] === 1) {
            return ['code' => 0, 'msg' => '订单已是已支付状态', 'data' => ['order_no' => (string) $order['order_no'], 'already' => true]];
        }
        if ((int) $order['status'] !== 0) {
            return ['code' => 422, 'msg' => '只有待支付订单可以确认支付'];
        }

        $tradeNo = trim((string) ($params['trade_no'] ?? ''));
        if ($tradeNo === '') {
            $tradeNo = 'MANUAL-' . date('YmdHis');
        }
        $payType = trim((string) ($params['pay_type'] ?? 'manual'));
        if ($payType === '') {
            $payType = 'manual';
        }

        $result = OrderService::markPaid(
            (string) $order['order_no'],
            $tradeNo,
            $payType,
            (float) $order['pay_amount']
        );

        if (!$result['ok']) {
            return ['code' => 422, 'msg' => (string) ($result['message'] ?? '支付确认失败')];
        }

        return [
            'code' => 0,
            'msg'  => '订单已确认支付并完成发卡',
            'data' => [
                'order_no' => (string) $order['order_no'],
                'trade_no' => $tradeNo,
                'cards'    => array_map(
                    static fn (array $c): string => (string) $c['card_code'],
                    OrderService::cards((int) $order['id'])
                ),
            ],
        ];
    }

    private static function orderRefund(array $params): array
    {
        $order = self::findOrder($params);
        if (!$order) {
            return ['code' => 404, 'msg' => '订单不存在'];
        }
        if ((int) $order['status'] !== 1) {
            return ['code' => 422, 'msg' => '只有已支付订单可以标记退款'];
        }

        OrderService::refund((string) $order['order_no']);

        return [
            'code' => 0,
            'msg'  => '订单已标记为已退款（卡密保持已售，资金需在支付平台人工处理）',
            'data' => ['order_no' => (string) $order['order_no']],
        ];
    }

    /* ============================================================
     * 写操作：优惠码
     * ============================================================ */

    private static function couponCreate(array $params): array
    {
        $pdo  = db();
        $code = strtoupper(trim((string) ($params['code'] ?? '')));
        if ($code === '' || !preg_match('/^[A-Z0-9_-]{2,32}$/', $code)) {
            return ['code' => 400, 'msg' => 'code 需为 2-32 位字母、数字、下划线或连字符'];
        }

        $exists = $pdo->prepare('SELECT id FROM coupons WHERE UPPER(code) = ?');
        $exists->execute([$code]);
        if ($exists->fetch()) {
            return ['code' => 409, 'msg' => '优惠码已存在'];
        }

        $type = strtolower(trim((string) ($params['type'] ?? 'fixed')));
        if (!in_array($type, ['fixed', 'percent'], true)) {
            return ['code' => 400, 'msg' => 'type 只能是 fixed 或 percent'];
        }

        $value = (float) ($params['value'] ?? 0);
        if ($value <= 0) {
            return ['code' => 400, 'msg' => 'value 必须大于 0'];
        }
        if ($type === 'percent' && $value > 99) {
            return ['code' => 400, 'msg' => 'percent 类型的 value 表示折扣率（1-99），如 88 表示 8.8 折'];
        }

        $minAmount = max(0.0, (float) ($params['min_amount'] ?? 0));
        $maxUses   = max(0, (int) ($params['max_uses'] ?? 0));
        $expireAt  = trim((string) ($params['expire_at'] ?? ''));
        if ($expireAt !== '') {
            $expireAt = self::normalizeDate($expireAt, true);
        }

        $pdo->prepare(
            'INSERT INTO coupons (code, type, value, min_amount, max_uses, used_count, status, expire_at, created_at)
             VALUES (?, ?, ?, ?, ?, 0, 1, ?, ?)'
        )->execute([$code, $type, $value, $minAmount, $maxUses, $expireAt !== '' ? $expireAt : null, now()]);

        return [
            'code' => 0,
            'msg'  => '优惠码已创建',
            'data' => [
                'id'         => (int) $pdo->lastInsertId(),
                'code'       => $code,
                'type'       => $type,
                'value'      => round($value, 2),
                'min_amount' => round($minAmount, 2),
                'max_uses'   => $maxUses,
                'expire_at'  => $expireAt !== '' ? $expireAt : null,
            ],
        ];
    }

    private static function couponToggle(array $params): array
    {
        $pdo  = db();
        $code = strtoupper(trim((string) ($params['code'] ?? '')));
        $id   = (int) ($params['id'] ?? 0);

        if ($code === '' && $id <= 0) {
            return ['code' => 400, 'msg' => '缺少 code 或 id 参数'];
        }

        $row = null;
        if ($code !== '') {
            $stmt = $pdo->prepare('SELECT * FROM coupons WHERE UPPER(code) = ?');
            $stmt->execute([$code]);
            $row = $stmt->fetch();
        } else {
            $stmt = $pdo->prepare('SELECT * FROM coupons WHERE id = ?');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
        }

        if (!$row) {
            return ['code' => 404, 'msg' => '优惠码不存在'];
        }

        $target = (string) ($params['status'] ?? '');
        $newStatus = $target !== ''
            ? ((int) $target === 1 ? 1 : 0)
            : ((int) $row['status'] === 1 ? 0 : 1);

        $pdo->prepare('UPDATE coupons SET status = ? WHERE id = ?')->execute([$newStatus, (int) $row['id']]);

        return [
            'code' => 0,
            'msg'  => $newStatus === 1 ? '优惠码已启用' : '优惠码已停用',
            'data' => [
                'id'     => (int) $row['id'],
                'code'   => (string) $row['code'],
                'status' => $newStatus === 1 ? 'enabled' : 'disabled',
            ],
        ];
    }

    /* ============================================================
     * 辅助
     * ============================================================ */

    /**
     * 统一出口：写日志并组装响应
     * @param array<string,mixed>|null $data
     * @param array<string,mixed> $params
     * @return array{code:int,msg:string,data?:array<string,mixed>}
     */
    private static function respond(
        int $code,
        string $msg,
        string $action,
        string $cardCode,
        string $ip,
        array $params = [],
        ?array $data = null
    ): array {
        try {
            $detail = $params;
            unset($detail['api_key'], $detail['apikey']);

            db()->prepare(
                'INSERT INTO api_logs (ip, action, card_code, result, message, scope, detail, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $ip,
                $action,
                mb_substr($cardCode, 0, 200),
                (string) $code,
                mb_substr($msg, 0, 200),
                'manage',
                mb_substr((string) json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 500),
                now(),
            ]);
        } catch (\Throwable $e) {
            error_log('[ManageApi] 写日志失败：' . $e->getMessage());
        }

        $response = ['code' => $code, 'msg' => $msg];
        if ($data !== null) {
            $response['data'] = $data;
        }
        return $response;
    }

    /**
     * 按 card_code 或 id 查找卡密
     * @param array<string,mixed> $params
     * @return array<string,mixed>|null
     */
    private static function findCard(array $params): ?array
    {
        $pdo      = db();
        $cardCode = trim((string) ($params['card_code'] ?? ''));
        $id       = (int) ($params['id'] ?? 0);

        if ($cardCode === '' && $id <= 0) {
            return null;
        }

        $sql = 'SELECT c.*, p.name AS product_name, o.order_no,
                       (SELECT COUNT(*) FROM api_logs l WHERE l.scope = \'card\' AND l.card_code = c.card_code) AS call_count,
                       (SELECT COUNT(*) FROM api_logs l WHERE l.scope = \'card\' AND l.card_code = c.card_code AND l.action = \'activate\') AS activate_calls,
                       (SELECT MAX(created_at) FROM api_logs l WHERE l.scope = \'card\' AND l.card_code = c.card_code) AS last_call_at
                FROM cards c
                LEFT JOIN products p ON p.id = c.product_id
                LEFT JOIN orders o ON o.id = c.order_id
                WHERE ' . ($cardCode !== '' ? 'c.card_code = ?' : 'c.id = ?') . '
                LIMIT 1';

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$cardCode !== '' ? $cardCode : $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    private static function findProduct(int $productId): ?array
    {
        if ($productId <= 0) {
            return null;
        }
        $stmt = db()->prepare('SELECT id, name FROM products WHERE id = ?');
        $stmt->execute([$productId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * 按 order_no 或 id 查找订单
     * @param array<string,mixed> $params
     * @return array<string,mixed>|null
     */
    private static function findOrder(array $params): ?array
    {
        $orderNo = trim((string) ($params['order_no'] ?? ''));
        $id      = (int) ($params['id'] ?? 0);

        if ($orderNo === '' && $id <= 0) {
            return null;
        }

        $stmt = db()->prepare(
            'SELECT * FROM orders WHERE ' . ($orderNo !== '' ? 'order_no = ?' : 'id = ?') . ' LIMIT 1'
        );
        $stmt->execute([$orderNo !== '' ? $orderNo : $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * 卡密行格式化
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function formatCardRow(array $row): array
    {
        $status = (int) $row['status'];

        return [
            'id'             => (int) $row['id'],
            'card_code'      => (string) $row['card_code'],
            'product_id'     => (int) $row['product_id'],
            'product'        => (string) ($row['product_name'] ?? ''),
            'status'         => self::statusName($status),
            'status_code'    => $status,
            'valid'          => $status === 2,
            'note'           => (string) $row['note'],
            'order_no'       => $row['order_no'] ?? null,
            'created_at'     => $row['created_at'],
            'sold_at'        => $row['sold_at'],
            'activated'      => !empty($row['activated_at']),
            'activated_at'   => $row['activated_at'],
            'machine_code'   => (string) ($row['machine_code'] ?? ''),
            'activate_ip'    => (string) ($row['activate_ip'] ?? ''),
            'call_count'     => (int) ($row['call_count'] ?? 0),
            'activate_calls' => (int) ($row['activate_calls'] ?? 0),
            'last_call_at'   => $row['last_call_at'] ?? null,
        ];
    }

    /**
     * 订单行格式化
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function formatOrderRow(array $row): array
    {
        $status = (int) $row['status'];

        return [
            'id'              => (int) $row['id'],
            'order_no'        => (string) $row['order_no'],
            'status'          => self::orderStatusName($status),
            'status_code'     => $status,
            'contact'         => (string) $row['contact'],
            'user_id'         => $row['user_id'] === null ? null : (int) $row['user_id'],
            'user_email'      => $row['user_email'] ?? null,
            'total_amount'    => round((float) $row['total_amount'], 2),
            'discount_amount' => round((float) $row['discount_amount'], 2),
            'pay_amount'      => round((float) $row['pay_amount'], 2),
            'coupon_code'     => (string) $row['coupon_code'],
            'pay_type'        => (string) $row['pay_type'],
            'trade_no'        => (string) $row['trade_no'],
            'remark'          => (string) $row['remark'],
            'items'           => (string) ($row['item_names'] ?? ''),
            'quantity'        => (int) ($row['item_qty'] ?? 0),
            'card_count'      => (int) ($row['card_count'] ?? 0),
            'created_at'      => $row['created_at'],
            'expire_at'       => $row['expire_at'],
            'paid_at'         => $row['paid_at'],
            'cancelled_at'    => $row['cancelled_at'],
        ];
    }

    /** 卡密状态名 */
    private static function statusName(int $status): string
    {
        return [0 => 'unsold', 1 => 'locked', 2 => 'sold'][$status] ?? 'unknown';
    }

    /** 状态入参（支持数字与英文名）转整数 */
    private static function statusToInt(string $status): ?int
    {
        return [
            '0' => 0, 'unsold' => 0,
            '1' => 1, 'locked' => 1,
            '2' => 2, 'sold'   => 2,
        ][$status] ?? null;
    }

    /** 订单状态名 */
    private static function orderStatusName(int $status): string
    {
        return [0 => 'pending', 1 => 'paid', 2 => 'cancelled', 3 => 'refunded'][$status] ?? 'unknown';
    }

    private static function orderStatusInt(string $status): int
    {
        return [
            '0' => 0, 'pending'   => 0,
            '1' => 1, 'paid'      => 1,
            '2' => 2, 'cancelled' => 2,
            '3' => 3, 'refunded'  => 3,
        ][$status] ?? -1;
    }

    /**
     * 分页参数
     * @param array<string,mixed> $params
     * @return array{0:int,1:int,2:int} [page, pageSize, offset]
     */
    private static function paging(array $params, int $total): array
    {
        $pageSize = (int) ($params['page_size'] ?? 20);
        if ($pageSize <= 0) {
            $pageSize = 20;
        }
        $pageSize = min(self::MAX_PAGE_SIZE, $pageSize);

        $pages = max(1, (int) ceil($total / $pageSize));
        $page  = max(1, (int) ($params['page'] ?? 1));
        $page  = min($pages, $page);

        return [$page, $pageSize, ($page - 1) * $pageSize];
    }

    /** 规范化日期：只给日期时，date_to 自动补到当天 23:59:59 */
    private static function normalizeDate(string $value, bool $endOfDay = false): string
    {
        $value = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return $value . ($endOfDay ? ' 23:59:59' : ' 00:00:00');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value)) {
            return $value . ($endOfDay ? ':59' : ':00');
        }
        return $value;
    }

    /**
     * @param mixed $value
     * @return array<int,int>
     */
    private static function intList($value): array
    {
        if ($value === '' || $value === null) {
            return [];
        }
        if (!is_array($value)) {
            $value = preg_split('/[\s,]+/', (string) $value) ?: [];
        }
        $ids = array_map('intval', $value);
        return array_values(array_filter($ids, static fn (int $v): bool => $v > 0));
    }

    /**
     * @param mixed $value
     * @return array<int,string>
     */
    private static function stringList($value): array
    {
        if ($value === '' || $value === null) {
            return [];
        }
        if (!is_array($value)) {
            $value = preg_split('/[\s,]+/', (string) $value) ?: [];
        }
        $list = array_map(static fn ($v): string => trim((string) $v), $value);
        return array_values(array_filter($list, static fn (string $v): bool => $v !== ''));
    }
}
