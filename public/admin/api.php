<?php
/**
 * 核销 API 管理：开关、密钥、限流、接口文档、核销记录与调用日志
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
            set_setting('api_enabled', input('api_enabled') === '1' ? '1' : '0');
            set_setting('api_rate_limit', (string) max(1, min(10000, int_input('api_rate_limit', 60))));
            flash('success', 'API 设置已保存');
            break;

        case 'regenerate_key':
            set_setting('api_key', bin2hex(random_bytes(24)));
            flash('success', 'API Key 已重新生成，请同步更新站长工具中的配置');
            break;

        case 'reset_activation':
            $cardId = int_input('card_id');
            $pdo->prepare(
                "UPDATE cards SET activated_at = NULL, machine_code = '', activate_ip = '' WHERE id = ?"
            )->execute([$cardId]);
            flash('success', '已取消该卡密的激活状态，可重新激活');
            break;

        case 'clear_logs':
            $pdo->exec("DELETE FROM api_logs WHERE scope = 'card'");
            flash('success', '调用日志已清空');
            break;
    }

    redirect('admin/api.php');
}

/* ============================================================
 * 2. 数据
 * ============================================================ */
$enabled   = setting('api_enabled', '0') === '1';
$apiKey    = setting('api_key');
$rateLimit = (int) setting('api_rate_limit', '60');

// 核销记录（已激活的卡密）
$activated = $pdo->query(
    'SELECT c.*, p.name AS product_name
     FROM cards c
     LEFT JOIN products p ON p.id = c.product_id
     WHERE c.activated_at IS NOT NULL
     ORDER BY c.activated_at DESC
     LIMIT 100'
)->fetchAll();

// 调用日志（仅核销接口）
$logCount = (int) $pdo->query("SELECT COUNT(*) FROM api_logs WHERE scope = 'card'")->fetchColumn();
$pg       = paginate($logCount, 30);
$logs     = $pdo->query(
    "SELECT * FROM api_logs WHERE scope = 'card' ORDER BY id DESC LIMIT {$pg['limit']} OFFSET {$pg['offset']}"
)->fetchAll();

$endpoint = site_url('api/card.php');

admin_header('核销 API');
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
        <div class="label">已核销卡密</div>
        <div class="value"><?= count($activated) ?></div>
        <div class="sub">最近 100 条</div>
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
        <form method="post" action="<?= e(url('admin/api.php')) ?>" class="form-row">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">

            <div class="form-group">
                <label class="form-label">API Key（请妥善保管，泄露后请重新生成）</label>
                <div class="flex gap-1">
                    <input class="form-control mono" type="text" value="<?= e($apiKey) ?>" readonly
                           onclick="this.select()">
                </div>
            </div>

            <div class="form-group" style="max-width:160px">
                <label class="form-label">限流（次/分钟/IP）</label>
                <input class="form-control" type="number" name="api_rate_limit" min="1" max="10000"
                       value="<?= $rateLimit ?>">
            </div>

            <div class="form-group" style="max-width:160px">
                <label class="form-label">启用接口</label>
                <div class="checkbox-row mt-1">
                    <input type="checkbox" id="api_enabled" name="api_enabled" value="1"
                        <?= $enabled ? 'checked' : '' ?>>
                    <label for="api_enabled">启用</label>
                </div>
            </div>

            <div class="form-group" style="align-self:flex-end">
                <button type="submit" class="btn btn-primary">保存</button>
            </div>
        </form>

        <form method="post" action="<?= e(url('admin/api.php')) ?>" class="mt-1"
              onsubmit="return confirm('重新生成后旧密钥立即失效，确定继续？');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="regenerate_key">
            <button type="submit" class="btn btn-outline btn-sm">重新生成 API Key</button>
        </form>
    </div>
</section>

<!-- 接口文档 -->
<section class="card mb-2">
    <div class="card-header"><h3>接口文档</h3></div>
    <div class="card-body">
        <div class="help-box mb-2">
            <div><strong>接口地址：</strong><code><?= e($endpoint) ?></code></div>
            <div><strong>请求方式：</strong>GET 或 POST 均可</div>
            <div><strong>鉴权方式：</strong>参数 <code>api_key</code>，或请求头 <code>X-API-Key</code></div>
        </div>

        <h3 class="mt-2">1) 查询卡密（verify）</h3>
        <div class="help-box mb-2">
            <code>curl "<?= e($endpoint) ?>?action=verify&amp;api_key=<?= e($apiKey) ?>&amp;card_code=IKM-XXXX-XXXX"</code>
        </div>

        <h3>2) 激活卡密（activate，可绑定机器码）</h3>
        <div class="help-box mb-2">
            <code>curl -X POST "<?= e($endpoint) ?>" -d "action=activate" -d "api_key=<?= e($apiKey) ?>" -d "card_code=IKM-XXXX-XXXX" -d "machine_code=PC-001"</code>
        </div>

        <h3>返回示例</h3>
        <div class="help-box mb-2">
<pre style="margin:0;white-space:pre-wrap">{
  "code": 0,
  "msg": "激活成功",
  "data": {
    "card_code": "IKM-8F3A-92KD-7QW1",
    "product": "示例软件月卡",
    "status": "sold",
    "valid": true,
    "sold_at": "2026-12-05 10:20:30",
    "activated": true,
    "activated_at": "2026-12-05 11:00:02",
    "machine_code": "PC-001"
  }
}</pre>
        </div>

        <h3>返回码</h3>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr><th>code</th><th>含义</th><th>说明</th></tr>
                </thead>
                <tbody>
                <tr><td class="mono">0</td><td>成功</td><td>verify：卡密存在；activate：激活成功或同一设备重复激活</td></tr>
                <tr><td class="mono">400</td><td>参数错误</td><td>缺少 card_code 或 action 非法</td></tr>
                <tr><td class="mono">401</td><td>密钥无效</td><td>api_key 不正确</td></tr>
                <tr><td class="mono">403</td><td>接口关闭</td><td>后台未启用接口</td></tr>
                <tr><td class="mono">404</td><td>卡密不存在</td><td>核对卡密是否输入正确</td></tr>
                <tr><td class="mono">409</td><td>已被其它设备激活</td><td>activate 时机器码与已绑定的不一致</td></tr>
                <tr><td class="mono">422</td><td>卡密无效</td><td>卡密尚未售出（未付款 / 已取消），不可激活</td></tr>
                <tr><td class="mono">429</td><td>请求过于频繁</td><td>触发限流，稍后重试</td></tr>
                <tr><td class="mono">500</td><td>服务器错误</td><td>请查看下方调用日志</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</section>

<!-- 核销记录 -->
<section class="card mb-2">
    <div class="card-header"><h3>核销记录（已激活卡密）</h3></div>
    <?php if ($activated === []): ?>
        <div class="empty-state">暂无核销记录</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>卡密</th>
                    <th>商品</th>
                    <th>激活时间</th>
                    <th>机器码</th>
                    <th>来源 IP</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($activated as $card): ?>
                    <tr>
                        <td class="mono"><?= e($card['card_code']) ?></td>
                        <td><?= e($card['product_name'] ?? '-') ?></td>
                        <td><?= e($card['activated_at']) ?></td>
                        <td class="mono"><?= e($card['machine_code'] !== '' ? $card['machine_code'] : '-') ?></td>
                        <td><?= e($card['activate_ip'] !== '' ? $card['activate_ip'] : '-') ?></td>
                        <td class="text-right">
                            <form method="post" action="<?= e(url('admin/api.php')) ?>"
                                  onsubmit="return confirm('取消激活后该卡密可被重新激活，确定继续？');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="reset_activation">
                                <input type="hidden" name="card_id" value="<?= (int) $card['id'] ?>">
                                <button type="submit" class="btn btn-ghost btn-sm text-danger">取消激活</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<!-- 调用日志 -->
<section class="card">
    <div class="card-header">
        <h3>调用日志</h3>
        <form method="post" action="<?= e(url('admin/api.php')) ?>"
              onsubmit="return confirm('确定清空全部调用日志？');">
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
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= pagination_links($pg, 'admin/api.php') ?>
    <?php endif; ?>
</section>

<?php admin_footer(); ?>
