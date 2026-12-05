<?php
/**
 * 优惠码管理：新增 / 编辑 / 启停 / 删除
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

    switch ($action) {
        case 'save':
            $id        = int_input('id');
            $code      = strtoupper(input('code'));
            $type      = input('type') === 'percent' ? 'percent' : 'fixed';
            $value     = (float) input('value');
            $minAmount = max(0.0, (float) input('min_amount'));
            $maxUses   = max(0, int_input('max_uses'));
            $expireAt  = input('expire_at');
            $status    = int_input('status') === 1 ? 1 : 0;

            if ($code === '' || !preg_match('/^[A-Z0-9_-]{3,32}$/', $code)) {
                flash('error', '优惠码需为 3-32 位字母、数字、下划线或连字符');
                redirect('admin/coupons.php');
            }
            if ($type === 'percent' && ($value < 1 || $value > 99)) {
                flash('error', '折扣类型取值范围为 1-99（如 80 表示 8 折）');
                redirect('admin/coupons.php');
            }
            if ($type === 'fixed' && $value <= 0) {
                flash('error', '减免金额必须大于 0');
                redirect('admin/coupons.php');
            }

            $expireAt = $expireAt !== '' ? $expireAt . ' 23:59:59' : null;

            // 唯一性检查
            $chk = $pdo->prepare('SELECT id FROM coupons WHERE UPPER(code) = ? AND id != ?');
            $chk->execute([$code, $id]);
            if ($chk->fetch()) {
                flash('error', '优惠码已存在');
                redirect('admin/coupons.php');
            }

            if ($id > 0) {
                $pdo->prepare(
                    'UPDATE coupons SET code = ?, type = ?, value = ?, min_amount = ?,
                     max_uses = ?, expire_at = ?, status = ? WHERE id = ?'
                )->execute([$code, $type, $value, $minAmount, $maxUses, $expireAt, $status, $id]);
                flash('success', '优惠码已更新');
            } else {
                $pdo->prepare(
                    'INSERT INTO coupons (code, type, value, min_amount, max_uses, used_count, status, expire_at, created_at)
                     VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)'
                )->execute([$code, $type, $value, $minAmount, $maxUses, $status, $expireAt, now()]);
                flash('success', '优惠码已创建');
            }
            redirect('admin/coupons.php');
            break;

        case 'toggle':
            $id = int_input('id');
            $pdo->prepare('UPDATE coupons SET status = CASE status WHEN 1 THEN 0 ELSE 1 END WHERE id = ?')
                ->execute([$id]);
            flash('success', '状态已切换');
            redirect('admin/coupons.php');
            break;

        case 'delete':
            $id = int_input('id');
            $pdo->prepare('DELETE FROM coupons WHERE id = ?')->execute([$id]);
            flash('success', '优惠码已删除');
            redirect('admin/coupons.php');
            break;
    }
}

/* ============================================================
 * 2. 列表 + 新增表单
 * ============================================================ */
$editId = int_input('edit');
$editing = null;
if ($editId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM coupons WHERE id = ?');
    $stmt->execute([$editId]);
    $editing = $stmt->fetch() ?: null;
}

$coupons = $pdo->query('SELECT * FROM coupons ORDER BY id DESC')->fetchAll();

admin_header('优惠码');
?>

<div class="form-section" style="max-width:760px">
    <section class="card mb-2">
        <div class="card-header">
            <h3><?= $editing ? '编辑优惠码：' . e($editing['code']) : '新增优惠码' ?></h3>
            <?php if ($editing): ?>
                <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/coupons.php')) ?>">取消编辑</a>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <form method="post" action="<?= e(url('admin/coupons.php')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">

                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">优惠码 <span class="req">*</span></label>
                        <input class="form-control" type="text" name="code" required
                               value="<?= e($editing['code'] ?? '') ?>" placeholder="如 NEW2026">
                    </div>
                    <div class="form-group">
                        <label class="form-label">类型</label>
                        <select class="form-select" name="type">
                            <option value="fixed" <?= ($editing['type'] ?? '') === 'fixed' ? 'selected' : '' ?>>
                                固定金额减免
                            </option>
                            <option value="percent" <?= ($editing['type'] ?? '') === 'percent' ? 'selected' : '' ?>>
                                百分比折扣
                            </option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">数值 <span class="req">*</span></label>
                        <input class="form-control" type="number" step="0.01" name="value" required
                               value="<?= e($editing['value'] ?? '') ?>">
                        <div class="form-hint">固定：减免金额；折扣：80 = 8 折</div>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">最低订单金额</label>
                        <input class="form-control" type="number" step="0.01" min="0" name="min_amount"
                               value="<?= e($editing['min_amount'] ?? '0') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label">可用次数（0 = 不限）</label>
                        <input class="form-control" type="number" min="0" name="max_uses"
                               value="<?= (int) ($editing['max_uses'] ?? 0) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label">过期日期（留空长期有效）</label>
                        <input class="form-control" type="date" name="expire_at"
                               value="<?= e(!empty($editing['expire_at']) ? substr($editing['expire_at'], 0, 10) : '') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label">状态</label>
                        <select class="form-select" name="status">
                            <option value="1" <?= (int) ($editing['status'] ?? 1) === 1 ? 'selected' : '' ?>>启用</option>
                            <option value="0" <?= (int) ($editing['status'] ?? 1) === 0 ? 'selected' : '' ?>>停用</option>
                        </select>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary"><?= $editing ? '保存修改' : '创建优惠码' ?></button>
            </form>
        </div>
    </section>
</div>

<section class="card">
    <div class="card-header"><h3>全部优惠码</h3></div>
    <?php if ($coupons === []): ?>
        <div class="empty-state">暂无优惠码</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>优惠码</th>
                    <th>类型</th>
                    <th class="num">数值</th>
                    <th class="num">最低金额</th>
                    <th class="num">已用 / 上限</th>
                    <th>有效期</th>
                    <th>状态</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($coupons as $coupon): ?>
                    <?php
                    $expired = !empty($coupon['expire_at']) && $coupon['expire_at'] < now();
                    ?>
                    <tr>
                        <td class="mono"><strong><?= e($coupon['code']) ?></strong></td>
                        <td><?= $coupon['type'] === 'percent' ? '折扣' : '减免' ?></td>
                        <td class="num">
                            <?= $coupon['type'] === 'percent'
                                ? e($coupon['value']) . '%（' . e(round((float) $coupon['value'] / 10, 1)) . ' 折）'
                                : '¥' . e(money($coupon['value'])) ?>
                        </td>
                        <td class="num">¥<?= e(money($coupon['min_amount'])) ?></td>
                        <td class="num">
                            <?= (int) $coupon['used_count'] ?> / <?= (int) $coupon['max_uses'] > 0 ? (int) $coupon['max_uses'] : '不限' ?>
                        </td>
                        <td>
                            <?php if (empty($coupon['expire_at'])): ?>
                                长期有效
                            <?php elseif ($expired): ?>
                                <span class="text-danger"><?= e(substr($coupon['expire_at'], 0, 10)) ?>（已过期）</span>
                            <?php else: ?>
                                <?= e(substr($coupon['expire_at'], 0, 10)) ?>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ((int) $coupon['status'] === 1 && !$expired): ?>
                                <span class="badge badge-ok">启用</span>
                            <?php else: ?>
                                <span class="badge badge-muted">停用</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-right">
                            <a class="btn btn-outline btn-sm"
                               href="<?= e(url('admin/coupons.php?edit=' . (int) $coupon['id'])) ?>">编辑</a>

                            <form method="post" action="<?= e(url('admin/coupons.php')) ?>" style="display:inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="toggle">
                                <input type="hidden" name="id" value="<?= (int) $coupon['id'] ?>">
                                <button type="submit" class="btn btn-ghost btn-sm">
                                    <?= (int) $coupon['status'] === 1 ? '停用' : '启用' ?>
                                </button>
                            </form>

                            <form method="post" action="<?= e(url('admin/coupons.php')) ?>" style="display:inline"
                                  onsubmit="return confirm('确定删除该优惠码？');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int) $coupon['id'] ?>">
                                <button type="submit" class="btn btn-ghost btn-sm text-danger">删除</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php admin_footer(); ?>
