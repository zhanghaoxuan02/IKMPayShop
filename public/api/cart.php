<?php
/**
 * 购物车 AJAX 接口
 * ------------------------------------------------------------
 * POST 参数：action(add|update|remove|clear), product_id, quantity
 * 返回 JSON：{ ok, message, count, total, subtotal }
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Services\Cart;

if (!is_post()) {
    json_response(['ok' => false, 'message' => '仅支持 POST'], 405);
}
if (!check_csrf()) {
    json_response(['ok' => false, 'message' => '页面已过期，请刷新后重试'], 403);
}

$action    = input('action');
$productId = int_input('product_id');
$quantity  = int_input('quantity', 1);
$message   = 'ok';

switch ($action) {
    case 'add':
        $result  = Cart::add($productId, max(1, $quantity));
        $message = $result['message'];
        if (!$result['ok']) {
            json_response(['ok' => false, 'message' => $message, 'count' => Cart::count()]);
        }
        break;

    case 'update':
        $pdo  = db();
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM cards WHERE product_id = ? AND status = 0'
        );
        $stmt->execute([$productId]);
        $stock = (int) $stmt->fetchColumn();

        if ($quantity <= 0) {
            json_response(['ok' => false, 'message' => '数量必须大于 0', 'count' => Cart::count()]);
        }
        if ($stock > 0 && $quantity > $stock) {
            json_response([
                'ok'      => false,
                'message' => "库存不足，当前仅剩 {$stock} 件",
                'count'   => Cart::count(),
            ]);
        }
        Cart::setQty($productId, $quantity);
        break;

    case 'remove':
        Cart::remove($productId);
        break;

    case 'clear':
        Cart::clear();
        break;

    default:
        json_response(['ok' => false, 'message' => '未知操作'], 400);
}

$rows     = Cart::detail();
$subtotal = null;
foreach ($rows as $row) {
    if ((int) $row['id'] === $productId) {
        $subtotal = (float) $row['subtotal'];
        break;
    }
}

json_response([
    'ok'       => true,
    'message'  => $message,
    'count'    => Cart::count(),
    'total'    => Cart::total($rows),
    'subtotal' => $subtotal,
]);
