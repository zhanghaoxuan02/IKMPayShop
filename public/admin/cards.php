<?php
/**
 * 卡密库存管理：查看 / 批量导入 / 随机生成 / 删除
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
    $action    = input('action');
    $productId = int_input('product_id');

    // 校验商品存在
    $productStmt = $pdo->prepare('SELECT id, name FROM products WHERE id = ?');
    $productStmt->execute([$productId]);
    $product = $productStmt->fetch();

    switch ($action) {
        /* ---------- 批量导入 ---------- */
        case 'add_batch':
            if (!$product) {
                flash('error', '请选择有效的商品');
                break;
            }

            $raw  = (string) ($_POST['codes'] ?? '');
            $note = input('note');
            $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];

            $inserted = 0;
            $skipped  = 0;
            $stmt = $pdo->prepare(
                'INSERT OR IGNORE INTO cards (product_id, card_code, note, status, created_at)
                 VALUES (?, ?, ?, 0, ?)'
            );

            $pdo->beginTransaction();
            try {
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line === '') {
                        continue;
                    }

                    // 支持「卡密----备注」或「卡密<TAB>备注」两种格式
                    $cardNote = $note;
                    if (str_contains($line, '----')) {
                        [$code, $extra] = explode('----', $line, 2);
                        $code     = trim($code);
                        $cardNote = trim($extra) !== '' ? trim($extra) : $note;
                    } elseif (str_contains($line, "\t")) {
                        [$code, $extra] = explode("\t", $line, 2);
                        $code     = trim($code);
                        $cardNote = trim($extra) !== '' ? trim($extra) : $note;
                    } else {
                        $code = $line;
                    }

                    if ($code === '' || mb_strlen($code) > 200) {
                        $skipped++;
                        continue;
                    }

                    $stmt->execute([$productId, $code, mb_substr($cardNote, 0, 100), now()]);
                    if ($stmt->rowCount() > 0) {
                        $inserted++;
                    } else {
                        $skipped++;   // 卡密重复（唯一索引冲突）
                    }
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                error_log('[cards add_batch] ' . $e->getMessage());
                flash('error', '导入失败：' . $e->getMessage());
                redirect('admin/cards.php?product_id=' . $productId);
            }

            flash(
                $inserted > 0 ? 'success' : 'warning',
                "导入完成：成功 {$inserted} 条，跳过 {$skipped} 条（重复或格式无效）"
            );
            break;

        /* ---------- 随机生成 ---------- */
        case 'generate':
            if (!$product) {
                flash('error', '请选择有效的商品');
                break;
            }

            $count  = max(1, min(1000, int_input('count', 10)));
            $length = max(8, min(32, int_input('length', 16)));
            $prefix = preg_replace('/[^A-Za-z0-9_-]/', '', input('prefix')) ?? '';
            $note   = input('note');

            $stmt = $pdo->prepare(
                'INSERT OR IGNORE INTO cards (product_id, card_code, note, status, created_at)
                 VALUES (?, ?, ?, 0, ?)'
            );

            $inserted = 0;
            $pdo->beginTransaction();
            try {
                $attempts = 0;
                while ($inserted < $count && $attempts < $count * 3) {
                    $attempts++;
                    $body = implode('-', str_split(random_string($length), 4));
                    $code = $prefix !== '' ? $prefix . '-' . $body : $body;

                    $stmt->execute([$productId, $code, mb_substr($note, 0, 100), now()]);
                    if ($stmt->rowCount() > 0) {
                        $inserted++;
                    }
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                error_log('[cards generate] ' . $e->getMessage());
                flash('error', '生成失败：' . $e->getMessage());
                redirect('admin/cards.php?product_id=' . $productId);
            }

            flash('success', "已生成 {$inserted} 条卡密");
            break;

        /* ---------- 删除单条 / 批量删除 ---------- */
        case 'delete':
            $ids = $_POST['ids'] ?? [];
            if (!is_array($ids)) {
                $ids = [$ids];
            }
            $ids = array_values(array_filter(array_map('intval', $ids), static fn ($v) => $v > 0));

            if ($ids !== []) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                // 仅允许删除未售/未锁定的卡密，避免影响进行中的订单
                $stmt = $pdo->prepare("DELETE FROM cards WHERE status = 0 AND id IN ({$placeholders})");
                $stmt->execute($ids);
                flash('success', '已删除 ' . $stmt->rowCount() . ' 条未售卡密（已售/锁定中的卡密不会被删除）');
            }
            break;

        /* ---------- 清理已售卡密 ---------- */
        case 'delete_sold':
            if ($product) {
                $stmt = $pdo->prepare('DELETE FROM cards WHERE product_id = ? AND status = 2');
                $stmt->execute([$productId]);
                flash('success', '已清理 ' . $stmt->rowCount() . ' 条已售卡密');
            }
            break;
    }

    redirect('admin/cards.php' . ($productId > 0 ? '?product_id=' . $productId : ''));
}

/* ============================================================
 * 2. 卡密列表
 * ============================================================ */
$productId = int_input('product_id');
$status    = input('status', '');
$keyword   = input('q');
$activated = input('activated', '');

$where  = 'WHERE 1=1';
$params = [];

if ($productId > 0) {
    $where .= ' AND c.product_id = ?';
    $params[] = $productId;
}
if ($status !== '' && in_array($status, ['0', '1', '2'], true)) {
    $where .= ' AND c.status = ?';
    $params[] = (int) $status;
}
if ($keyword !== '') {
    $where .= ' AND c.card_code LIKE ?';
    $params[] = '%' . $keyword . '%';
}
if ($activated === '1') {
    $where .= ' AND c.activated_at IS NOT NULL';
} elseif ($activated === '0') {
    $where .= ' AND c.activated_at IS NULL';
}

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM cards c {$where}");
$countStmt->execute($params);
$pg = paginate((int) $countStmt->fetchColumn(), 30);

$listSql = "SELECT c.*, p.name AS product_name, o.order_no
            FROM cards c
            LEFT JOIN products p ON p.id = c.product_id
            LEFT JOIN orders o ON o.id = c.order_id
            {$where}
            ORDER BY c.id DESC
            LIMIT {$pg['limit']} OFFSET {$pg['offset']}";
$listStmt = $pdo->prepare($listSql);
$listStmt->execute($params);
$cards = $listStmt->fetchAll();

$products = $pdo->query(
    'SELECT p.id, p.name,
            (SELECT COUNT(*) FROM cards c WHERE c.product_id = p.id AND c.status = 0) AS stock
     FROM products p ORDER BY p.sort_order ASC, p.id ASC'
)->fetchAll();

admin_header('卡密库存');
?>

<div class="admin-toolbar">
    <form class="filter-form" method="get" action="<?= e(url('admin/cards.php')) ?>" data-no-double>
        <select class="form-select" name="product_id">
            <option value="0">全部商品</option>
            <?php foreach ($products as $p): ?>
                <option value="<?= (int) $p['id'] ?>" <?= $productId === (int) $p['id'] ? 'selected' : '' ?>>
                    <?= e($p['name']) ?>（库存 <?= (int) $p['stock'] ?>）
                </option>
            <?php endforeach; ?>
        </select>
        <select class="form-select" name="status">
            <option value="">全部状态</option>
            <option value="0" <?= $status === '0' ? 'selected' : '' ?>>未售</option>
            <option value="1" <?= $status === '1' ? 'selected' : '' ?>>锁定中</option>
            <option value="2" <?= $status === '2' ? 'selected' : '' ?>>已售</option>
        </select>
        <select class="form-select" name="activated">
            <option value="">全部核销状态</option>
            <option value="1" <?= $activated === '1' ? 'selected' : '' ?>>已激活</option>
            <option value="0" <?= $activated === '0' ? 'selected' : '' ?>>未激活</option>
        </select>
        <input class="form-control" type="search" name="q" placeholder="搜索卡密" value="<?= e($keyword) ?>">
        <button type="submit" class="btn btn-outline">筛选</button>
    </form>
</div>

<div class="form-section" style="max-width:none">
    <div class="form-row">
        <!-- 批量导入 -->
        <section class="card" style="flex:1 1 380px">
            <div class="card-header"><h3>批量导入卡密</h3></div>
            <div class="card-body">
                <form method="post" action="<?= e(url('admin/cards.php')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_batch">

                    <div class="form-group">
                        <label class="form-label">目标商品 <span class="req">*</span></label>
                        <select class="form-select" name="product_id" required>
                            <option value="">请选择商品</option>
                            <?php foreach ($products as $p): ?>
                                <option value="<?= (int) $p['id'] ?>" <?= $productId === (int) $p['id'] ? 'selected' : '' ?>>
                                    <?= e($p['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label">卡密内容 <span class="req">*</span></label>
                        <textarea class="form-control" name="codes" rows="6" required
                                  placeholder="每行一条卡密&#10;支持格式：卡密 或 卡密----备注"></textarea>
                        <div class="form-hint">重复的卡密会自动跳过。</div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">统一备注（选填）</label>
                        <input class="form-control" type="text" name="note" placeholder="如：2026-12 批次">
                    </div>

                    <button type="submit" class="btn btn-primary">导入</button>
                </form>
            </div>
        </section>

        <!-- 随机生成 -->
        <section class="card" style="flex:1 1 380px">
            <div class="card-header"><h3>随机生成卡密</h3></div>
            <div class="card-body">
                <form method="post" action="<?= e(url('admin/cards.php')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="generate">

                    <div class="form-group">
                        <label class="form-label">目标商品 <span class="req">*</span></label>
                        <select class="form-select" name="product_id" required>
                            <option value="">请选择商品</option>
                            <?php foreach ($products as $p): ?>
                                <option value="<?= (int) $p['id'] ?>" <?= $productId === (int) $p['id'] ? 'selected' : '' ?>>
                                    <?= e($p['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">生成数量</label>
                            <input class="form-control" type="number" name="count" value="10" min="1" max="1000">
                        </div>
                        <div class="form-group">
                            <label class="form-label">随机位长度</label>
                            <input class="form-control" type="number" name="length" value="16" min="8" max="32">
                        </div>
                        <div class="form-group">
                            <label class="form-label">前缀（选填）</label>
                            <input class="form-control" type="text" name="prefix" placeholder="如 IKM">
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">备注（选填）</label>
                        <input class="form-control" type="text" name="note" placeholder="如：自动生成">
                    </div>

                    <button type="submit" class="btn btn-primary">生成</button>
                    <div class="form-hint mt-1">示例：IKM-8F3A-92KD-7QW1（每 4 位一组，自动去重）。</div>
                </form>
            </div>
        </section>
    </div>
</div>

<!-- 卡密列表 -->
<form method="post" action="<?= e(url('admin/cards.php')) ?>" id="cardListForm">
    <?= csrf_field() ?>
    <input type="hidden" name="product_id" value="<?= (int) $productId ?>">

    <section class="card mt-2">
        <div class="card-header">
            <h3>卡密列表</h3>
            <div class="flex gap-1">
                <button type="submit" name="action" value="delete" class="btn btn-outline btn-sm"
                        onclick="return confirm('确定删除选中的未售卡密？');">删除选中</button>
                <?php if ($productId > 0): ?>
                    <button type="submit" class="btn btn-ghost btn-sm text-danger"
                            name="action" value="delete_sold"
                            onclick="return confirm('确定清理该商品全部已售卡密？此操作不可恢复。');">
                        清理已售
                    </button>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($cards === []): ?>
            <div class="empty-state">暂无卡密</div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th style="width:36px"><input type="checkbox" id="checkAll"></th>
                        <th>ID</th>
                        <th>卡密</th>
                        <th>商品</th>
                        <th>状态</th>
                        <th>核销</th>
                        <th>备注</th>
                        <th>关联订单</th>
                        <th>创建时间</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($cards as $card): ?>
                        <?php $cardStatus = (int) $card['status']; ?>
                        <tr>
                            <td>
                                <?php if ($cardStatus === 0): ?>
                                    <input type="checkbox" name="ids[]" value="<?= (int) $card['id'] ?>">
                                <?php endif; ?>
                            </td>
                            <td><?= (int) $card['id'] ?></td>
                            <td class="mono"><?= e($card['card_code']) ?></td>
                            <td><?= e($card['product_name'] ?? '-') ?></td>
                            <td>
                                <?php if ($cardStatus === 0): ?>
                                    <span class="badge badge-ok">未售</span>
                                <?php elseif ($cardStatus === 1): ?>
                                    <span class="badge badge-warn">锁定中</span>
                                <?php else: ?>
                                    <span class="badge badge-muted">已售</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($card['activated_at'])): ?>
                                    <span class="badge badge-primary">已激活</span>
                                    <div class="text-muted" style="font-size:12px"><?= e($card['activated_at']) ?></div>
                                    <?php if ($card['machine_code'] !== ''): ?>
                                        <div class="text-muted mono" style="font-size:12px"><?= e($card['machine_code']) ?></div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="text-muted">-</span>
                                <?php endif; ?>
                            </td>
                            <td><?= e($card['note']) ?></td>
                            <td class="mono">
                                <?php if ($card['order_no']): ?>
                                    <a href="<?= e(url('admin/orders.php?view=detail&order_no=' . urlencode($card['order_no']))) ?>">
                                        <?= e($card['order_no']) ?>
                                    </a>
                                <?php else: ?>
                                    -
                                <?php endif; ?>
                            </td>
                            <td><?= e($card['created_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?= pagination_links($pg, 'admin/cards.php') ?>
        <?php endif; ?>
    </section>
</form>

<script>
    // 全选 / 取消全选（仅未售卡密有复选框）
    (function () {
        var checkAll = document.getElementById('checkAll');
        if (!checkAll) { return; }
        checkAll.addEventListener('change', function () {
            document.querySelectorAll('input[name="ids[]"]').forEach(function (box) {
                box.checked = checkAll.checked;
            });
        });
    })();
</script>

<?php admin_footer(); ?>
