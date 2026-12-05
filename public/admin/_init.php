<?php
/**
 * 管理后台公共入口
 * ------------------------------------------------------------
 * 所有后台页面第一行 require 本文件，即可完成：
 *   登录校验、CSRF 工具、分页工具、后台布局函数
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

/** 当前登录管理员，未登录返回 null */
function current_admin(): ?array
{
    if (empty($_SESSION['admin_id'])) {
        return null;
    }
    $stmt = db()->prepare('SELECT id, username, last_login_at FROM admins WHERE id = ?');
    $stmt->execute([(int) $_SESSION['admin_id']]);
    $admin = $stmt->fetch();
    return $admin === false ? null : $admin;
}

/** 强制登录，未登录跳转登录页 */
function require_admin(): array
{
    $admin = current_admin();
    if (!$admin) {
        redirect('admin/login.php');
    }
    return $admin;
}

/**
 * 分页工具（paginate / pagination_links）与全局助手均已由 app/helpers.php 提供，
 * 后台页面直接调用即可。
 */

/** 后台布局：头部 + 侧边栏 */
function admin_header(string $title): void
{
    $admin = require_admin();
    $current = basename($_SERVER['SCRIPT_NAME'] ?? '');

    $nav = [
        'index.php'      => '仪表盘',
        'products.php'   => '商品管理',
        'cards.php'      => '卡密库存',
        'orders.php'     => '订单管理',
        'users.php'      => '用户管理',
        'coupons.php'    => '优惠码',
        'api.php'        => '核销 API',
        'manage_api.php' => '开放 API',
        'settings.php'   => '系统设置',
    ];
    ?>
    <!DOCTYPE html>
    <html lang="zh-CN">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?= e($title) ?> - <?= e(setting('site_name', 'IKMPayShop')) ?> 后台</title>
        <link rel="stylesheet" href="<?= e(url('assets/css/style.css')) ?>">
        <link rel="stylesheet" href="<?= e(url('admin/assets/admin.css')) ?>">
    </head>
    <body class="admin-body">
    <div class="admin-layout">
        <!-- 侧边栏 -->
        <aside class="admin-sidebar">
            <div class="admin-brand">
                <span class="brand-mark">IKM</span>
                <div>
                    <strong><?= e(setting('site_name', 'IKMPayShop')) ?></strong>
                    <small>管理后台</small>
                </div>
            </div>

            <nav class="admin-nav">
                <?php foreach ($nav as $file => $label): ?>
                    <a href="<?= e(url('admin/' . $file)) ?>"
                       class="<?= $current === $file ? 'active' : '' ?>"><?= e($label) ?></a>
                <?php endforeach; ?>
            </nav>

            <div class="admin-sidebar-footer">
                <a href="<?= e(url('index.php')) ?>" target="_blank">查看前台 ↗</a>
                <a href="<?= e(url('admin/logout.php')) ?>">退出登录</a>
            </div>
        </aside>

        <!-- 主内容 -->
        <div class="admin-main">
            <header class="admin-topbar">
                <h1><?= e($title) ?></h1>
                <div class="admin-user">
                    <span><?= e($admin['username']) ?></span>
                </div>
            </header>

            <div class="admin-content">
                <?php foreach (flashes() as $flash): ?>
                    <div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div>
                <?php endforeach; ?>
    <?php
}

/** 后台布局：收尾 */
function admin_footer(): void
{
    ?>
            </div>
        </div>
    </div>
    </body>
    </html>
    <?php
}
