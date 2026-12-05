/**
 * IKMPayShop 前台交互脚本
 * ------------------------------------------------------------
 * 依赖：页面底部由 partials/footer.php 注入的 window.IKM = { baseUrl, csrfToken }
 * 功能：加入购物车、购物车数量增减、优惠码校验、复制卡密、订单倒计时、Toast 提示
 */
(function () {
    'use strict';

    var IKM = window.IKM || {};

    /* ---------- 工具函数 ---------- */

    /** 拼接站内地址 */
    function apiUrl(path) {
        return (IKM.baseUrl || '') + '/' + path.replace(/^\//, '');
    }

    /** 弹出右下角提示 */
    function toast(message, type) {
        var container = document.getElementById('toastContainer');
        if (!container) { return; }
        var el = document.createElement('div');
        el.className = 'toast ' + (type || '');
        el.textContent = message;
        container.appendChild(el);
        setTimeout(function () {
            el.style.opacity = '0';
            el.style.transition = 'opacity .25s';
            setTimeout(function () { el.remove(); }, 260);
        }, 2200);
    }

    /** 金额格式化 */
    function money(n) {
        return (Math.round(parseFloat(n || 0) * 100) / 100).toFixed(2);
    }

    /** 统一的 POST 请求（自动携带 CSRF Token） */
    function post(path, data) {
        var body = new URLSearchParams();
        Object.keys(data).forEach(function (key) { body.append(key, data[key]); });
        body.append('csrf_token', IKM.csrfToken || '');

        return fetch(apiUrl(path), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-CSRF-Token': IKM.csrfToken || ''
            },
            body: body.toString(),
            credentials: 'same-origin'
        }).then(function (res) { return res.json(); });
    }

    /** 更新顶部购物车角标 */
    function updateBadge(count) {
        var badge = document.getElementById('cartBadge');
        if (badge && typeof count === 'number') { badge.textContent = count; }
    }

    /* ---------- 1. 加入购物车 ---------- */

    document.addEventListener('click', function (ev) {
        var btn = ev.target.closest('[data-add-cart]');
        if (!btn) { return; }

        ev.preventDefault();
        var productId = btn.getAttribute('data-add-cart');
        var qtyInput = document.getElementById('buyQuantity');
        var quantity = btn.hasAttribute('data-use-qty') && qtyInput ? qtyInput.value : 1;

        btn.disabled = true;
        post('api/cart.php', { action: 'add', product_id: productId, quantity: quantity })
            .then(function (res) {
                toast(res.message || (res.ok ? '已加入购物车' : '操作失败'), res.ok ? 'success' : 'error');
                if (res.ok) { updateBadge(res.count); }
            })
            .catch(function () { toast('网络异常，请稍后重试', 'error'); })
            .finally(function () { btn.disabled = false; });
    });

    /* ---------- 2. 购物车：数量增减 / 删除 ---------- */

    /** 修改数量后刷新该行小计与合计 */
    function syncCart(res, row) {
        updateBadge(res.count);
        if (row && typeof res.subtotal !== 'undefined') {
            var sub = row.querySelector('.row-subtotal');
            if (sub) { sub.textContent = '¥' + money(res.subtotal); }
        }
        var totalEl = document.getElementById('cartTotal');
        if (totalEl && typeof res.total !== 'undefined') {
            totalEl.textContent = '¥' + money(res.total);
        }
        if (res.count === 0) {
            // 购物车空了，直接刷新展示空状态
            window.location.reload();
        }
    }

    document.addEventListener('click', function (ev) {
        var stepBtn = ev.target.closest('[data-qty-step]');
        if (stepBtn) {
            var row = stepBtn.closest('tr[data-product-id]');
            if (!row) { return; }
            var input = row.querySelector('.qty-input');
            var delta = parseInt(stepBtn.getAttribute('data-qty-step'), 10);
            var next = Math.max(1, (parseInt(input.value, 10) || 1) + delta);
            var max = parseInt(input.getAttribute('max'), 10) || 999;
            if (next > max) {
                toast('已达库存上限', 'error');
                return;
            }
            input.value = next;
            changeQty(row, next);
            return;
        }

        var removeBtn = ev.target.closest('[data-cart-remove]');
        if (removeBtn) {
            var r = removeBtn.closest('tr[data-product-id]');
            if (!r) { return; }
            post('api/cart.php', { action: 'remove', product_id: r.getAttribute('data-product-id') })
                .then(function (res) {
                    if (res.ok) {
                        r.remove();
                        syncCart(res, null);
                    } else {
                        toast(res.message || '删除失败', 'error');
                    }
                })
                .catch(function () { toast('网络异常，请稍后重试', 'error'); });
        }
    });

    document.addEventListener('change', function (ev) {
        if (!ev.target.classList || !ev.target.classList.contains('qty-input')) { return; }
        var row = ev.target.closest('tr[data-product-id]');
        if (!row) { return; }
        var qty = Math.max(1, parseInt(ev.target.value, 10) || 1);
        var max = parseInt(ev.target.getAttribute('max'), 10) || 999;
        if (qty > max) {
            qty = max;
            toast('已达库存上限', 'error');
        }
        ev.target.value = qty;
        changeQty(row, qty);
    });

    function changeQty(row, quantity) {
        post('api/cart.php', {
            action: 'update',
            product_id: row.getAttribute('data-product-id'),
            quantity: quantity
        }).then(function (res) {
            if (res.ok) {
                syncCart(res, row);
            } else {
                toast(res.message || '更新失败', 'error');
                window.location.reload();
            }
        }).catch(function () { toast('网络异常，请稍后重试', 'error'); });
    }

    /* ---------- 3. 优惠码校验（结算页） ---------- */

    var couponBtn = document.getElementById('applyCoupon');
    if (couponBtn) {
        couponBtn.addEventListener('click', function () {
            var codeInput = document.getElementById('couponInput');
            var code = (codeInput.value || '').trim();
            if (!code) {
                toast('请输入优惠码', 'error');
                return;
            }
            couponBtn.disabled = true;
            // 「立即购买」场景需要把商品信息带上，否则服务端会按购物车金额计算
            post('api/coupon.php', {
                code: code,
                product_id: couponBtn.getAttribute('data-product-id') || 0,
                quantity: couponBtn.getAttribute('data-quantity') || 1
            })
                .then(function (res) {
                    var discountLine = document.getElementById('discountLine');
                    var discountEl = document.getElementById('discountAmount');
                    var payEl = document.getElementById('payAmount');
                    var hidden = document.getElementById('couponCode');

                    if (!res.ok) {
                        toast(res.message || '优惠码无效', 'error');
                        hidden.value = '';
                        if (discountLine) { discountLine.style.display = 'none'; }
                        if (payEl) { payEl.textContent = '¥' + money(res.total); }
                        return;
                    }

                    hidden.value = code.toUpperCase();
                    if (discountLine) { discountLine.style.display = 'flex'; }
                    if (discountEl) { discountEl.textContent = '-¥' + money(res.discount); }
                    if (payEl) { payEl.textContent = '¥' + money(res.pay_amount); }
                    toast('优惠码已应用，立减 ¥' + money(res.discount), 'success');
                })
                .catch(function () { toast('网络异常，请稍后重试', 'error'); })
                .finally(function () { couponBtn.disabled = false; });
        });
    }

    /* ---------- 4. 复制卡密 ---------- */

    document.addEventListener('click', function (ev) {
        var btn = ev.target.closest('[data-copy]');
        if (!btn) { return; }
        var text = btn.getAttribute('data-copy');

        var done = function () {
            var old = btn.textContent;
            btn.textContent = '已复制';
            setTimeout(function () { btn.textContent = old; }, 1200);
        };

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done).catch(function () { fallbackCopy(text, done); });
        } else {
            fallbackCopy(text, done);
        }
    });

    /** 旧浏览器降级复制方案 */
    function fallbackCopy(text, callback) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); callback(); } catch (e) { toast('复制失败，请手动选择', 'error'); }
        ta.remove();
    }

    /* ---------- 5. 订单支付倒计时 ---------- */

    var countdownEl = document.querySelector('[data-expire]');
    if (countdownEl) {
        var expireAt = new Date(countdownEl.getAttribute('data-expire').replace(' ', 'T')).getTime();

        var tick = function () {
            var diff = Math.floor((expireAt - Date.now()) / 1000);
            if (diff <= 0) {
                countdownEl.textContent = '订单已超时';
                var payBtn = document.getElementById('payNowBtn');
                if (payBtn) { payBtn.classList.add('disabled'); }
                return;
            }
            var m = Math.floor(diff / 60);
            var s = diff % 60;
            countdownEl.textContent = m + ' 分 ' + (s < 10 ? '0' : '') + s + ' 秒';
            setTimeout(tick, 1000);
        };
        tick();
    }

    /* ---------- 6. 提交防重复点击 ---------- */

    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        if (form.hasAttribute('data-no-double')) { return; }
        var submit = form.querySelector('button[type="submit"]');
        if (submit && !submit.disabled) {
            submit.disabled = true;
            setTimeout(function () { submit.disabled = false; }, 4000);
        }
    });
})();
