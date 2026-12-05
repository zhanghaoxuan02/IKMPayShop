<?php
/**
 * 优惠码校验 AJAX 接口
 * ------------------------------------------------------------
 * POST 参数：code, [product_id, quantity]
 *   传了 product_id → 按「立即购买」商品计算金额，否则按购物车合计
 * 返回 JSON：{ ok, message, discount, total, pay_amount }
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Services\Cart;
use App\Services\OrderService;

if (!is_post()) {
    json_response(['ok' => false, 'message' => '仅支持 POST'], 405);
}
if (!check_csrf()) {
    json_response(['ok' => false, 'message' => '页面已过期，请刷新后重试'], 403);
}

$code      = input('code');
$productId = int_input('product_id');
$quantity  = max(1, int_input('quantity', 1));

// 计算当前订单金额
$total = 0.0;

if ($productId > 0) {
    $stmt = db()->prepare('SELECT price FROM products WHERE id = ? AND status = 1');
    $stmt->execute([$productId]);
    $price = $stmt->fetchColumn();

    if ($price === false) {
        json_response(['ok' => false, 'message' => '商品不存在或已下架', 'total' => 0]);
    }
    $total = round((float) $price * $quantity, 2);
} else {
    $total = Cart::total();
}

$result = OrderService::checkCoupon($code, $total);

if (!$result['ok']) {
    json_response([
        'ok'         => false,
        'message'    => $result['message'],
        'total'      => $total,
        'pay_amount' => $total,
    ]);
}

$discount = (float) $result['discount'];

json_response([
    'ok'         => true,
    'message'    => $result['message'],
    'discount'   => $discount,
    'total'      => $total,
    'pay_amount' => max(0.0, round($total - $discount, 2)),
]);
