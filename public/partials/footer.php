<?php
/**
 * 前台公共底部
 */
declare(strict_types=1);

$contactInfo = setting('contact_info');
?>
</main>

<footer class="site-footer">
    <div class="container footer-inner">
        <div class="footer-col">
            <strong><?= e(setting('site_name', 'IKMPayShop')) ?></strong>
            <p><?= e(setting('site_subtitle')) ?></p>
        </div>
        <div class="footer-col">
            <strong>帮助</strong>
            <p><a href="<?= e(url('account.php')) ?>">我的订单</a></p>
            <p><a href="<?= e(url('cart.php')) ?>">购物车</a></p>
        </div>
        <div class="footer-col">
            <strong>联系</strong>
            <p><?= e($contactInfo !== '' ? $contactInfo : '暂无联系方式') ?></p>
        </div>
    </div>
    <div class="container footer-bottom">
        <span>&copy; <?= date('Y') ?> <?= e(setting('site_name', 'IKMPayShop')) ?></span>
        <span>Powered by IKMPayShop</span>
    </div>
</footer>

<!-- 全局提示容器 -->
<div class="toast-container" id="toastContainer"></div>

<script>
    // 供 app.js 使用的全局配置
    window.IKM = {
        baseUrl: <?= json_encode(BASE_URL, JSON_UNESCAPED_SLASHES) ?>,
        csrfToken: <?= json_encode(csrf_token()) ?>
    };
</script>
<script src="<?= e(url('assets/js/app.js')) ?>"></script>
</body>
</html>
