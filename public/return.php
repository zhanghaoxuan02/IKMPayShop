<?php
/**
 * 易支付同步跳转（return_url）
 * ------------------------------------------------------------
 * 用户付款完成后浏览器跳回这里。此处做一次「补偿确认」：
 *   1. 验签 + trade_status=TRADE_SUCCESS → 尝试标记已支付
 *   2. 若异步通知还没到，再主动查一次单
 * 最终统一跳转到订单详情页。
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\EasyPay;
use App\Services\OrderService;

$params  = $_GET;
$orderNo = (string) ($params['out_trade_no'] ?? '');

OrderService::logPayment($orderNo, 'return', $params);

$order = $orderNo !== '' ? OrderService::findByNo($orderNo) : null;

if (!$order) {
    flash('error', '未找到对应订单');
    redirect('query.php');
}

// 授予当前浏览器查看该订单的权限
$_SESSION['order_access'][$orderNo] = true;

if (EasyPay::configured() && EasyPay::verify($params)) {
    if (($params['trade_status'] ?? '') === 'TRADE_SUCCESS') {
        OrderService::markPaid(
            $orderNo,
            (string) ($params['trade_no'] ?? ''),
            (string) ($params['type'] ?? ''),
            (float) ($params['money'] ?? 0)
        );
    }

    // 异步通知未到达时，主动查单补偿
    $order = OrderService::findByNo($orderNo);
    if ($order && (int) $order['status'] === 0) {
        $remote = EasyPay::query($orderNo);
        OrderService::logPayment($orderNo, 'query', ['response' => $remote]);

        if (is_array($remote) && (int) ($remote['status'] ?? 0) === 1) {
            OrderService::markPaid(
                $orderNo,
                (string) ($remote['trade_no'] ?? ''),
                (string) ($remote['type'] ?? ''),
                (float) ($remote['money'] ?? 0)
            );
        }
    }
}

$order = OrderService::findByNo($orderNo);
if ($order && (int) $order['status'] === 1) {
    flash('success', '支付成功，卡密已自动发放');
} elseif ($order && (int) $order['status'] === 0) {
    flash('warning', '支付结果确认中，请稍后刷新订单页面');
}

redirect('order.php?order_no=' . urlencode($orderNo));
