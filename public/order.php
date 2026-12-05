<?php
/**
 * 订单详情页：状态、商品清单、卡密（支付成功后可见）
 * ------------------------------------------------------------
 * 访问权限：必须登录，且订单属于当前账号（管理员可查看任意订单）
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\Auth;
use App\Services\OrderService;

$orderNo = input('order_no');

$order = $orderNo !== '' ? OrderService::findByNo($orderNo) : null;

if (!$order) {
    http_response_code(404);
    $pageTitle = '订单不存在';
    require __DIR__ . '/partials/header.php';
    ?>
    <div class="card">
        <div class="empty-state">
            <p>没有找到该订单</p>
            <a class="btn btn-primary btn-sm" href="<?= e(url('account.php')) ?>">查看我的订单</a>
        </div>
    </div>
    <?php
    require __DIR__ . '/partials/footer.php';
    exit;
}

// ---------- 权限校验：必须登录，且订单属于当前账号 ----------
$user = Auth::requireUser('account.php');

// 兼容升级前的历史订单：无归属但联系方式与账号邮箱一致时自动认领
if (empty($order['user_id'])) {
    OrderService::claimLegacyOrder($order, $user);
    $order = OrderService::findByNo($orderNo);
}

if (!OrderService::canAccess($order)) {
    http_response_code(403);
    $pageTitle = '无权访问';
    require __DIR__ . '/partials/header.php';
    ?>
    <div class="card">
        <div class="empty-state">
            <p>该订单不属于当前账号</p>
            <a class="btn btn-primary btn-sm" href="<?= e(url('account.php')) ?>">查看我的订单</a>
        </div>
    </div>
    <?php
    require __DIR__ . '/partials/footer.php';
    exit;
}

// ---------- 惰性超时处理 ----------
if ((int) $order['status'] === 0 && $order['expire_at'] <= now()) {
    OrderService::cancel($orderNo);
    $order = OrderService::findByNo($orderNo);
}

$orderId = (int) $order['id'];
$items   = OrderService::items($orderId);
$cards   = (int) $order['status'] === 1 ? OrderService::cards($orderId) : [];
$status  = (int) $order['status'];

$pageTitle = '订单 ' . $orderNo;
require __DIR__ . '/partials/header.php';
?>

<p class="mb-2"><a href="<?= e(url('account.php')) ?>">← 我的订单</a></p>

<div class="order-head">
    <div>
        <h1 class="mb-0">订单详情</h1>
        <span class="order-no text-muted"><?= e($orderNo) ?></span>
    </div>
    <span class="badge <?= e(order_status_class($status)) ?>" style="font-size:14px;padding:6px 14px">
        <?= e(order_status_text($status)) ?>
    </span>
</div>

<!-- 待支付：倒计时 + 去支付 -->
<?php if ($status === 0): ?>
    <div class="card mb-2">
        <div class="card-body flex-between wrap">
            <div>
                <strong>等待支付</strong>
                <span class="text-muted">剩余时间：</span>
                <span class="countdown" data-expire="<?= e($order['expire_at']) ?>">--</span>
            </div>
            <a class="btn btn-primary btn-lg" id="payNowBtn"
               href="<?= e(url('pay.php?order_no=' . urlencode($orderNo))) ?>">立即支付</a>
        </div>
    </div>
<?php endif; ?>

<!-- 卡密（已支付） -->
<?php if ($status === 1): ?>
    <section class="card mb-2">
        <div class="card-header">
            <h3>您的卡密</h3>
            <?php if ($cards !== []): ?>
                <button type="button" class="btn btn-outline btn-sm"
                        data-copy="<?= e(implode("\n", array_column($cards, 'card_code'))) ?>">复制全部</button>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <?php if ($cards === []): ?>
                <p class="text-muted mb-0">未找到卡密，请联系客服并提供订单号。</p>
            <?php else: ?>
                <div class="card-list">
                    <?php foreach ($cards as $card): ?>
                        <div class="card-code">
                            <span><?= e($card['card_code']) ?></span>
                            <button type="button" class="btn btn-ghost btn-sm"
                                    data-copy="<?= e($card['card_code']) ?>">复制</button>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p class="form-hint mt-2 mb-0">
                    卡密已保存在您的账号中，登录后可在「我的订单」随时查看。
                </p>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<!-- 商品清单 -->
<section class="card mb-2">
    <div class="card-header"><h3>商品清单</h3></div>
    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th>商品</th>
                <th class="num">单价</th>
                <th class="num">数量</th>
                <th class="num">小计</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($items as $item): ?>
                <tr>
                    <td><?= e($item['product_name']) ?></td>
                    <td class="num">¥<?= e(money($item['unit_price'])) ?></td>
                    <td class="num"><?= (int) $item['quantity'] ?></td>
                    <td class="num">¥<?= e(money($item['subtotal'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="card-body">
        <div class="summary-line">
            <span>商品合计</span>
            <span class="amount">¥<?= e(money($order['total_amount'])) ?></span>
        </div>
        <?php if ((float) $order['discount_amount'] > 0): ?>
            <div class="summary-line">
                <span>优惠减免<?= $order['coupon_code'] !== '' ? '（' . e($order['coupon_code']) . '）' : '' ?></span>
                <span class="amount text-success">-¥<?= e(money($order['discount_amount'])) ?></span>
            </div>
        <?php endif; ?>
        <div class="summary-line total">
            <span>实付金额</span>
            <span class="amount">¥<?= e(money($order['pay_amount'])) ?></span>
        </div>
    </div>
</section>

<!-- 订单信息 -->
<section class="card">
    <div class="card-header"><h3>订单信息</h3></div>
    <div class="card-body">
        <div class="timeline">
            <div>联系方式：<?= e($order['contact']) ?></div>
            <div>支付方式：<?= e(pay_type_text($order['pay_type'])) ?></div>
            <?php if ($order['trade_no'] !== ''): ?>
                <div>支付流水号：<?= e($order['trade_no']) ?></div>
            <?php endif; ?>
            <?php if ($order['remark'] !== ''): ?>
                <div>备注：<?= e($order['remark']) ?></div>
            <?php endif; ?>
            <div>下单时间：<?= e($order['created_at']) ?></div>
            <?php if ($order['paid_at']): ?>
                <div>支付时间：<?= e($order['paid_at']) ?></div>
            <?php endif; ?>
            <?php if ($order['cancelled_at']): ?>
                <div>取消时间：<?= e($order['cancelled_at']) ?></div>
            <?php endif; ?>
        </div>
    </div>
</section>

<?php require __DIR__ . '/partials/footer.php'; ?>
