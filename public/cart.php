<?php
/**
 * 购物车页
 * ------------------------------------------------------------
 * POST action：add / update / remove / clear（非 AJAX 降级路径）
 * AJAX 路径见 public/api/cart.php
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\Cart;
use App\Services\OrderService;

OrderService::cancelExpired();

// ---------- 表单操作 ----------
if (is_post()) {
    require_csrf();
    $action    = input('action');
    $productId = int_input('product_id');
    $quantity  = int_input('quantity', 1);

    switch ($action) {
        case 'add':
            $result = Cart::add($productId, max(1, $quantity));
            flash($result['ok'] ? 'success' : 'error', $result['message']);
            break;

        case 'update':
            Cart::setQty($productId, $quantity);
            break;

        case 'remove':
            Cart::remove($productId);
            flash('info', '已从购物车移除');
            break;

        case 'clear':
            Cart::clear();
            flash('info', '购物车已清空');
            break;
    }

    redirect('cart.php');
}

// ---------- 展示 ----------
$rows  = Cart::detail();
$total = Cart::total($rows);

$pageTitle = '购物车';
require __DIR__ . '/partials/header.php';
?>

<h1>购物车</h1>

<?php if ($rows === []): ?>
    <div class="card">
        <div class="empty-state">
            <p>购物车还是空的</p>
            <a class="btn btn-primary btn-sm" href="<?= e(url('index.php')) ?>">去逛逛</a>
        </div>
    </div>
<?php else: ?>
    <div class="cart-layout">
        <!-- 商品列表 -->
        <section class="card">
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th>商品</th>
                        <th class="num">单价</th>
                        <th>数量</th>
                        <th class="num">小计</th>
                        <th></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr data-product-id="<?= (int) $row['id'] ?>">
                            <td>
                                <a href="<?= e(url('product.php?id=' . (int) $row['id'])) ?>">
                                    <?= e($row['name']) ?>
                                </a>
                                <?php if ($row['subtitle'] !== ''): ?>
                                    <div class="text-muted" style="font-size:12px"><?= e($row['subtitle']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="num">¥<?= e(money($row['price'])) ?></td>
                            <td>
                                <div class="qty-stepper">
                                    <button type="button" data-qty-step="-1">−</button>
                                    <input class="qty-input" type="number" value="<?= (int) $row['quantity'] ?>"
                                           min="1" max="<?= (int) $row['stock'] ?>">
                                    <button type="button" data-qty-step="1">＋</button>
                                </div>
                            </td>
                            <td class="num row-subtotal">¥<?= e(money($row['subtotal'])) ?></td>
                            <td class="text-right">
                                <button type="button" class="btn btn-ghost btn-sm" data-cart-remove>移除</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- 结算摘要 -->
        <aside class="card">
            <div class="card-header"><h3>订单摘要</h3></div>
            <div class="card-body">
                <div class="summary-line">
                    <span>商品件数</span>
                    <span class="amount"><?= (int) array_sum(array_column($rows, 'quantity')) ?> 件</span>
                </div>
                <div class="summary-line total">
                    <span>合计</span>
                    <span class="amount" id="cartTotal">¥<?= e(money($total)) ?></span>
                </div>

                <a class="btn btn-primary btn-lg btn-block mt-2"
                   href="<?= e(url('checkout.php')) ?>">去结算</a>

                <form method="post" action="<?= e(url('cart.php')) ?>" class="mt-1">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="clear">
                    <button type="submit" class="btn btn-ghost btn-sm btn-block">清空购物车</button>
                </form>
            </div>
        </aside>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/partials/footer.php'; ?>
