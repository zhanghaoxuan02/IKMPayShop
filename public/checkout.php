<?php
/**
 * 结算页：确认商品 → 填写联系方式 → 选择支付方式 → 创建订单
 * ------------------------------------------------------------
 * 支持两种来源：
 *   1) 购物车结算：直接读取 Session 购物车
 *   2) 立即购买：product.php 提交 product_id + quantity（不影响购物车）
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\Auth;
use App\Services\Cart;
use App\Services\EasyPay;
use App\Services\OrderService;

OrderService::cancelExpired();

// 购买必须登录：订单会绑定到账号，用户无需记忆订单号
$user = Auth::requireUser('checkout.php');

$pdo = db();

/* ============================================================
 * 1. 组装待结算商品
 * ============================================================ */
$buyNowProductId = int_input('product_id');
$buyNowQuantity  = max(1, int_input('quantity', 1));
$isBuyNow        = $buyNowProductId > 0;

/** @return array<int,array<string,mixed>> */
$buildBuyNowRows = static function (int $productId, int $quantity) use ($pdo): array {
    $stmt = $pdo->prepare(
        'SELECT p.*, (SELECT COUNT(*) FROM cards c WHERE c.product_id = p.id AND c.status = 0) AS stock
         FROM products p WHERE p.id = ? AND p.status = 1'
    );
    $stmt->execute([$productId]);
    $product = $stmt->fetch();

    if (!$product) {
        return [];
    }

    $stock = (int) $product['stock'];
    if ($stock <= 0) {
        return [];
    }

    $quantity = min($quantity, $stock);
    $price    = (float) $product['price'];

    return [[
        'id'        => (int) $product['id'],
        'name'      => $product['name'],
        'subtitle'  => $product['subtitle'],
        'price'     => $price,
        'quantity'  => $quantity,
        'subtotal'  => round($price * $quantity, 2),
        'stock'     => $stock,
    ]];
};

$rows  = $isBuyNow ? $buildBuyNowRows($buyNowProductId, $buyNowQuantity) : Cart::detail();
$total = Cart::total($rows);

/* ============================================================
 * 2. 提交订单
 * ============================================================ */
if (is_post()) {
    require_csrf();

    if ($rows === []) {
        flash('error', '没有可结算的商品');
        redirect($isBuyNow ? 'index.php' : 'cart.php');
    }

    $contact    = (string) $user['email'];   // 联系方式固定为账号邮箱
    $couponCode = input('coupon_code');
    $payType    = input('pay_type', 'alipay');
    $remark     = input('remark');

    if (!in_array($payType, ['alipay', 'wxpay', 'qqpay'], true)) {
        $payType = 'alipay';
    }
    // 未配置易支付时统一走模拟支付
    if (!EasyPay::configured() && setting('sandbox_pay', '1') === '1') {
        $payType = 'sandbox';
    }

    $result = OrderService::createFromCart(
        $rows,
        $contact,
        $couponCode,
        $payType,
        $remark,
        client_ip(),
        (int) $user['id']
    );

    if (!$result['ok']) {
        flash('error', $result['message'] ?? '下单失败');
        redirect($isBuyNow
            ? 'product.php?id=' . $buyNowProductId
            : 'cart.php');
    }

    $orderNo = $result['order_no'];

    // 购物车下单成功后清空购物车
    if (!$isBuyNow) {
        Cart::clear();
    }

    // 记录订单访问权限（同浏览器内可直接查看订单）
    $_SESSION['order_access'][$orderNo] = true;

    // 0 元订单已直接完成，跳到订单页
    $order = OrderService::findByNo($orderNo);
    if ($order && (int) $order['status'] === 1) {
        flash('success', '订单已完成支付，卡密如下');
        redirect('order.php?order_no=' . urlencode($orderNo));
    }

    redirect('pay.php?order_no=' . urlencode($orderNo));
}

/* ============================================================
 * 3. 展示结算页
 * ============================================================ */
if ($rows === []) {
    $pageTitle = '结算';
    require __DIR__ . '/partials/header.php';
    ?>
    <div class="card">
        <div class="empty-state">
            <p>没有可结算的商品</p>
            <a class="btn btn-primary btn-sm" href="<?= e(url('index.php')) ?>">去逛逛</a>
        </div>
    </div>
    <?php
    require __DIR__ . '/partials/footer.php';
    exit;
}

$payConfigured = EasyPay::configured();
$sandboxMode   = !$payConfigured && setting('sandbox_pay', '1') === '1';

$pageTitle = '确认订单';
require __DIR__ . '/partials/header.php';
?>

<h1>确认订单</h1>

<form method="post" action="<?= e(url('checkout.php')) ?>" class="checkout-layout">
    <?= csrf_field() ?>
    <?php if ($isBuyNow): ?>
        <input type="hidden" name="product_id" value="<?= (int) $buyNowProductId ?>">
        <input type="hidden" name="quantity" value="<?= (int) $rows[0]['quantity'] ?>">
    <?php endif; ?>

    <!-- 左侧：商品清单 + 联系方式 + 支付方式 -->
    <div>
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
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <td><?= e($row['name']) ?></td>
                            <td class="num">¥<?= e(money($row['price'])) ?></td>
                            <td class="num"><?= (int) $row['quantity'] ?></td>
                            <td class="num">¥<?= e(money($row['subtotal'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="card mb-2">
            <div class="card-header"><h3>购买账号</h3></div>
            <div class="card-body">
                <div class="form-group">
                    <label class="form-label">当前账号</label>
                    <input class="form-control" type="text" value="<?= e($user['email']) ?>" readonly>
                    <div class="form-hint">订单与卡密会保存在该账号下，登录后可在「我的订单」随时查看。</div>
                </div>

                <div class="form-group mb-0">
                    <label class="form-label" for="remark">订单备注（选填）</label>
                    <input class="form-control" type="text" id="remark" name="remark"
                           maxlength="200" value="<?= e(input('remark')) ?>" placeholder="如有问题可在此留言">
                </div>
            </div>
        </section>

        <section class="card">
            <div class="card-header"><h3>支付方式</h3></div>
            <div class="card-body">
                <?php if ($payConfigured): ?>
                    <div class="pay-methods">
                        <label class="pay-method">
                            <input type="radio" name="pay_type" value="alipay" checked>
                            <span>支付宝</span>
                        </label>
                        <label class="pay-method">
                            <input type="radio" name="pay_type" value="wxpay">
                            <span>微信支付</span>
                        </label>
                        <label class="pay-method">
                            <input type="radio" name="pay_type" value="qqpay">
                            <span>QQ 钱包</span>
                        </label>
                    </div>
                <?php elseif ($sandboxMode): ?>
                    <div class="alert alert-warning mb-0">
                        当前尚未配置易支付参数，本单将使用<strong>模拟支付</strong>完成（用于本地联调）。
                        正式上线前请在「管理后台 → 系统设置」填写易支付信息并关闭模拟支付。
                    </div>
                    <input type="hidden" name="pay_type" value="sandbox">
                <?php else: ?>
                    <div class="alert alert-error mb-0">
                        支付通道暂不可用，请联系管理员。
                    </div>
                    <input type="hidden" name="pay_type" value="alipay">
                <?php endif; ?>
            </div>
        </section>
    </div>

    <!-- 右侧：优惠码 + 金额 + 提交 -->
    <aside class="card">
        <div class="card-header"><h3>支付金额</h3></div>
        <div class="card-body">
            <div class="form-group">
                <label class="form-label" for="couponInput">优惠码</label>
                <div class="coupon-form">
                    <input class="form-control" type="text" id="couponInput" placeholder="选填">
                    <button class="btn btn-outline" type="button" id="applyCoupon"
                            <?php if ($isBuyNow): ?>
                                data-product-id="<?= (int) $buyNowProductId ?>"
                                data-quantity="<?= (int) $rows[0]['quantity'] ?>"
                            <?php endif; ?>>应用</button>
                </div>
                <input type="hidden" name="coupon_code" id="couponCode" value="">
                <div class="form-hint">优惠码不区分大小写。</div>
            </div>

            <div class="summary-line">
                <span>商品合计</span>
                <span class="amount">¥<?= e(money($total)) ?></span>
            </div>
            <div class="summary-line" id="discountLine" style="display:none">
                <span>优惠减免</span>
                <span class="amount text-success" id="discountAmount">-¥0.00</span>
            </div>
            <div class="summary-line total">
                <span>应付</span>
                <span class="amount" id="payAmount">¥<?= e(money($total)) ?></span>
            </div>

            <button type="submit" class="btn btn-primary btn-lg btn-block mt-2"
                    <?= (!$payConfigured && !$sandboxMode) ? 'disabled' : '' ?>>
                提交订单并支付
            </button>
            <p class="form-hint text-center mt-1">
                提交后订单将保留 <?= (int) setting('order_expire_minutes', '15') ?> 分钟，超时自动取消。
            </p>
        </div>
    </aside>
</form>

<?php require __DIR__ . '/partials/footer.php'; ?>
