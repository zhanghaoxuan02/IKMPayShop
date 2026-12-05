<?php
/**
 * 商品详情页
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\OrderService;

OrderService::cancelExpired();

$pdo       = db();
$productId = int_input('id');

$stmt = $pdo->prepare(
    'SELECT p.*, c.name AS category_name,
            (SELECT COUNT(*) FROM cards cd WHERE cd.product_id = p.id AND cd.status = 0) AS stock
     FROM products p
     LEFT JOIN categories c ON c.id = p.category_id
     WHERE p.id = ? AND p.status = 1'
);
$stmt->execute([$productId]);
$product = $stmt->fetch();

if (!$product) {
    http_response_code(404);
    $pageTitle = '商品不存在';
    require __DIR__ . '/partials/header.php';
    ?>
    <div class="card">
        <div class="empty-state">
            <p>商品不存在或已下架</p>
            <a class="btn btn-primary btn-sm" href="<?= e(url('index.php')) ?>">返回首页</a>
        </div>
    </div>
    <?php
    require __DIR__ . '/partials/footer.php';
    exit;
}

$stock     = (int) $product['stock'];
$pageTitle = $product['name'];
require __DIR__ . '/partials/header.php';
?>

<p class="mb-2">
    <a href="<?= e(url('index.php')) ?>">← 返回商品列表</a>
</p>

<div class="detail-grid">
    <!-- 左侧：商品说明 -->
    <section class="card">
        <div class="card-header">
            <h2><?= e($product['name']) ?></h2>
            <?php if ($product['category_name']): ?>
                <span class="badge badge-primary"><?= e($product['category_name']) ?></span>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <?php if ($product['subtitle'] !== ''): ?>
                <p class="text-muted"><?= e($product['subtitle']) ?></p>
            <?php endif; ?>

            <div class="detail-desc"><?= nl2br(e($product['description'] !== '' ? $product['description'] : '暂无详细说明。')) ?></div>

            <div class="mt-3">
                <h3>购买须知</h3>
                <ul class="text-muted">
                    <li>购买需先登录账号，支付成功后订单页会立即显示卡密。</li>
                    <li>订单与卡密保存在您的账号中，登录后可在「我的订单」随时查看。</li>
                    <li>订单未支付超过 <?= (int) setting('order_expire_minutes', '15') ?> 分钟将自动取消。</li>
                </ul>
            </div>
        </div>
    </section>

    <!-- 右侧：购买面板 -->
    <aside class="card detail-buy">
        <div class="card-body">
            <div class="price"><small>¥</small><?= e(money($product['price'])) ?></div>
            <p class="text-muted mb-2">
                已售 <?= (int) $product['sales'] ?> 件 ·
                <?php if ($stock > 0): ?>
                    库存 <span class="text-success"><?= $stock ?></span> 件
                <?php else: ?>
                    <span class="text-danger">暂时缺货</span>
                <?php endif; ?>
            </p>

            <?php if ($stock > 0): ?>
                <!-- 立即购买：直接进入结算，不影响购物车 -->
                <form method="post" action="<?= e(url('checkout.php')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="buy_now" value="1">
                    <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">

                    <div class="form-group">
                        <label class="form-label" for="buyQuantity">购买数量</label>
                        <div class="qty-stepper">
                            <button type="button" onclick="stepQty(-1)">−</button>
                            <input type="number" id="buyQuantity" name="quantity" value="1"
                                   min="1" max="<?= $stock ?>">
                            <button type="button" onclick="stepQty(1)">＋</button>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary btn-lg btn-block">立即购买</button>
                </form>

                <button type="button" class="btn btn-outline btn-block mt-1"
                        data-add-cart="<?= (int) $product['id'] ?>" data-use-qty="1">
                    加入购物车
                </button>
            <?php else: ?>
                <button type="button" class="btn btn-outline btn-lg btn-block" disabled>暂时缺货</button>
            <?php endif; ?>
        </div>
    </aside>
</div>

<script>
    /** 商品详情页的数量加减 */
    function stepQty(delta) {
        var input = document.getElementById('buyQuantity');
        if (!input) { return; }
        var max = parseInt(input.getAttribute('max'), 10) || 1;
        var next = (parseInt(input.value, 10) || 1) + delta;
        input.value = Math.min(max, Math.max(1, next));
    }
</script>

<?php require __DIR__ . '/partials/footer.php'; ?>
