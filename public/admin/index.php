<?php
/**
 * 后台仪表盘：核心经营数据、库存预警、最近订单
 */
declare(strict_types=1);

require_once __DIR__ . '/_init.php';

use App\Services\OrderService;

// 进入后台顺手清理超时订单
OrderService::cancelExpired();

$pdo     = db();
$today   = date('Y-m-d 00:00:00');
$weekAgo = date('Y-m-d 00:00:00', strtotime('-6 days'));

/** 取单个统计值 */
$stat = static function (string $sql, array $params = []) use ($pdo) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
};

// ---------- 统计 ----------
$todayOrders  = (int) $stat('SELECT COUNT(*) FROM orders WHERE created_at >= ?', [$today]);
$todaySales   = (float) $stat('SELECT COALESCE(SUM(pay_amount), 0) FROM orders WHERE status = 1 AND paid_at >= ?', [$today]);
$totalSales   = (float) $stat('SELECT COALESCE(SUM(pay_amount), 0) FROM orders WHERE status = 1');
$totalOrders  = (int) $stat('SELECT COUNT(*) FROM orders WHERE status = 1');
$pendingCount = (int) $stat('SELECT COUNT(*) FROM orders WHERE status = 0');
$stockAvail   = (int) $stat('SELECT COUNT(*) FROM cards WHERE status = 0');
$stockLocked  = (int) $stat('SELECT COUNT(*) FROM cards WHERE status = 1');
$stockSold    = (int) $stat('SELECT COUNT(*) FROM cards WHERE status = 2');
$weekSales    = (float) $stat(
    'SELECT COALESCE(SUM(pay_amount), 0) FROM orders WHERE status = 1 AND paid_at >= ?',
    [$weekAgo]
);

// ---------- 库存预警（可用库存 < 5 的上架商品） ----------
$lowStock = $pdo->query(
    'SELECT * FROM (
         SELECT p.id, p.name,
                (SELECT COUNT(*) FROM cards c WHERE c.product_id = p.id AND c.status = 0) AS stock
         FROM products p
         WHERE p.status = 1
     ) AS t
     WHERE t.stock < 5
     ORDER BY t.stock ASC, t.id ASC
     LIMIT 10'
)->fetchAll();

// ---------- 最近订单 ----------
$recentOrders = $pdo->query(
    'SELECT * FROM orders ORDER BY id DESC LIMIT 10'
)->fetchAll();

admin_header('仪表盘');
?>

<div class="stat-grid">
    <div class="stat-card">
        <div class="label">今日销售额</div>
        <div class="value">¥<?= e(money($todaySales)) ?></div>
        <div class="sub">今日订单 <?= $todayOrders ?> 笔</div>
    </div>
    <div class="stat-card">
        <div class="label">近 7 日销售额</div>
        <div class="value">¥<?= e(money($weekSales)) ?></div>
        <div class="sub">含今日</div>
    </div>
    <div class="stat-card">
        <div class="label">累计销售额</div>
        <div class="value">¥<?= e(money($totalSales)) ?></div>
        <div class="sub">成交 <?= $totalOrders ?> 笔</div>
    </div>
    <div class="stat-card">
        <div class="label">待支付订单</div>
        <div class="value"><?= $pendingCount ?></div>
        <div class="sub">超时自动取消</div>
    </div>
    <div class="stat-card">
        <div class="label">可用卡密</div>
        <div class="value"><?= $stockAvail ?></div>
        <div class="sub">锁定 <?= $stockLocked ?> · 已售 <?= $stockSold ?></div>
    </div>
</div>

<div class="flex-between wrap mb-2">
    <h2 class="mb-0">最近订单</h2>
    <a class="btn btn-outline btn-sm" href="<?= e(url('admin/orders.php')) ?>">查看全部</a>
</div>

<section class="card mb-3">
    <?php if ($recentOrders === []): ?>
        <div class="empty-state">暂无订单</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>订单号</th>
                    <th>联系方式</th>
                    <th class="num">金额</th>
                    <th>状态</th>
                    <th>下单时间</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($recentOrders as $order): ?>
                    <tr>
                        <td class="mono"><?= e($order['order_no']) ?></td>
                        <td><?= e($order['contact']) ?></td>
                        <td class="num">¥<?= e(money($order['pay_amount'])) ?></td>
                        <td>
                            <span class="badge <?= e(order_status_class((int) $order['status'])) ?>">
                                <?= e(order_status_text((int) $order['status'])) ?>
                            </span>
                        </td>
                        <td><?= e($order['created_at']) ?></td>
                        <td class="text-right">
                            <a class="btn btn-outline btn-sm"
                               href="<?= e(url('admin/orders.php?view=detail&order_no=' . urlencode($order['order_no']))) ?>">详情</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<h2>库存预警</h2>
<section class="card">
    <?php if ($lowStock === []): ?>
        <div class="empty-state">所有上架商品库存充足</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>商品</th>
                    <th class="num">可用库存</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($lowStock as $item): ?>
                    <tr>
                        <td><?= e($item['name']) ?></td>
                        <td class="num">
                            <?php if ((int) $item['stock'] === 0): ?>
                                <span class="badge badge-danger">缺货</span>
                            <?php else: ?>
                                <span class="badge badge-warn"><?= (int) $item['stock'] ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="text-right">
                            <a class="btn btn-outline btn-sm"
                               href="<?= e(url('admin/cards.php?product_id=' . (int) $item['id'])) ?>">补货</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php admin_footer(); ?>
