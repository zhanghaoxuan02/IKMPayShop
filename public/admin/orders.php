<?php
/**
 * 订单管理：列表筛选、订单详情、手动确认支付 / 取消 / 退款
 */
declare(strict_types=1);

require_once __DIR__ . '/_init.php';

use App\Services\OrderService;

require_admin();

$pdo  = db();
$view = input('view', 'list');

/* ============================================================
 * 1. 表单提交处理
 * ============================================================ */
if (is_post()) {
    require_csrf();
    $action  = input('action');
    $orderNo = input('order_no');
    $order   = OrderService::findByNo($orderNo);

    if (!$order) {
        flash('error', '订单不存在');
        redirect('admin/orders.php');
    }

    switch ($action) {
        /* ---------- 手动确认支付（线下收款场景） ---------- */
        case 'mark_paid':
            if ((int) $order['status'] === 0) {
                $result = OrderService::markPaid(
                    $orderNo,
                    'MANUAL' . date('YmdHis'),
                    'manual',
                    (float) $order['pay_amount']
                );
                flash($result['ok'] ? 'success' : 'error', $result['ok'] ? '已确认支付并发放卡密' : ($result['message'] ?? '操作失败'));
            } else {
                flash('warning', '只有待支付订单可以手动确认');
            }
            break;

        /* ---------- 取消订单（释放卡密） ---------- */
        case 'cancel':
            $cancelled = OrderService::cancel($orderNo);
            flash($cancelled ? 'success' : 'warning',
                $cancelled ? '订单已取消，卡密已释放' : '只有待支付订单可以取消');
            break;

        /* ---------- 标记退款 ---------- */
        case 'refund':
            if (OrderService::refund($orderNo)) {
                flash('success', '已标记为退款，请自行在支付平台完成资金退回');
            } else {
                flash('warning', '只有已支付订单可以标记退款');
            }
            break;
    }

    redirect('admin/orders.php?view=detail&order_no=' . urlencode($orderNo));
}

/* ============================================================
 * 2. 订单详情
 * ============================================================ */
if ($view === 'detail') {
    $orderNo = input('order_no');
    $order   = $orderNo !== '' ? OrderService::findByNo($orderNo) : null;

    if (!$order) {
        flash('error', '订单不存在');
        redirect('admin/orders.php');
    }

    $orderId = (int) $order['id'];
    $status  = (int) $order['status'];
    $items   = OrderService::items($orderId);
    $cards   = OrderService::cards($orderId);

    $logStmt = $pdo->prepare('SELECT * FROM payment_logs WHERE order_no = ? ORDER BY id DESC LIMIT 20');
    $logStmt->execute([$orderNo]);
    $logs = $logStmt->fetchAll();

    admin_header('订单详情');
    ?>
    <div class="admin-toolbar">
        <a class="btn btn-outline btn-sm" href="<?= e(url('admin/orders.php')) ?>">← 返回订单列表</a>
    </div>

    <div class="form-section" style="max-width:none">
        <!-- 概要 -->
        <section class="card mb-2">
            <div class="card-header">
                <h3 class="mono"><?= e($orderNo) ?></h3>
                <span class="badge <?= e(order_status_class($status)) ?>"><?= e(order_status_text($status)) ?></span>
            </div>
            <div class="card-body">
                <div class="form-row">
                    <div style="flex:1 1 260px">
                        <p class="mb-1"><strong>联系方式：</strong><?= e($order['contact']) ?></p>
                        <p class="mb-1"><strong>支付方式：</strong><?= e(pay_type_text($order['pay_type'])) ?></p>
                        <p class="mb-1"><strong>支付流水：</strong><?= e($order['trade_no'] !== '' ? $order['trade_no'] : '-') ?></p>
                        <p class="mb-1"><strong>下单 IP：</strong><?= e($order['client_ip'] !== '' ? $order['client_ip'] : '-') ?></p>
                        <p class="mb-1"><strong>备注：</strong><?= e($order['remark'] !== '' ? $order['remark'] : '-') ?></p>
                    </div>
                    <div style="flex:1 1 260px">
                        <p class="mb-1"><strong>下单时间：</strong><?= e($order['created_at']) ?></p>
                        <p class="mb-1"><strong>超时时间：</strong><?= e($order['expire_at']) ?></p>
                        <p class="mb-1"><strong>支付时间：</strong><?= e($order['paid_at'] ?? '-') ?></p>
                        <p class="mb-1"><strong>取消时间：</strong><?= e($order['cancelled_at'] ?? '-') ?></p>
                        <p class="mb-1"><strong>优惠码：</strong><?= e($order['coupon_code'] !== '' ? $order['coupon_code'] : '-') ?></p>
                    </div>
                </div>

                <div class="summary-line mt-2">
                    <span>商品合计</span>
                    <span class="amount">¥<?= e(money($order['total_amount'])) ?></span>
                </div>
                <div class="summary-line">
                    <span>优惠减免</span>
                    <span class="amount">-¥<?= e(money($order['discount_amount'])) ?></span>
                </div>
                <div class="summary-line total">
                    <span>应付金额</span>
                    <span class="amount">¥<?= e(money($order['pay_amount'])) ?></span>
                </div>

                <!-- 操作按钮 -->
                <div class="flex gap-1 wrap mt-2">
                    <?php if ($status === 0): ?>
                        <form method="post" action="<?= e(url('admin/orders.php')) ?>"
                              onsubmit="return confirm('确认已收到款项？将立即发放卡密。');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="mark_paid">
                            <input type="hidden" name="order_no" value="<?= e($orderNo) ?>">
                            <button type="submit" class="btn btn-primary">手动确认支付</button>
                        </form>

                        <form method="post" action="<?= e(url('admin/orders.php')) ?>"
                              onsubmit="return confirm('确定取消该订单？锁定的卡密会被释放。');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="cancel">
                            <input type="hidden" name="order_no" value="<?= e($orderNo) ?>">
                            <button type="submit" class="btn btn-outline">取消订单</button>
                        </form>
                    <?php elseif ($status === 1): ?>
                        <form method="post" action="<?= e(url('admin/orders.php')) ?>"
                              onsubmit="return confirm('确定标记为已退款？资金需自行在支付平台退回。');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="refund">
                            <input type="hidden" name="order_no" value="<?= e($orderNo) ?>">
                            <button type="submit" class="btn btn-outline">标记退款</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </section>

        <!-- 商品明细 -->
        <section class="card mb-2">
            <div class="card-header"><h3>商品明细</h3></div>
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
        </section>

        <!-- 卡密 -->
        <section class="card mb-2">
            <div class="card-header"><h3>关联卡密</h3></div>
            <?php if ($cards === []): ?>
                <div class="empty-state">暂无卡密（订单未支付或已释放）</div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                        <tr>
                            <th>ID</th>
                            <th>卡密</th>
                            <th>状态</th>
                            <th>售出时间</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($cards as $card): ?>
                            <tr>
                                <td><?= (int) $card['id'] ?></td>
                                <td class="mono"><?= e($card['card_code']) ?></td>
                                <td>
                                    <?php if ((int) $card['status'] === 2): ?>
                                        <span class="badge badge-muted">已售</span>
                                    <?php else: ?>
                                        <span class="badge badge-warn">锁定中</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= e($card['sold_at'] ?? '-') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- 支付日志 -->
        <section class="card">
            <div class="card-header"><h3>支付回调日志</h3></div>
            <?php if ($logs === []): ?>
                <div class="empty-state">暂无回调记录</div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                        <tr>
                            <th>时间</th>
                            <th>类型</th>
                            <th>内容</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($logs as $log): ?>
                            <tr>
                                <td><?= e($log['created_at']) ?></td>
                                <td><?= e($log['direction']) ?></td>
                                <td class="mono" style="max-width:520px"><?= e($log['payload']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>
    <?php
    admin_footer();
    exit;
}

/* ============================================================
 * 3. 订单列表
 * ============================================================ */
$status  = input('status', '');
$keyword = input('q');
$dateFrom = input('from');
$dateTo   = input('to');

$where  = 'WHERE 1=1';
$params = [];

if ($status !== '' && in_array($status, ['0', '1', '2', '3'], true)) {
    $where .= ' AND status = ?';
    $params[] = (int) $status;
}
if ($keyword !== '') {
    $where .= ' AND (order_no LIKE ? OR contact LIKE ? OR trade_no LIKE ?)';
    $params[] = '%' . $keyword . '%';
    $params[] = '%' . $keyword . '%';
    $params[] = '%' . $keyword . '%';
}
if ($dateFrom !== '') {
    $where .= ' AND created_at >= ?';
    $params[] = $dateFrom . ' 00:00:00';
}
if ($dateTo !== '') {
    $where .= ' AND created_at <= ?';
    $params[] = $dateTo . ' 23:59:59';
}

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM orders {$where}");
$countStmt->execute($params);
$pg = paginate((int) $countStmt->fetchColumn());

// 列表页同时统计筛选条件下的金额
$sumStmt = $pdo->prepare("SELECT COALESCE(SUM(pay_amount), 0) FROM orders {$where} AND status = 1");
$sumStmt->execute($params);
$sumPaid = (float) $sumStmt->fetchColumn();

$listSql = "SELECT * FROM orders {$where} ORDER BY id DESC LIMIT {$pg['limit']} OFFSET {$pg['offset']}";
$listStmt = $pdo->prepare($listSql);
$listStmt->execute($params);
$orders = $listStmt->fetchAll();

admin_header('订单管理');
?>

<div class="admin-toolbar">
    <form class="filter-form" method="get" action="<?= e(url('admin/orders.php')) ?>" data-no-double>
        <input class="form-control" type="search" name="q" placeholder="订单号 / 联系方式 / 流水号"
               value="<?= e($keyword) ?>">
        <select class="form-select" name="status">
            <option value="">全部状态</option>
            <option value="0" <?= $status === '0' ? 'selected' : '' ?>>待支付</option>
            <option value="1" <?= $status === '1' ? 'selected' : '' ?>>已支付</option>
            <option value="2" <?= $status === '2' ? 'selected' : '' ?>>已取消</option>
            <option value="3" <?= $status === '3' ? 'selected' : '' ?>>已退款</option>
        </select>
        <input class="form-control" type="date" name="from" value="<?= e($dateFrom) ?>">
        <input class="form-control" type="date" name="to" value="<?= e($dateTo) ?>">
        <button type="submit" class="btn btn-outline">筛选</button>
        <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/orders.php')) ?>">重置</a>
    </form>

    <div class="text-muted">
        筛选结果已支付金额：<strong class="text-danger">¥<?= e(money($sumPaid)) ?></strong>
    </div>
</div>

<section class="card">
    <?php if ($orders === []): ?>
        <div class="empty-state">暂无订单</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>订单号</th>
                    <th>联系方式</th>
                    <th class="num">金额</th>
                    <th>支付方式</th>
                    <th>状态</th>
                    <th>下单时间</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($orders as $order): ?>
                    <tr>
                        <td class="mono"><?= e($order['order_no']) ?></td>
                        <td><?= e($order['contact']) ?></td>
                        <td class="num">¥<?= e(money($order['pay_amount'])) ?></td>
                        <td><?= e(pay_type_text($order['pay_type'])) ?></td>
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
        <?= pagination_links($pg, 'admin/orders.php') ?>
    <?php endif; ?>
</section>

<?php admin_footer(); ?>
