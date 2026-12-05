<?php
/**
 * 用户管理：查看注册用户、禁用 / 启用、删除
 */
declare(strict_types=1);

require_once __DIR__ . '/_init.php';

require_admin();

$pdo = db();

/* ============================================================
 * 1. 表单提交处理
 * ============================================================ */
if (is_post()) {
    require_csrf();
    $action = input('action');
    $userId = int_input('user_id');

    switch ($action) {
        case 'toggle':
            $pdo->prepare('UPDATE users SET status = CASE status WHEN 1 THEN 0 ELSE 1 END WHERE id = ?')
                ->execute([$userId]);
            flash('success', '账号状态已切换');
            break;

        case 'delete':
            // 删除用户时保留其历史订单，仅解除绑定
            $pdo->beginTransaction();
            try {
                $pdo->prepare('UPDATE orders SET user_id = NULL WHERE user_id = ?')->execute([$userId]);
                $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
                $pdo->commit();
                flash('success', '用户已删除（历史订单保留，联系方式仍可在订单中查看）');
            } catch (\Throwable $e) {
                $pdo->rollBack();
                error_log('[admin/users delete] ' . $e->getMessage());
                flash('error', '删除失败');
            }
            break;
    }

    redirect('admin/users.php');
}

/* ============================================================
 * 2. 用户列表
 * ============================================================ */
$keyword = input('q');

$where  = 'WHERE 1=1';
$params = [];

if ($keyword !== '') {
    $where .= ' AND u.email LIKE ?';
    $params[] = '%' . $keyword . '%';
}

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM users u {$where}");
$countStmt->execute($params);
$pg = paginate((int) $countStmt->fetchColumn());

$listSql = "SELECT u.*,
                    (SELECT COUNT(*) FROM orders o WHERE o.user_id = u.id) AS order_count,
                    (SELECT COALESCE(SUM(pay_amount), 0) FROM orders o WHERE o.user_id = u.id AND o.status = 1) AS paid_total
             FROM users u
             {$where}
             ORDER BY u.id DESC
             LIMIT {$pg['limit']} OFFSET {$pg['offset']}";
$listStmt = $pdo->prepare($listSql);
$listStmt->execute($params);
$users = $listStmt->fetchAll();

admin_header('用户管理');
?>

<div class="admin-toolbar">
    <form class="filter-form" method="get" action="<?= e(url('admin/users.php')) ?>" data-no-double>
        <input class="form-control" type="search" name="q" placeholder="搜索邮箱" value="<?= e($keyword) ?>">
        <button type="submit" class="btn btn-outline">筛选</button>
        <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/users.php')) ?>">重置</a>
    </form>
</div>

<section class="card">
    <?php if ($users === []): ?>
        <div class="empty-state">暂无注册用户</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>ID</th>
                    <th>邮箱</th>
                    <th class="num">订单数</th>
                    <th class="num">消费金额</th>
                    <th>注册时间</th>
                    <th>最近登录</th>
                    <th>状态</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($users as $user): ?>
                    <tr>
                        <td><?= (int) $user['id'] ?></td>
                        <td><?= e($user['email']) ?></td>
                        <td class="num"><?= (int) $user['order_count'] ?></td>
                        <td class="num">¥<?= e(money($user['paid_total'])) ?></td>
                        <td><?= e($user['created_at']) ?></td>
                        <td><?= e($user['last_login_at'] ?? '-') ?></td>
                        <td>
                            <?php if ((int) $user['status'] === 1): ?>
                                <span class="badge badge-ok">正常</span>
                            <?php else: ?>
                                <span class="badge badge-danger">已禁用</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-right">
                            <form method="post" action="<?= e(url('admin/users.php')) ?>" style="display:inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="toggle">
                                <input type="hidden" name="user_id" value="<?= (int) $user['id'] ?>">
                                <button type="submit" class="btn btn-ghost btn-sm">
                                    <?= (int) $user['status'] === 1 ? '禁用' : '启用' ?>
                                </button>
                            </form>

                            <form method="post" action="<?= e(url('admin/users.php')) ?>" style="display:inline"
                                  onsubmit="return confirm('确定删除该用户？其历史订单会保留但解除账号绑定。');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="user_id" value="<?= (int) $user['id'] ?>">
                                <button type="submit" class="btn btn-ghost btn-sm text-danger">删除</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= pagination_links($pg, 'admin/users.php') ?>
    <?php endif; ?>
</section>

<?php admin_footer(); ?>
