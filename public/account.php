<?php
/**
 * 我的订单：登录后即可查看全部订单与卡密，无需记忆订单号
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\Auth;
use App\Services\OrderService;

$user = Auth::requireUser('account.php');

OrderService::cancelExpired();

$pg     = paginate(OrderService::countForUser((int) $user['id']), 10);
$orders = OrderService::listForUser((int) $user['id'], $pg['limit'], $pg['offset']);

$pageTitle = '我的订单';
require __DIR__ . '/partials/header.php';
?>

<div class="order-head">
    <div>
        <h1 class="mb-0">我的订单</h1>
        <span class="text-muted"><?= e($user['email']) ?></span>
    </div>
    <a class="btn btn-outline btn-sm" href="<?= e(url('logout.php')) ?>">退出登录</a>
</div>

<section class="card">
    <?php if ($orders === []): ?>
        <div class="empty-state">
            <p>还没有订单</p>
            <a class="btn btn-primary btn-sm" href="<?= e(url('index.php')) ?>">去逛逛</a>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>下单时间</th>
                    <th>商品</th>
                    <th class="num">数量</th>
                    <th class="num">金额</th>
                    <th>状态</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($orders as $order): ?>
                    <?php $status = (int) $order['status']; ?>
                    <tr>
                        <td><?= e($order['created_at']) ?></td>
                        <td><?= e($order['item_names'] ?? '-') ?></td>
                        <td class="num"><?= (int) $order['item_qty'] ?></td>
                        <td class="num">¥<?= e(money($order['pay_amount'])) ?></td>
                        <td>
                            <span class="badge <?= e(order_status_class($status)) ?>">
                                <?= e(order_status_text($status)) ?>
                            </span>
                        </td>
                        <td class="text-right">
                            <?php if ($status === 0): ?>
                                <a class="btn btn-primary btn-sm"
                                   href="<?= e(url('pay.php?order_no=' . urlencode($order['order_no']))) ?>">去支付</a>
                            <?php endif; ?>
                            <a class="btn btn-outline btn-sm"
                               href="<?= e(url('order.php?order_no=' . urlencode($order['order_no']))) ?>">
                                <?= $status === 1 ? '查看卡密' : '详情' ?>
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= pagination_links($pg, 'account.php') ?>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/partials/footer.php'; ?>
