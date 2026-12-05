<?php
/**
 * 卡密核销 API（供站长工具 / 自家软件调用）
 * ------------------------------------------------------------
 * 请求方式：GET 或 POST 均可
 * 鉴权：api_key 参数，或请求头 X-API-Key
 *
 * 参数：
 *   action      verify（查询，默认） / activate（激活核销）
 *   card_code   卡密（必填）
 *   machine_code 机器码（activate 时可选，用于绑定设备）
 *
 * 返回：
 *   { "code": 0, "msg": "ok", "data": { ... } }
 *
 * 返回码：0 成功 / 400 参数错误 / 401 密钥无效 / 403 接口关闭 /
 *         404 卡密不存在 / 409 已在其它设备激活 / 422 卡密未售出 / 429 限流
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Services\CardApi;

$params = is_post() ? $_POST : $_GET;

try {
    $response = CardApi::handle($params, client_ip());
} catch (\Throwable $e) {
    error_log('[api/card] ' . $e->getMessage());
    json_response(['code' => 500, 'msg' => '服务器内部错误'], 500);
}

// 业务返回码映射为 HTTP 状态码，方便各类工具判断
$httpStatus = [
    0   => 200,
    400 => 400,
    401 => 401,
    403 => 403,
    404 => 404,
    409 => 409,
    422 => 422,
    429 => 429,
][$response['code']] ?? 200;

json_response($response, $httpStatus);
