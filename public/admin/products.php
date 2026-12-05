<?php
/**
 * 商品管理：列表 / 新增 / 编辑 / 上下架 / 删除，以及商品分类维护
 */
declare(strict_types=1);

require_once __DIR__ . '/_init.php';

require_admin();

$pdo  = db();
$view = input('view', 'list');

/* ============================================================
 * 1. 表单提交处理
 * ============================================================ */
if (is_post()) {
    require_csrf();
    $action = input('action');

    switch ($action) {
        /* ---------- 保存商品（新增或编辑） ---------- */
        case 'save_product':
            $id          = int_input('id');
            $name        = input('name');
            $subtitle    = input('subtitle');
            $categoryId  = int_input('category_id');
            $price       = (float) input('price');
            $imageUrl    = input('image_url');
            $description = input('description');
            $status      = int_input('status') === 1 ? 1 : 0;
            $sortOrder   = int_input('sort_order');

            if ($name === '') {
                flash('error', '商品名称不能为空');
                redirect('admin/products.php?view=form' . ($id > 0 ? '&id=' . $id : ''));
            }
            if ($price < 0) {
                flash('error', '商品价格不能为负数');
                redirect('admin/products.php?view=form' . ($id > 0 ? '&id=' . $id : ''));
            }

            // 分类必须存在，否则置空
            if ($categoryId > 0) {
                $chk = $pdo->prepare('SELECT id FROM categories WHERE id = ?');
                $chk->execute([$categoryId]);
                if (!$chk->fetch()) {
                    $categoryId = 0;
                }
            }

            if ($id > 0) {
                $pdo->prepare(
                    'UPDATE products
                     SET category_id = :cat, name = :name, subtitle = :sub, description = :desc,
                         price = :price, image_url = :img, status = :status, sort_order = :sort,
                         updated_at = :updated
                     WHERE id = :id'
                )->execute([
                    ':cat'     => $categoryId > 0 ? $categoryId : null,
                    ':name'    => $name,
                    ':sub'     => $subtitle,
                    ':desc'    => $description,
                    ':price'   => round($price, 2),
                    ':img'     => $imageUrl,
                    ':status'  => $status,
                    ':sort'    => $sortOrder,
                    ':updated' => now(),
                    ':id'      => $id,
                ]);
                flash('success', '商品已更新');
            } else {
                $pdo->prepare(
                    'INSERT INTO products
                     (category_id, name, subtitle, description, price, image_url, status, sort_order, created_at, updated_at)
                     VALUES (:cat, :name, :sub, :desc, :price, :img, :status, :sort, :created, :updated)'
                )->execute([
                    ':cat'     => $categoryId > 0 ? $categoryId : null,
                    ':name'    => $name,
                    ':sub'     => $subtitle,
                    ':desc'    => $description,
                    ':price'   => round($price, 2),
                    ':img'     => $imageUrl,
                    ':status'  => $status,
                    ':sort'    => $sortOrder,
                    ':created' => now(),
                    ':updated' => now(),
                ]);
                flash('success', '商品已创建，请继续添加卡密');
                redirect('admin/cards.php?product_id=' . (int) $pdo->lastInsertId());
            }
            redirect('admin/products.php');
            break;

        /* ---------- 上架 / 下架 ---------- */
        case 'toggle_product':
            $id = int_input('id');
            $pdo->prepare('UPDATE products SET status = CASE status WHEN 1 THEN 0 ELSE 1 END, updated_at = ? WHERE id = ?')
                ->execute([now(), $id]);
            flash('success', '商品状态已切换');
            redirect('admin/products.php');
            break;

        /* ---------- 删除商品（连同卡密） ---------- */
        case 'delete_product':
            $id = int_input('id');
            $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
            flash('success', '商品及其卡密已删除');
            redirect('admin/products.php');
            break;

        /* ---------- 保存分类 ---------- */
        case 'save_category':
            $id        = int_input('id');
            $name      = input('name');
            $sortOrder = int_input('sort_order');

            if ($name === '') {
                flash('error', '分类名称不能为空');
                redirect('admin/products.php?view=categories');
            }

            if ($id > 0) {
                $pdo->prepare('UPDATE categories SET name = ?, sort_order = ? WHERE id = ?')
                    ->execute([$name, $sortOrder, $id]);
                flash('success', '分类已更新');
            } else {
                $pdo->prepare('INSERT INTO categories (name, sort_order, created_at) VALUES (?, ?, ?)')
                    ->execute([$name, $sortOrder, now()]);
                flash('success', '分类已创建');
            }
            redirect('admin/products.php?view=categories');
            break;

        /* ---------- 删除分类（商品保留，变为未分类） ---------- */
        case 'delete_category':
            $id = int_input('id');
            $pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$id]);
            flash('success', '分类已删除，原分类下商品变为「未分类」');
            redirect('admin/products.php?view=categories');
            break;
    }
}

/* ============================================================
 * 2. 分类管理视图
 * ============================================================ */
if ($view === 'categories') {
    $categories = $pdo->query(
        'SELECT c.*, (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id) AS product_count
         FROM categories c ORDER BY c.sort_order ASC, c.id ASC'
    )->fetchAll();

    admin_header('商品分类');
    ?>
    <div class="admin-toolbar">
        <a class="btn btn-outline btn-sm" href="<?= e(url('admin/products.php')) ?>">← 返回商品列表</a>
    </div>

    <div class="form-section">
        <section class="card mb-2">
            <div class="card-header"><h3>新增分类</h3></div>
            <div class="card-body">
                <form method="post" action="<?= e(url('admin/products.php?view=categories')) ?>" class="form-row">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_category">
                    <div class="form-group">
                        <label class="form-label">分类名称</label>
                        <input class="form-control" type="text" name="name" required>
                    </div>
                    <div class="form-group" style="max-width:140px">
                        <label class="form-label">排序（越小越靠前）</label>
                        <input class="form-control" type="number" name="sort_order" value="0">
                    </div>
                    <div class="form-group" style="align-self:flex-end">
                        <button type="submit" class="btn btn-primary">添加</button>
                    </div>
                </form>
            </div>
        </section>

        <section class="card">
            <div class="card-header"><h3>全部分类</h3></div>
            <?php if ($categories === []): ?>
                <div class="empty-state">暂无分类</div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                        <tr>
                            <th>ID</th>
                            <th>名称</th>
                            <th class="num">排序</th>
                            <th class="num">商品数</th>
                            <th></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($categories as $cat): ?>
                            <tr>
                                <td><?= (int) $cat['id'] ?></td>
                                <td>
                                    <form method="post" action="<?= e(url('admin/products.php?view=categories')) ?>"
                                          class="flex gap-1" data-no-double>
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="save_category">
                                        <input type="hidden" name="id" value="<?= (int) $cat['id'] ?>">
                                        <input class="form-control" type="text" name="name"
                                               value="<?= e($cat['name']) ?>" style="max-width:180px">
                                        <input class="form-control" type="number" name="sort_order"
                                               value="<?= (int) $cat['sort_order'] ?>" style="max-width:90px">
                                        <button type="submit" class="btn btn-outline btn-sm">保存</button>
                                    </form>
                                </td>
                                <td class="num"><?= (int) $cat['sort_order'] ?></td>
                                <td class="num"><?= (int) $cat['product_count'] ?></td>
                                <td class="text-right">
                                    <form method="post" action="<?= e(url('admin/products.php?view=categories')) ?>"
                                          onsubmit="return confirm('确定删除该分类？分类下的商品会变为未分类。');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete_category">
                                        <input type="hidden" name="id" value="<?= (int) $cat['id'] ?>">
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
    </div>
    <?php
    admin_footer();
    exit;
}

/* ============================================================
 * 3. 新增 / 编辑商品表单
 * ============================================================ */
if ($view === 'form') {
    $id      = int_input('id');
    $product = [
        'id' => 0, 'category_id' => '', 'name' => '', 'subtitle' => '', 'description' => '',
        'price' => '', 'image_url' => '', 'status' => 1, 'sort_order' => 0,
    ];

    if ($id > 0) {
        $stmt = $pdo->prepare('SELECT * FROM products WHERE id = ?');
        $stmt->execute([$id]);
        $found = $stmt->fetch();
        if (!$found) {
            flash('error', '商品不存在');
            redirect('admin/products.php');
        }
        $product = $found;
    }

    $categories = $pdo->query('SELECT * FROM categories ORDER BY sort_order ASC, id ASC')->fetchAll();

    admin_header($id > 0 ? '编辑商品' : '新增商品');
    ?>
    <div class="admin-toolbar">
        <a class="btn btn-outline btn-sm" href="<?= e(url('admin/products.php')) ?>">← 返回商品列表</a>
    </div>

    <div class="form-section">
        <form method="post" action="<?= e(url('admin/products.php?view=form')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_product">
            <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">

            <section class="card">
                <div class="card-body">
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">商品名称 <span class="req">*</span></label>
                            <input class="form-control" type="text" name="name"
                                   value="<?= e($product['name']) ?>" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">所属分类</label>
                            <select class="form-select" name="category_id">
                                <option value="0">未分类</option>
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?= (int) $cat['id'] ?>"
                                        <?= (int) $product['category_id'] === (int) $cat['id'] ? 'selected' : '' ?>>
                                        <?= e($cat['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">副标题 / 一句话介绍</label>
                        <input class="form-control" type="text" name="subtitle" value="<?= e($product['subtitle']) ?>">
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">价格（元） <span class="req">*</span></label>
                            <input class="form-control" type="number" step="0.01" min="0" name="price"
                                   value="<?= e($product['price']) ?>" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">排序（越小越靠前）</label>
                            <input class="form-control" type="number" name="sort_order"
                                   value="<?= (int) $product['sort_order'] ?>">
                        </div>
                        <div class="form-group">
                            <label class="form-label">状态</label>
                            <select class="form-select" name="status">
                                <option value="1" <?= (int) $product['status'] === 1 ? 'selected' : '' ?>>上架</option>
                                <option value="0" <?= (int) $product['status'] === 0 ? 'selected' : '' ?>>下架</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">商品图片地址（选填）</label>
                        <input class="form-control" type="text" name="image_url"
                               value="<?= e($product['image_url']) ?>" placeholder="https://... 留空则显示文字封面">
                    </div>

                    <div class="form-group">
                        <label class="form-label">商品详情</label>
                        <textarea class="form-control" name="description" rows="8"><?= e($product['description']) ?></textarea>
                        <div class="form-hint">纯文本，换行会保留。</div>
                    </div>

                    <div class="flex gap-1">
                        <button type="submit" class="btn btn-primary">保存商品</button>
                        <a class="btn btn-ghost" href="<?= e(url('admin/products.php')) ?>">取消</a>
                    </div>
                </div>
            </section>
        </form>
    </div>
    <?php
    admin_footer();
    exit;
}

/* ============================================================
 * 4. 商品列表
 * ============================================================ */
$keyword    = input('q');
$categoryId = int_input('category_id');
$status     = input('status', '');

$where  = 'WHERE 1=1';
$params = [];

if ($keyword !== '') {
    $where .= ' AND (p.name LIKE ? OR p.subtitle LIKE ?)';
    $params[] = '%' . $keyword . '%';
    $params[] = '%' . $keyword . '%';
}
if ($categoryId > 0) {
    $where .= ' AND p.category_id = ?';
    $params[] = $categoryId;
}
if ($status !== '' && in_array($status, ['0', '1'], true)) {
    $where .= ' AND p.status = ?';
    $params[] = (int) $status;
}

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM products p {$where}");
$countStmt->execute($params);
$pg = paginate((int) $countStmt->fetchColumn());

$listSql = "SELECT p.*, c.name AS category_name,
                   (SELECT COUNT(*) FROM cards cd WHERE cd.product_id = p.id AND cd.status = 0) AS stock_avail,
                   (SELECT COUNT(*) FROM cards cd WHERE cd.product_id = p.id AND cd.status = 1) AS stock_locked,
                   (SELECT COUNT(*) FROM cards cd WHERE cd.product_id = p.id AND cd.status = 2) AS stock_sold
            FROM products p
            LEFT JOIN categories c ON c.id = p.category_id
            {$where}
            ORDER BY p.sort_order ASC, p.id DESC
            LIMIT {$pg['limit']} OFFSET {$pg['offset']}";
$listStmt = $pdo->prepare($listSql);
$listStmt->execute($params);
$products = $listStmt->fetchAll();

$categories = $pdo->query('SELECT * FROM categories ORDER BY sort_order ASC, id ASC')->fetchAll();

admin_header('商品管理');
?>

<div class="admin-toolbar">
    <form class="filter-form" method="get" action="<?= e(url('admin/products.php')) ?>" data-no-double>
        <input class="form-control" type="search" name="q" placeholder="搜索商品" value="<?= e($keyword) ?>">
        <select class="form-select" name="category_id">
            <option value="0">全部分类</option>
            <?php foreach ($categories as $cat): ?>
                <option value="<?= (int) $cat['id'] ?>" <?= $categoryId === (int) $cat['id'] ? 'selected' : '' ?>>
                    <?= e($cat['name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <select class="form-select" name="status">
            <option value="">全部状态</option>
            <option value="1" <?= $status === '1' ? 'selected' : '' ?>>上架</option>
            <option value="0" <?= $status === '0' ? 'selected' : '' ?>>下架</option>
        </select>
        <button type="submit" class="btn btn-outline">筛选</button>
    </form>

    <div class="flex gap-1">
        <a class="btn btn-outline" href="<?= e(url('admin/products.php?view=categories')) ?>">分类管理</a>
        <a class="btn btn-primary" href="<?= e(url('admin/products.php?view=form')) ?>">+ 新增商品</a>
    </div>
</div>

<section class="card">
    <?php if ($products === []): ?>
        <div class="empty-state">
            <p>暂无商品</p>
            <a class="btn btn-primary btn-sm" href="<?= e(url('admin/products.php?view=form')) ?>">新增第一个商品</a>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>ID</th>
                    <th>商品</th>
                    <th>分类</th>
                    <th class="num">价格</th>
                    <th class="num">可用</th>
                    <th class="num">锁定</th>
                    <th class="num">已售</th>
                    <th>状态</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($products as $product): ?>
                    <tr>
                        <td><?= (int) $product['id'] ?></td>
                        <td>
                            <a href="<?= e(url('admin/products.php?view=form&id=' . (int) $product['id'])) ?>">
                                <?= e($product['name']) ?>
                            </a>
                            <?php if ($product['subtitle'] !== ''): ?>
                                <div class="text-muted" style="font-size:12px"><?= e($product['subtitle']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><?= e($product['category_name'] ?? '未分类') ?></td>
                        <td class="num">¥<?= e(money($product['price'])) ?></td>
                        <td class="num"><?= (int) $product['stock_avail'] ?></td>
                        <td class="num"><?= (int) $product['stock_locked'] ?></td>
                        <td class="num"><?= (int) $product['stock_sold'] ?></td>
                        <td>
                            <?php if ((int) $product['status'] === 1): ?>
                                <span class="badge badge-ok">上架</span>
                            <?php else: ?>
                                <span class="badge badge-muted">下架</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-right">
                            <a class="btn btn-outline btn-sm"
                               href="<?= e(url('admin/cards.php?product_id=' . (int) $product['id'])) ?>">卡密</a>
                            <a class="btn btn-outline btn-sm"
                               href="<?= e(url('admin/products.php?view=form&id=' . (int) $product['id'])) ?>">编辑</a>

                            <form method="post" action="<?= e(url('admin/products.php')) ?>" style="display:inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="toggle_product">
                                <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">
                                <button type="submit" class="btn btn-ghost btn-sm">
                                    <?= (int) $product['status'] === 1 ? '下架' : '上架' ?>
                                </button>
                            </form>

                            <form method="post" action="<?= e(url('admin/products.php')) ?>" style="display:inline"
                                  onsubmit="return confirm('确定删除该商品？其下所有卡密也会一并删除，且不可恢复。');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete_product">
                                <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">
                                <button type="submit" class="btn btn-ghost btn-sm text-danger">删除</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= pagination_links($pg, 'admin/products.php') ?>
    <?php endif; ?>
</section>

<?php admin_footer(); ?>
