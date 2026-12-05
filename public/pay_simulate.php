<?php
/**
 * 模拟支付处理（仅本地联调使用）
 * ------------------------------------------------------------
 * 正式上线前请在「管理后台 → 系统设置」关闭「模拟支付」。
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\Auth;
use App\Services\OrderService;

if (!is_post()) {
    redirect('index.php');
}
require_csrf();

if (setting('sandbox_pay', '1') !== '1') {
    http_response_code(403);
    exit('模拟支付已关闭');
}

$orderNo = input('order_no');
$action  = input('action');
$order   = OrderService::findByNo($orderNo);

if (!$order) {
    flash('error', '订单不存在');
    redirect('account.php');
}

// 访问权限：必须登录，且订单属于当前账号
$user = Auth::requireUser('account.php');

if (empty($order['user_id'])) {
    OrderService::claimLegacyOrder($order, $user);
    $order = OrderService::findByNo($orderNo);
}

if (!OrderService::canAccess($order)) {
    flash('error', '该订单不属于当前账号');
    redirect('account.php');
}

if ($action === 'cancel') {
    if (OrderService::cancel($orderNo)) {
        flash('info', '订单已取消，锁定的卡密已释放');
    } else {
        flash('warning', '订单当前状态无法取消');
    }
    redirect('order.php?order_no=' . urlencode($orderNo));
}

// 模拟支付成功
$result = OrderService::markPaid(
    $orderNo,
    'SANDBOX' . date('YmdHis'),
    'sandbox',
    (float) $order['pay_amount']
);

if ($result['ok']) {
    flash('success', '支付成功，卡密已自动发放');
} else {
    flash('error', $result['message'] ?? '支付确认失败');
}

redirect('order.php?order_no=' . urlencode($orderNo));
