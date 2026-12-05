<?php
/**
 * 发起支付
 * ------------------------------------------------------------
 *   已配置易支付   → 302 跳转到支付平台
 *   未配置但开启模拟 → 展示模拟支付页（本地联调用）
 *   订单已支付/已取消 → 跳回订单页
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\Auth;
use App\Services\EasyPay;
use App\Services\OrderService;

$orderNo = input('order_no');
$order   = $orderNo !== '' ? OrderService::findByNo($orderNo) : null;

if (!$order) {
    http_response_code(404);
    $pageTitle = '订单不存在';
    require __DIR__ . '/partials/header.php';
    ?>
    <div class="card">
        <div class="empty-state">
            <p>订单不存在</p>
            <a class="btn btn-primary btn-sm" href="<?= e(url('account.php')) ?>">我的订单</a>
        </div>
    </div>
    <?php
    require __DIR__ . '/partials/footer.php';
    exit;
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

// 惰性超时：访问即检查，避免依赖定时任务
if ((int) $order['status'] === 0 && $order['expire_at'] <= now()) {
    OrderService::cancel($orderNo);
    $order = OrderService::findByNo($orderNo);
}

if ((int) $order['status'] === 1) {
    redirect('order.php?order_no=' . urlencode($orderNo));
}
if ((int) $order['status'] !== 0) {
    flash('warning', '该订单已' . order_status_text((int) $order['status']) . '，无法继续支付');
    redirect('order.php?order_no=' . urlencode($orderNo));
}

// 1) 易支付：跳转
if (EasyPay::configured()) {
    $payType = $order['pay_type'] !== '' ? $order['pay_type'] : 'alipay';
    if (!in_array($payType, ['alipay', 'wxpay', 'qqpay'], true)) {
        $payType = 'alipay';
    }
    redirect(EasyPay::payUrl($order, $payType));
}

// 2) 模拟支付（本地联调）
if (setting('sandbox_pay', '1') !== '1') {
    $pageTitle = '支付不可用';
    require __DIR__ . '/partials/header.php';
    ?>
    <div class="card">
        <div class="empty-state">
            <p>支付通道暂未配置，请联系管理员。</p>
            <a class="btn btn-outline btn-sm" href="<?= e(url('order.php?order_no=' . urlencode($orderNo))) ?>">返回订单</a>
        </div>
    </div>
    <?php
    require __DIR__ . '/partials/footer.php';
    exit;
}

$pageTitle = '模拟支付';
require __DIR__ . '/partials/header.php';
?>

<div class="card sandbox-box">
    <div class="card-body">
        <span class="badge badge-warn">模拟支付</span>
        <h2 class="mt-1"><?= e(setting('site_name', 'IKMPayShop')) ?></h2>
        <p class="text-muted order-no"><?= e($orderNo) ?></p>
        <div class="amount">¥<?= e(money($order['pay_amount'])) ?></div>

        <form method="post" action="<?= e(url('pay_simulate.php')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="order_no" value="<?= e($orderNo) ?>">

            <button type="submit" name="action" value="success"
                    class="btn btn-primary btn-lg btn-block">模拟支付成功</button>
            <button type="submit" name="action" value="cancel"
                    class="btn btn-ghost btn-sm btn-block mt-1">取消订单</button>
        </form>

        <p class="form-hint mt-2">
            当前未配置易支付参数，此页面仅用于本地联调。
            配置真实支付后，这里会自动跳转到支付平台。
        </p>
    </div>
</div>

<?php require __DIR__ . '/partials/footer.php'; ?>
