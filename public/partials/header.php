<?php
/**
 * 前台公共头部
 * 使用方式：在页面顶部设置 $pageTitle 后 include 本文件。
 */
declare(strict_types=1);

use App\Services\Auth;
use App\Services\Cart;

$siteName     = setting('site_name', 'IKMPayShop');
$siteSubtitle = setting('site_subtitle');
$announcement = setting('announcement');
$cartCount    = Cart::count();
$currentUser  = Auth::user();
$currentPage  = basename($_SERVER['SCRIPT_NAME'] ?? '');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e(isset($pageTitle) ? $pageTitle . ' - ' . $siteName : $siteName) ?></title>
    <meta name="description" content="<?= e($siteSubtitle) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/css/style.css')) ?>">
</head>
<body>
<!-- 顶部导航 -->
<header class="site-header">
    <div class="container header-inner">
        <a class="brand" href="<?= e(url('index.php')) ?>">
            <span class="brand-mark">IKM</span>
            <span class="brand-text">
                <strong><?= e($siteName) ?></strong>
                <small><?= e($siteSubtitle) ?></small>
            </span>
        </a>

        <nav class="site-nav">
            <a href="<?= e(url('index.php')) ?>" class="<?= $currentPage === 'index.php' ? 'active' : '' ?>">商品</a>

            <?php if ($currentUser): ?>
                <a href="<?= e(url('account.php')) ?>"
                   class="<?= in_array($currentPage, ['account.php', 'order.php'], true) ? 'active' : '' ?>">我的订单</a>
            <?php endif; ?>

            <a href="<?= e(url('cart.php')) ?>" class="cart-link <?= $currentPage === 'cart.php' ? 'active' : '' ?>">
                购物车
                <span class="cart-badge" id="cartBadge"><?= (int) $cartCount ?></span>
            </a>

            <?php if ($currentUser): ?>
                <a href="<?= e(url('logout.php')) ?>" title="<?= e($currentUser['email']) ?>">退出</a>
            <?php else: ?>
                <a href="<?= e(url('login.php')) ?>" class="<?= $currentPage === 'login.php' ? 'active' : '' ?>">登录</a>
                <a href="<?= e(url('register.php')) ?>" class="<?= $currentPage === 'register.php' ? 'active' : '' ?>">注册</a>
            <?php endif; ?>
        </nav>
    </div>
</header>

<?php if ($announcement !== ''): ?>
    <div class="announcement">
        <div class="container"><?= e($announcement) ?></div>
    </div>
<?php endif; ?>

<main class="container main-content">
    <?php foreach (flashes() as $flash): ?>
        <div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div>
    <?php endforeach; ?>
