<?php
/**
 * 订单服务：下单（锁卡密）、支付确认（发卡）、取消（释放卡密）、退款
 * ------------------------------------------------------------
 * 卡密状态流转：
 *   0 未售  --下单-->  1 已锁定(待支付)  --支付成功-->  2 已售
 *                         \--超时/取消-->  0 未售
 */
declare(strict_types=1);

namespace App\Services;

use App\Database;
use PDO;
use RuntimeException;

final class OrderService
{
    /* ============================================================
     * 查询
     * ============================================================ */

    public static function findByNo(string $orderNo): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM orders WHERE order_no = ?');
        $stmt->execute([$orderNo]);
        $order = $stmt->fetch();
        return $order === false ? null : $order;
    }

    /** @return array<int,array<string,mixed>> */
    public static function items(int $orderId): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM order_items WHERE order_id = ? ORDER BY id');
        $stmt->execute([$orderId]);
        return $stmt->fetchAll();
    }

    /** 订单关联的卡密（支付成功后即用户可查看的内容） */
    public static function cards(int $orderId): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM cards WHERE order_id = ? ORDER BY id');
        $stmt->execute([$orderId]);
        return $stmt->fetchAll();
    }

    /** 某用户的订单总数 */
    public static function countForUser(int $userId): int
    {
        $stmt = Database::pdo()->prepare('SELECT COUNT(*) FROM orders WHERE user_id = ?');
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * 某用户的订单列表（按时间倒序）
     * @return array<int,array<string,mixed>>
     */
    public static function listForUser(int $userId, int $limit = 20, int $offset = 0): array
    {
        $limit  = max(1, min(100, $limit));
        $offset = max(0, $offset);

        $stmt = Database::pdo()->prepare(
            "SELECT o.*,
                    (SELECT GROUP_CONCAT(product_name, '、') FROM order_items oi WHERE oi.order_id = o.id) AS item_names,
                    (SELECT COALESCE(SUM(quantity), 0) FROM order_items oi WHERE oi.order_id = o.id) AS item_qty
             FROM orders o
             WHERE o.user_id = ?
             ORDER BY o.id DESC
             LIMIT {$limit} OFFSET {$offset}"
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    /* ============================================================
     * 访问权限
     * ============================================================ */

    /**
     * 判断当前访问者是否有权查看该订单
     * 规则：订单所属用户本人 / 已登录管理员 / 旧版游客订单且本浏览器持有访问标记
     */
    public static function canAccess(array $order): bool
    {
        $orderNo = (string) $order['order_no'];
        $ownerId = (int) ($order['user_id'] ?? 0);

        if ($ownerId > 0) {
            $user = Auth::user();
            if ($user && (int) $user['id'] === $ownerId) {
                return true;
            }
        } elseif (!empty($_SESSION['order_access'][$orderNo])) {
            return true;   // 兼容升级前无归属的订单
        }

        return !empty($_SESSION['admin_id']);   // 管理员可查看任意订单
    }

    /**
     * 认领历史订单：老数据没有 user_id，若联系方式与当前账号邮箱一致则绑定到该账号
     * @param array<string,mixed> $order
     * @param array<string,mixed> $user
     */
    public static function claimLegacyOrder(array $order, array $user): bool
    {
        if (!empty($order['user_id'])) {
            return false;
        }
        if (strcasecmp((string) $order['contact'], (string) $user['email']) !== 0) {
            return false;
        }

        Database::pdo()->prepare('UPDATE orders SET user_id = ? WHERE id = ? AND user_id IS NULL')
            ->execute([(int) $user['id'], (int) $order['id']]);

        return true;
    }

    /* ============================================================
     * 下单
     * ============================================================ */

    /**
     * 用购物车明细创建订单，并锁定对应数量的卡密
     *
     * @param array<int,array<string,mixed>> $cartRows Cart::detail() 的结果
     * @return array{ok:bool,order_no?:string,message?:string}
     */
    public static function createFromCart(
        array $cartRows,
        string $contact,
        string $couponCode = '',
        string $payType = 'alipay',
        string $remark = '',
        string $clientIp = '',
        ?int $userId = null
    ): array {
        if ($cartRows === []) {
            return ['ok' => false, 'message' => '购物车为空'];
        }
        if (!self::isValidContact($contact)) {
            return ['ok' => false, 'message' => '请填写正确的联系方式（邮箱 / 手机号 / QQ）'];
        }

        $pdo = Database::pdo();
        $pdo->beginTransaction();

        try {
            $now       = now();
            $total     = 0.0;
            $lockIds   = [];   // 需要锁定的卡密 ID
            $itemRows  = [];

            foreach ($cartRows as $row) {
                $productId = (int) $row['id'];
                $qty       = (int) $row['quantity'];
                if ($qty <= 0) {
                    continue;
                }

                // 重新读取商品，避免下单瞬间被改价/下架
                $stmt = $pdo->prepare('SELECT * FROM products WHERE id = ? AND status = 1');
                $stmt->execute([$productId]);
                $product = $stmt->fetch();
                if (!$product) {
                    throw new RuntimeException('商品「' . $row['name'] . '」已下架，请重新选购');
                }

                // 取出可用卡密（status=0）并锁定，防止超卖
                $stmt = $pdo->prepare(
                    'SELECT id FROM cards WHERE product_id = ? AND status = 0 ORDER BY id ASC LIMIT ?'
                );
                $stmt->bindValue(1, $productId, PDO::PARAM_INT);
                $stmt->bindValue(2, $qty, PDO::PARAM_INT);
                $stmt->execute();
                $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

                if (count($ids) < $qty) {
                    throw new RuntimeException(
                        '商品「' . $product['name'] . '」库存不足，当前仅剩 ' . count($ids) . ' 件'
                    );
                }

                $price = (float) $product['price'];
                $subtotal = round($price * $qty, 2);
                $total += $subtotal;

                $itemRows[] = [
                    'product_id'   => $productId,
                    'product_name' => $product['name'],
                    'unit_price'   => $price,
                    'quantity'     => $qty,
                    'subtotal'     => $subtotal,
                ];
                $lockIds = array_merge($lockIds, array_map('intval', $ids));
            }

            if ($itemRows === []) {
                throw new RuntimeException('购物车为空');
            }

            $total = round($total, 2);

            // 优惠码
            $couponId     = null;
            $couponCodeDb = '';
            $discount     = 0.0;
            if ($couponCode !== '') {
                $check = self::checkCoupon($couponCode, $total);
                if (!$check['ok']) {
                    throw new RuntimeException($check['message']);
                }
                $couponId     = (int) $check['coupon']['id'];
                $couponCodeDb = (string) $check['coupon']['code'];
                $discount     = (float) $check['discount'];
            }

            $payAmount = max(0.0, round($total - $discount, 2));

            // 订单超时时间
            $expireMinutes = max(1, (int) setting('order_expire_minutes', '15'));
            $expireAt = date('Y-m-d H:i:s', time() + $expireMinutes * 60);

            $orderNo = generate_order_no();

            $stmt = $pdo->prepare(
                'INSERT INTO orders
                 (order_no, user_id, contact, total_amount, discount_amount, pay_amount, coupon_id, coupon_code,
                  status, pay_type, remark, client_ip, created_at, expire_at)
                 VALUES
                 (:order_no, :user_id, :contact, :total, :discount, :pay, :coupon_id, :coupon_code,
                  0, :pay_type, :remark, :ip, :created_at, :expire_at)'
            );
            $stmt->execute([
                ':order_no'    => $orderNo,
                ':user_id'     => $userId,
                ':contact'     => $contact,
                ':total'       => $total,
                ':discount'    => $discount,
                ':pay'         => $payAmount,
                ':coupon_id'   => $couponId,
                ':coupon_code' => $couponCodeDb,
                ':pay_type'    => $payType,
                ':remark'      => mb_substr($remark, 0, 200),
                ':ip'          => $clientIp,
                ':created_at'  => $now,
                ':expire_at'   => $expireAt,
            ]);
            $orderId = (int) $pdo->lastInsertId();

            // 订单明细
            $itemStmt = $pdo->prepare(
                'INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, subtotal)
                 VALUES (:order_id, :product_id, :product_name, :unit_price, :quantity, :subtotal)'
            );
            foreach ($itemRows as $item) {
                $itemStmt->execute([
                    ':order_id'     => $orderId,
                    ':product_id'   => $item['product_id'],
                    ':product_name' => $item['product_name'],
                    ':unit_price'   => $item['unit_price'],
                    ':quantity'     => $item['quantity'],
                    ':subtotal'     => $item['subtotal'],
                ]);
            }

            // 锁定卡密
            $placeholders = implode(',', array_fill(0, count($lockIds), '?'));
            $lockStmt = $pdo->prepare(
                "UPDATE cards SET status = 1, order_id = ?
                 WHERE status = 0 AND id IN ({$placeholders})"
            );
            $lockStmt->execute(array_merge([$orderId], $lockIds));

            // 锁定数量与预期不符（并发下被其他订单抢占）时回滚
            if ($lockStmt->rowCount() !== count($lockIds)) {
                throw new RuntimeException('手慢了，部分商品刚刚被其他订单抢购，请重新下单');
            }

            $pdo->commit();

            // 0 元订单（优惠码全额抵扣）直接完成
            if ($payAmount <= 0) {
                self::markPaid($orderNo, 'FREE-' . $orderNo, 'sandbox', 0.0);
            }

            return ['ok' => true, 'order_no' => $orderNo];
        } catch (RuntimeException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[OrderService::createFromCart] ' . $e->getMessage());
            return ['ok' => false, 'message' => '下单失败，请稍后重试'];
        }
    }

    /* ============================================================
     * 支付确认 / 发卡
     * ============================================================ */

    /**
     * 标记订单为已支付并完成发卡（幂等：重复调用不会重复发卡）
     *
     * @return array{ok:bool,message?:string,already?:bool}
     */
    public static function markPaid(string $orderNo, string $tradeNo, string $payType, float $paidAmount): array
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare('SELECT * FROM orders WHERE order_no = ?');
            $stmt->execute([$orderNo]);
            $order = $stmt->fetch();

            if (!$order) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => '订单不存在'];
            }

            $status = (int) $order['status'];

            if ($status === 1) {
                $pdo->commit();
                return ['ok' => true, 'already' => true];   // 重复回调，直接当作成功
            }
            if ($status !== 0) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => '订单状态异常，无法支付确认'];
            }

            // 金额校验（允许 1 分钱误差）
            if (abs($paidAmount - (float) $order['pay_amount']) > 0.01) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => '支付金额与订单金额不符'];
            }

            $now = now();
            $orderId = (int) $order['id'];

            $pdo->prepare(
                'UPDATE orders SET status = 1, paid_at = ?, trade_no = ?, pay_type = ? WHERE id = ?'
            )->execute([$now, $tradeNo, $payType !== '' ? $payType : $order['pay_type'], $orderId]);

            // 发卡：锁定的卡密转为已售
            $pdo->prepare('UPDATE cards SET status = 2, sold_at = ? WHERE order_id = ? AND status = 1')
                ->execute([$now, $orderId]);

            // 累加商品销量
            $pdo->prepare(
                'UPDATE products SET sales = sales + (
                     SELECT COALESCE(SUM(quantity), 0) FROM order_items
                     WHERE order_items.product_id = products.id AND order_items.order_id = ?
                 )
                 WHERE id IN (SELECT product_id FROM order_items WHERE order_id = ?)'
            )->execute([$orderId, $orderId]);

            // 优惠码使用次数
            if (!empty($order['coupon_id'])) {
                $pdo->prepare('UPDATE coupons SET used_count = used_count + 1 WHERE id = ?')
                    ->execute([(int) $order['coupon_id']]);
            }

            $pdo->commit();
            return ['ok' => true];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[OrderService::markPaid] ' . $e->getMessage());
            return ['ok' => false, 'message' => '支付确认失败'];
        }
    }

    /* ============================================================
     * 取消 / 退款
     * ============================================================ */

    /** 取消待支付订单并释放锁定的卡密 */
    public static function cancel(string $orderNo): bool
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT id, status FROM orders WHERE order_no = ?");
            $stmt->execute([$orderNo]);
            $order = $stmt->fetch();

            if (!$order || (int) $order['status'] !== 0) {
                $pdo->rollBack();
                return false;
            }

            $orderId = (int) $order['id'];
            $pdo->prepare('UPDATE orders SET status = 2, cancelled_at = ? WHERE id = ?')
                ->execute([now(), $orderId]);
            $pdo->prepare('UPDATE cards SET status = 0, order_id = NULL WHERE order_id = ? AND status = 1')
                ->execute([$orderId]);

            $pdo->commit();
            return true;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[OrderService::cancel] ' . $e->getMessage());
            return false;
        }
    }

    /**
     * 批量取消超时未支付订单
     * @return int 取消的订单数量
     */
    public static function cancelExpired(): int
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare("SELECT order_no FROM orders WHERE status = 0 AND expire_at <= ?");
        $stmt->execute([now()]);
        $orderNos = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $count = 0;
        foreach ($orderNos as $orderNo) {
            if (self::cancel((string) $orderNo)) {
                $count++;
            }
        }
        return $count;
    }

    /** 标记为已退款（卡密保持已售状态，需人工在支付平台处理资金） */
    public static function refund(string $orderNo): bool
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare("UPDATE orders SET status = 3 WHERE order_no = ? AND status = 1");
        $stmt->execute([$orderNo]);
        return $stmt->rowCount() > 0;
    }

    /* ============================================================
     * 优惠码
     * ============================================================ */

    /**
     * 校验优惠码并计算可减免金额
     * percent 类型：value 表示折扣率，80 = 8 折（即减免 20%）
     *
     * @return array{ok:bool,message:string,discount?:float,coupon?:array<string,mixed>}
     */
    public static function checkCoupon(string $code, float $subtotal): array
    {
        $code = strtoupper(trim($code));
        if ($code === '') {
            return ['ok' => false, 'message' => '请输入优惠码'];
        }

        $stmt = Database::pdo()->prepare('SELECT * FROM coupons WHERE UPPER(code) = ?');
        $stmt->execute([$code]);
        $coupon = $stmt->fetch();

        if (!$coupon || (int) $coupon['status'] !== 1) {
            return ['ok' => false, 'message' => '优惠码无效'];
        }
        if (!empty($coupon['expire_at']) && $coupon['expire_at'] < now()) {
            return ['ok' => false, 'message' => '优惠码已过期'];
        }
        if ((int) $coupon['max_uses'] > 0 && (int) $coupon['used_count'] >= (int) $coupon['max_uses']) {
            return ['ok' => false, 'message' => '优惠码已被使用完'];
        }
        if ($subtotal + 0.001 < (float) $coupon['min_amount']) {
            return [
                'ok' => false,
                'message' => '该优惠码需订单满 ' . money($coupon['min_amount']) . ' 元可用',
            ];
        }

        $value = (float) $coupon['value'];
        if ($coupon['type'] === 'percent') {
            $rate = max(0.0, min(99.0, $value));
            $discount = round($subtotal * (100 - $rate) / 100, 2);
        } else {
            $discount = min($value, $subtotal);
        }

        return [
            'ok'       => true,
            'message'  => '优惠码可用',
            'discount' => round($discount, 2),
            'coupon'   => $coupon,
        ];
    }

    /* ============================================================
     * 其它
     * ============================================================ */

    /** 记录支付回调/查单日志，便于排查掉单 */
    public static function logPayment(string $orderNo, string $direction, array $payload): void
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO payment_logs (order_no, direction, payload, created_at) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([
            $orderNo,
            $direction,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            now(),
        ]);
    }

    /** 联系方式校验：邮箱 / 手机号 / QQ 号 */
    public static function isValidContact(string $contact): bool
    {
        if (filter_var($contact, FILTER_VALIDATE_EMAIL)) {
            return true;
        }
        if (preg_match('/^1[3-9]\d{9}$/', $contact)) {
            return true;
        }
        if (preg_match('/^\d{5,12}$/', $contact)) {
            return true; // QQ 号
        }
        return false;
    }
}
