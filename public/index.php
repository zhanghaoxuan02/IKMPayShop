<?php
/**
 * 前台首页：商品列表（支持分类筛选与关键词搜索）
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\OrderService;

// 顺手清理超时未支付订单，释放被锁定的卡密
OrderService::cancelExpired();

$pdo = db();

$categories = $pdo->query('SELECT * FROM categories ORDER BY sort_order ASC, id ASC')->fetchAll();
$catId      = int_input('cat');
$keyword    = input('q');

// 动态拼接查询条件（全部使用预处理参数，避免 SQL 注入）
$sql = 'SELECT p.*, c.name AS category_name,
               (SELECT COUNT(*) FROM cards cd WHERE cd.product_id = p.id AND cd.status = 0) AS stock
        FROM products p
        LEFT JOIN categories c ON c.id = p.category_id
        WHERE p.status = 1';
$params = [];

if ($catId > 0) {
    $sql .= ' AND p.category_id = ?';
    $params[] = $catId;
}
if ($keyword !== '') {
    $sql .= ' AND (p.name LIKE ? OR p.subtitle LIKE ?)';
    $params[] = '%' . $keyword . '%';
    $params[] = '%' . $keyword . '%';
}

$sql .= ' ORDER BY p.sort_order ASC, p.id DESC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll();

$pageTitle = '商品列表';
require __DIR__ . '/partials/header.php';
?>

<section class="hero">
    <h1><?= e(setting('site_name', 'IKMPayShop')) ?></h1>
    <p><?= e(setting('site_subtitle')) ?></p>
    <div class="hero-points">
        <span>⚡ 自动发货</span>
        <span>🔒 支付安全</span>
        <span>🕘 7×24 小时</span>
    </div>
</section>

<div class="toolbar">
    <!-- 分类标签 -->
    <div class="category-tabs">
        <a href="<?= e(url('index.php')) ?>" class="<?= $catId === 0 ? 'active' : '' ?>">全部</a>
        <?php foreach ($categories as $cat): ?>
            <a href="<?= e(url('index.php?cat=' . (int) $cat['id'])) ?>"
               class="<?= $catId === (int) $cat['id'] ? 'active' : '' ?>">
                <?= e($cat['name']) ?>
            </a>
        <?php endforeach; ?>
    </div>

    <!-- 搜索 -->
    <form class="search-form" method="get" action="<?= e(url('index.php')) ?>" data-no-double>
        <?php if ($catId > 0): ?>
            <input type="hidden" name="cat" value="<?= (int) $catId ?>">
        <?php endif; ?>
        <input class="form-control" type="search" name="q" placeholder="搜索商品"
               value="<?= e($keyword) ?>">
        <button class="btn btn-outline" type="submit">搜索</button>
    </form>
</div>

<?php if ($products === []): ?>
    <div class="card">
        <div class="empty-state">
            <p>没有找到符合条件的商品</p>
            <?php if ($keyword !== '' || $catId > 0): ?>
                <a class="btn btn-outline btn-sm" href="<?= e(url('index.php')) ?>">查看全部商品</a>
            <?php endif; ?>
        </div>
    </div>
<?php else: ?>
    <div class="product-grid">
        <?php foreach ($products as $product): ?>
            <?php
            $stock = (int) $product['stock'];
            $thumb = $product['image_url'] !== '' ? $product['image_url'] : '';
            ?>
            <article class="product-card">
                <a href="<?= e(url('product.php?id=' . (int) $product['id'])) ?>" class="product-thumb">
                    <?php if ($thumb !== ''): ?>
                        <img src="<?= e($thumb) ?>" alt="<?= e($product['name']) ?>" loading="lazy">
                    <?php else: ?>
                        <?= e(mb_strtoupper(mb_substr($product['name'], 0, 2))) ?>
                    <?php endif; ?>
                </a>

                <div class="product-body">
                    <h3 class="product-title">
                        <a href="<?= e(url('product.php?id=' . (int) $product['id'])) ?>">
                            <?= e($product['name']) ?>
                        </a>
                    </h3>
                    <p class="product-sub"><?= e($product['subtitle']) ?></p>

                    <div class="product-meta">
                        <span class="price"><small>¥</small><?= e(money($product['price'])) ?></span>
                        <?php if ($stock > 0): ?>
                            <span class="badge badge-ok">库存 <?= $stock ?></span>
                        <?php else: ?>
                            <span class="badge badge-muted">缺货</span>
                        <?php endif; ?>
                    </div>

                    <div class="product-actions">
                        <a class="btn btn-outline btn-sm"
                           href="<?= e(url('product.php?id=' . (int) $product['id'])) ?>">详情</a>
                        <?php if ($stock > 0): ?>
                            <button class="btn btn-primary btn-sm" type="button"
                                    data-add-cart="<?= (int) $product['id'] ?>">加入购物车</button>
                        <?php else: ?>
                            <button class="btn btn-outline btn-sm" type="button" disabled>暂时缺货</button>
                        <?php endif; ?>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/partials/footer.php'; ?>
