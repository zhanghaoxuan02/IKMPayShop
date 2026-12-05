<?php
/**
 * 卡密核销 API 服务（供站长工具 / 自家软件调用）
 * ------------------------------------------------------------
 * 两种操作：
 *   verify   查询卡密是否有效、是否已被激活
 *   activate 激活（核销）卡密，可绑定机器码
 *
 * 返回码约定：
 *   0    成功
 *   400  参数缺失
 *   401  API Key 无效
 *   403  接口已关闭
 *   404  卡密不存在
 *   409  卡密已在其它设备激活
 *   422  卡密无效（尚未售出）
 *   429  请求过于频繁
 *   500  服务器内部错误
 */
declare(strict_types=1);

namespace App\Services;

use PDO;

final class CardApi
{
    /* ============================================================
     * 入口
     * ============================================================ */

    /**
     * 处理一次 API 请求
     * @param array<string,mixed> $params 请求参数（GET 或 POST）
     * @param string $ip 来源 IP
     * @return array{code:int,msg:string,data?:array<string,mixed>}
     */
    public static function handle(array $params, string $ip): array
    {
        $action   = strtolower(trim((string) ($params['action'] ?? 'verify')));
        $cardCode = trim((string) ($params['card_code'] ?? ''));
        $apiKey   = trim((string) ($params['api_key'] ?? ($params['apikey'] ?? '')));

        // 1) 接口开关
        if (setting('api_enabled', '0') !== '1') {
            return self::respond(403, '接口未启用', $action, $cardCode, $ip);
        }

        // 2) 密钥校验（支持 X-API-Key 请求头）
        if ($apiKey === '') {
            $apiKey = trim((string) ($_SERVER['HTTP_X_API_KEY'] ?? ''));
        }
        $realKey = setting('api_key');
        if ($realKey === '' || !hash_equals($realKey, $apiKey)) {
            return self::respond(401, 'API Key 无效', $action, $cardCode, $ip);
        }

        // 3) 限流：每分钟每 IP（只统计核销接口自己的调用）
        $limit = max(1, (int) setting('api_rate_limit', '60'));
        $pdo   = db();
        $stmt  = $pdo->prepare("SELECT COUNT(*) FROM api_logs WHERE scope = 'card' AND ip = ? AND created_at >= ?");
        $stmt->execute([$ip, date('Y-m-d H:i:s', time() - 60)]);
        if ((int) $stmt->fetchColumn() >= $limit) {
            return self::respond(429, '请求过于频繁，请稍后再试', $action, $cardCode, $ip);
        }

        // 4) 参数校验
        if (!in_array($action, ['verify', 'activate'], true)) {
            return self::respond(400, 'action 只能是 verify 或 activate', $action, $cardCode, $ip);
        }
        if ($cardCode === '' || mb_strlen($cardCode) > 200) {
            return self::respond(400, '缺少 card_code 参数', $action, $cardCode, $ip);
        }

        // 5) 查询卡密
        $stmt = $pdo->prepare(
            'SELECT c.*, p.name AS product_name
             FROM cards c
             LEFT JOIN products p ON p.id = c.product_id
             WHERE c.card_code = ?'
        );
        $stmt->execute([$cardCode]);
        $card = $stmt->fetch();

        if (!$card) {
            return self::respond(404, '卡密不存在', $action, $cardCode, $ip);
        }

        $status = (int) $card['status'];
        $data   = self::formatCard($card);

        // 6) 分支处理
        if ($action === 'verify') {
            return self::respond(0, 'ok', $action, $cardCode, $ip, $data);
        }

        // ---- activate ----
        $machineCode = trim((string) ($params['machine_code'] ?? ''));
        if (mb_strlen($machineCode) > 120) {
            return self::respond(400, 'machine_code 过长', $action, $cardCode, $ip);
        }

        if ($status !== 2) {
            // 未售 / 锁定中的卡密视为无效，防止白嫖
            return self::respond(422, '卡密无效或尚未售出', $action, $cardCode, $ip, $data);
        }

        $activatedAt = $card['activated_at'];

        if ($activatedAt !== null && $activatedAt !== '') {
            $boundMachine = (string) $card['machine_code'];

            // 同一台设备重复激活 → 视为成功（幂等）
            if ($machineCode === '' || $boundMachine === '' || hash_equals($boundMachine, $machineCode)) {
                $data['already_activated'] = true;
                return self::respond(0, '该卡密已激活', $action, $cardCode, $ip, $data);
            }

            return self::respond(409, '该卡密已在其它设备激活', $action, $cardCode, $ip, $data);
        }

        // 首次激活：写入核销信息
        $pdo->prepare(
            'UPDATE cards SET activated_at = ?, machine_code = ?, activate_ip = ?
             WHERE id = ? AND activated_at IS NULL'
        )->execute([now(), $machineCode, $ip, (int) $card['id']]);

        if ($pdo->query('SELECT changes()')->fetchColumn() == 0) {
            // 极端并发下被别的请求抢先激活，按已激活处理
            $data['already_activated'] = true;
            return self::respond(0, '该卡密已激活', $action, $cardCode, $ip, $data);
        }

        $data['activated']    = true;
        $data['activated_at'] = now();
        $data['machine_code'] = $machineCode;

        return self::respond(0, '激活成功', $action, $cardCode, $ip, $data);
    }

    /* ============================================================
     * 辅助
     * ============================================================ */

    /**
     * 统一出口：写日志并组装响应
     * @param array<string,mixed>|null $data
     * @return array{code:int,msg:string,data?:array<string,mixed>}
     */
    private static function respond(
        int $code,
        string $msg,
        string $action,
        string $cardCode,
        string $ip,
        ?array $data = null
    ): array {
        try {
            db()->prepare(
                'INSERT INTO api_logs (ip, action, card_code, result, message, scope, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$ip, $action, mb_substr($cardCode, 0, 200), (string) $code, $msg, 'card', now()]);
        } catch (\Throwable $e) {
            error_log('[CardApi] 写日志失败：' . $e->getMessage());
        }

        $response = ['code' => $code, 'msg' => $msg];
        if ($data !== null) {
            $response['data'] = $data;
        }
        return $response;
    }

    /**
     * 卡密信息脱敏输出
     * @param array<string,mixed> $card
     * @return array<string,mixed>
     */
    private static function formatCard(array $card): array
    {
        $status = (int) $card['status'];

        return [
            'card_code'    => (string) $card['card_code'],
            'product'      => (string) ($card['product_name'] ?? ''),
            'status'       => [0 => 'unsold', 1 => 'locked', 2 => 'sold'][$status] ?? 'unknown',
            'valid'        => $status === 2,                       // 只有已售出的卡密才有效
            'sold_at'      => $card['sold_at'],
            'activated'    => !empty($card['activated_at']),
            'activated_at' => $card['activated_at'],
            'machine_code' => (string) ($card['machine_code'] ?? ''),
        ];
    }
}
