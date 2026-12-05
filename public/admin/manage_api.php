<?php
/**
 * 开放管理 API：开关、密钥、限流、只读模式、接口文档与调用日志
 * ------------------------------------------------------------
 * 与「核销 API」分离：核销接口给终端软件用，权限极小；
 * 本接口给站长工具用，可读写卡密、订单与统计，必须使用独立密钥。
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
            set_setting('manage_api_enabled', input('manage_api_enabled') === '1' ? '1' : '0');
            set_setting('manage_api_allow_write', input('manage_api_allow_write') === '1' ? '1' : '0');
            set_setting('manage_api_rate_limit', (string) max(1, min(100000, int_input('manage_api_rate_limit', 120))));
            flash('success', '开放 API 设置已保存');
            break;

        case 'regenerate_key':
            set_setting('manage_api_key', bin2hex(random_bytes(24)));
            flash('success', '管理 API Key 已重新生成，旧密钥立即失效');
            break;

        case 'clear_logs':
            $pdo->exec("DELETE FROM api_logs WHERE scope = 'manage'");
            flash('success', '管理 API 调用日志已清空');
            break;
    }

    redirect('admin/manage_api.php');
}

/* ============================================================
 * 2. 数据
 * ============================================================ */
$enabled    = setting('manage_api_enabled', '0') === '1';
$allowWrite = setting('manage_api_allow_write', '1') === '1';
$apiKey     = setting('manage_api_key');
$rateLimit  = (int) setting('manage_api_rate_limit', '120');

$logCount = (int) $pdo->query("SELECT COUNT(*) FROM api_logs WHERE scope = 'manage'")->fetchColumn();
$pg       = paginate($logCount, 30);
$logs     = $pdo->query(
    "SELECT * FROM api_logs WHERE scope = 'manage' ORDER BY id DESC LIMIT {$pg['limit']} OFFSET {$pg['offset']}"
)->fetchAll();

$endpoint = site_url('api/manage.php');

admin_header('开放 API');
?>

<!-- 状态概览 -->
<div class="stat-grid">
    <div class="stat-card">
        <div class="label">接口状态</div>
        <div class="value" style="font-size:20px">
            <?php if ($enabled): ?>
                <span class="badge badge-ok">已启用</span>
            <?php else: ?>
                <span class="badge badge-muted">未启用</span>
            <?php endif; ?>
        </div>
        <div class="sub">关闭后所有请求返回 403</div>
    </div>
    <div class="stat-card">
        <div class="label">写入权限</div>
        <div class="value" style="font-size:20px">
            <?php if ($allowWrite): ?>
                <span class="badge badge-ok">可读写</span>
            <?php else: ?>
                <span class="badge badge-warn">只读</span>
            <?php endif; ?>
        </div>
        <div class="sub">只读时写操作返回 403</div>
    </div>
    <div class="stat-card">
        <div class="label">累计调用</div>
        <div class="value"><?= $logCount ?></div>
        <div class="sub">限流 <?= $rateLimit ?> 次/分钟/IP</div>
    </div>
</div>

<!-- 设置 -->
<section class="card mb-2">
    <div class="card-header"><h3>接口设置</h3></div>
    <div class="card-body">
        <form method="post" action="<?= e(url('admin/manage_api.php')) ?>" class="form-row">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">

            <div class="form-group">
                <label class="form-label">管理 API Key（权限极高，请勿泄露）</label>
                <input class="form-control mono" type="text" value="<?= e($apiKey) ?>" readonly
                       onclick="this.select()">
            </div>

            <div class="form-group" style="max-width:170px">
                <label class="form-label">限流（次/分钟/IP）</label>
                <input class="form-control" type="number" name="manage_api_rate_limit" min="1" max="100000"
                       value="<?= $rateLimit ?>">
            </div>

            <div class="form-group" style="max-width:150px">
                <label class="form-label">启用接口</label>
                <div class="checkbox-row mt-1">
                    <input type="checkbox" id="manage_api_enabled" name="manage_api_enabled" value="1"
                        <?= $enabled ? 'checked' : '' ?>>
                    <label for="manage_api_enabled">启用</label>
                </div>
            </div>

            <div class="form-group" style="max-width:170px">
                <label class="form-label">允许写操作</label>
                <div class="checkbox-row mt-1">
                    <input type="checkbox" id="manage_api_allow_write" name="manage_api_allow_write" value="1"
                        <?= $allowWrite ? 'checked' : '' ?>>
                    <label for="manage_api_allow_write">允许新增/修改/删除</label>
                </div>
            </div>

            <div class="form-group" style="align-self:flex-end">
                <button type="submit" class="btn btn-primary">保存</button>
            </div>
        </form>

        <form method="post" action="<?= e(url('admin/manage_api.php')) ?>" class="mt-1"
              onsubmit="return confirm('重新生成后旧密钥立即失效，确定继续？');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="regenerate_key">
            <button type="submit" class="btn btn-outline btn-sm">重新生成管理 API Key</button>
        </form>
    </div>
</section>

<!-- 接口文档 -->
<section class="card mb-2">
    <div class="card-header"><h3>接口文档</h3></div>
    <div class="card-body">
        <div class="help-box mb-2">
            <div><strong>接口地址：</strong><code><?= e($endpoint) ?></code></div>
            <div><strong>请求方式：</strong>读操作 GET / POST 均可；<strong>写操作必须 POST</strong></div>
            <div><strong>鉴权方式：</strong>参数 <code>api_key</code>，或请求头 <code>X-API-Key</code></div>
            <div><strong>提交格式：</strong>表单或 <code>application/json</code> 均可</div>
            <div><strong>分页参数：</strong><code>page</code>、<code>page_size</code>（最大 200）</div>
        </div>

        <h3 class="mt-2">读操作</h3>
        <div class="table-wrap mb-2">
            <table class="table">
                <thead>
                <tr><th>action</th><th>说明</th><th>主要参数</th></tr>
                </thead>
                <tbody>
                <tr><td class="mono">stats</td><td>全站概览：库存 / 订单 / 销售额 / 核销 / 调用量 / 低库存预警</td><td class="mono">low_stock_threshold</td></tr>
                <tr><td class="mono">products</td><td>商品列表 + 库存与核销统计</td><td class="mono">-</td></tr>
                <tr><td class="mono">cards</td><td>卡密列表（含每张卡密的核销调用次数）</td><td class="mono">product_id / status / activated / q / order_no / date_from / date_to / sort</td></tr>
                <tr><td class="mono">card</td><td>单张卡密详情（含调用次数、最近 20 条调用记录、关联订单）</td><td class="mono">card_code 或 id</td></tr>
                <tr><td class="mono">card_logs</td><td>某张卡密的核销调用明细</td><td class="mono">card_code（必填）</td></tr>
                <tr><td class="mono">orders</td><td>订单列表</td><td class="mono">status / q / user_id / date_from / date_to</td></tr>
                <tr><td class="mono">order</td><td>订单详情（含明细与卡密）</td><td class="mono">order_no 或 id</td></tr>
                <tr><td class="mono">coupons</td><td>优惠码列表</td><td class="mono">-</td></tr>
                <tr><td class="mono">logs</td><td>API 调用日志（核销 / 管理）</td><td class="mono">scope / filter_action / card_code / ip / result / date_from / date_to</td></tr>
                </tbody>
            </table>
        </div>

        <h3 class="mt-2">写操作（仅 POST）</h3>
        <div class="table-wrap mb-2">
            <table class="table">
                <thead>
                <tr><th>action</th><th>说明</th><th>主要参数</th></tr>
                </thead>
                <tbody>
                <tr><td class="mono">card_create</td><td>批量生成卡密</td><td class="mono">product_id / count / length / prefix / note</td></tr>
                <tr><td class="mono">card_import</td><td>批量导入卡密（支持「卡密----备注」）</td><td class="mono">product_id / codes / note</td></tr>
                <tr><td class="mono">card_update</td><td>改备注 / 恢复未售 / 标记已售</td><td class="mono">card_code 或 id / note / status(0|2)</td></tr>
                <tr><td class="mono">card_delete</td><td>删除卡密（默认仅未售）</td><td class="mono">ids 或 card_codes / force=1</td></tr>
                <tr><td class="mono">card_activate</td><td>强制激活（可指定机器码）</td><td class="mono">card_code 或 id / machine_code / strict=1</td></tr>
                <tr><td class="mono">card_deactivate</td><td>取消激活</td><td class="mono">card_code 或 id</td></tr>
                <tr><td class="mono">order_cancel</td><td>取消待支付订单并释放卡密</td><td class="mono">order_no 或 id</td></tr>
                <tr><td class="mono">order_mark_paid</td><td>手动确认支付并发卡</td><td class="mono">order_no 或 id / trade_no / pay_type</td></tr>
                <tr><td class="mono">order_refund</td><td>标记已退款</td><td class="mono">order_no 或 id</td></tr>
                <tr><td class="mono">coupon_create</td><td>新建优惠码</td><td class="mono">code / type / value / min_amount / max_uses / expire_at</td></tr>
                <tr><td class="mono">coupon_toggle</td><td>启用 / 停用优惠码</td><td class="mono">code 或 id / status</td></tr>
                </tbody>
            </table>
        </div>

        <h3 class="mt-2">调用示例</h3>
        <div class="help-box mb-2">
            <div class="mb-1"><strong>1) 查看全站概览</strong></div>
            <code>curl "<?= e($endpoint) ?>?action=stats&amp;api_key=<?= e($apiKey) ?>"</code>
        </div>
        <div class="help-box mb-2">
            <div class="mb-1"><strong>2) 查看已售卡密及其核销调用次数</strong></div>
            <code>curl "<?= e($endpoint) ?>?action=cards&amp;status=sold&amp;sort=calls_desc&amp;page_size=50&amp;api_key=<?= e($apiKey) ?>"</code>
        </div>
        <div class="help-box mb-2">
            <div class="mb-1"><strong>3) 查看某张卡密的调用次数与明细</strong></div>
            <code>curl "<?= e($endpoint) ?>?action=card&amp;card_code=IKM-XXXX-XXXX&amp;api_key=<?= e($apiKey) ?>"</code>
        </div>
        <div class="help-box mb-2">
            <div class="mb-1"><strong>4) 批量生成 100 条卡密（JSON 提交）</strong></div>
            <code>curl -X POST "<?= e($endpoint) ?>" -H "Content-Type: application/json" -H "X-API-Key: <?= e($apiKey) ?>" -d '{"action":"card_create","product_id":1,"count":100,"prefix":"IKM","note":"12月批次"}'</code>
        </div>
        <div class="help-box mb-2">
            <div class="mb-1"><strong>5) 把已售卡密恢复为未售</strong></div>
            <code>curl -X POST "<?= e($endpoint) ?>" -d "action=card_update" -d "api_key=<?= e($apiKey) ?>" -d "card_code=IKM-XXXX-XXXX" -d "status=0"</code>
        </div>

        <h3 class="mt-2">返回示例（action=card）</h3>
        <div class="help-box mb-2">
<pre style="margin:0;white-space:pre-wrap">{
  "code": 0,
  "msg": "ok",
  "data": {
    "card_code": "IKM-8F3A-92KD-7QW1",
    "product": "示例软件月卡",
    "status": "sold",
    "valid": true,
    "sold_at": "2026-12-05 10:20:30",
    "activated": true,
    "activated_at": "2026-12-05 11:00:02",
    "machine_code": "PC-001",
    "call_count": 12,
    "activate_calls": 3,
    "last_call_at": "2026-12-05 11:30:00",
    "calls": {
      "total": 12, "verify": 9, "activate": 3, "success": 11,
      "last_call_at": "2026-12-05 11:30:00",
      "recent_logs": [ { "id": 88, "ip": "1.2.3.4", "action": "verify", "result": "0", "message": "ok", "created_at": "2026-12-05 11:30:00" } ]
    },
    "order": { "order_no": "IKM202612051020300001", "status": "paid", "pay_amount": 15 }
  }
}</pre>
        </div>

        <h3 class="mt-2">返回码</h3>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr><th>code</th><th>含义</th><th>说明</th></tr>
                </thead>
                <tbody>
                <tr><td class="mono">0</td><td>成功</td><td>data 中返回结果</td></tr>
                <tr><td class="mono">400</td><td>参数错误</td><td>缺少必填参数或取值非法</td></tr>
                <tr><td class="mono">401</td><td>密钥无效</td><td>api_key 与管理密钥不符</td></tr>
                <tr><td class="mono">403</td><td>无权限</td><td>接口未启用，或只读模式下调用了写操作</td></tr>
                <tr><td class="mono">404</td><td>对象不存在</td><td>卡密 / 订单 / 商品 / 优惠码不存在</td></tr>
                <tr><td class="mono">405</td><td>方法不允许</td><td>写操作必须用 POST</td></tr>
                <tr><td class="mono">409</td><td>冲突</td><td>如优惠码已存在、strict 模式下机器码不一致</td></tr>
                <tr><td class="mono">422</td><td>状态不允许</td><td>如取消非待支付订单、退款非已支付订单</td></tr>
                <tr><td class="mono">429</td><td>请求过于频繁</td><td>触发限流</td></tr>
                <tr><td class="mono">500</td><td>服务器错误</td><td>查看下方调用日志</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</section>

<!-- 调用日志 -->
<section class="card">
    <div class="card-header">
        <h3>调用日志</h3>
        <form method="post" action="<?= e(url('admin/manage_api.php')) ?>"
              onsubmit="return confirm('确定清空全部管理 API 调用日志？');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="clear_logs">
            <button type="submit" class="btn btn-ghost btn-sm">清空日志</button>
        </form>
    </div>
    <?php if ($logs === []): ?>
        <div class="empty-state">暂无调用记录</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>时间</th>
                    <th>IP</th>
                    <th>操作</th>
                    <th>卡密</th>
                    <th>返回码</th>
                    <th>信息</th>
                    <th>参数摘要</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($logs as $log): ?>
                    <tr>
                        <td><?= e($log['created_at']) ?></td>
                        <td><?= e($log['ip']) ?></td>
                        <td><?= e($log['action']) ?></td>
                        <td class="mono"><?= e($log['card_code']) ?></td>
                        <td>
                            <?php if ((int) $log['result'] === 0): ?>
                                <span class="badge badge-ok">0</span>
                            <?php else: ?>
                                <span class="badge badge-danger"><?= e($log['result']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td><?= e($log['message']) ?></td>
                        <td class="mono" style="max-width:280px;word-break:break-all;font-size:12px">
                            <?= e((string) ($log['detail'] ?? '')) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= pagination_links($pg, 'admin/manage_api.php') ?>
    <?php endif; ?>
</section>

<?php admin_footer(); ?>
