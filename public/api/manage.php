<?php
/**
 * 开放管理 API（供站长工具 / 自动化脚本调用）
 * ------------------------------------------------------------
 * 请求方式：读操作 GET 或 POST 均可；写操作必须是 POST
 * 鉴权：api_key 参数，或请求头 X-API-Key（使用「开放 API」页面里的独立密钥）
 * 支持表单（application/x-www-form-urlencoded）与 JSON（application/json）两种提交方式
 *
 * 参数：
 *   action   操作名，见 app/Services/ManageApi.php 顶部说明
 *   其余参数随 action 变化
 *
 * 返回：
 *   { "code": 0, "msg": "ok", "data": { ... } }
 *
 * 返回码：0 成功 / 400 参数错误 / 401 密钥无效 / 403 接口或写权限关闭 /
 *         404 对象不存在 / 405 写操作必须 POST / 409 冲突 / 422 状态不允许 /
 *         429 限流 / 500 服务器错误
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Services\ManageApi;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

// 1) 组装参数：GET 取查询串；POST 支持表单与 JSON，并允许与查询串混合
$params = $_GET;

if ($method === 'POST') {
    $contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? '');

    if (stripos($contentType, 'application/json') !== false) {
        $raw     = file_get_contents('php://input');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded)) {
            $params = array_merge($params, $decoded);
        }
    } else {
        $params = array_merge($params, $_POST);
    }
}

try {
    $response = ManageApi::handle($params, client_ip(), $method);
} catch (\Throwable $e) {
    error_log('[api/manage] ' . $e->getMessage());
    json_response(['code' => 500, 'msg' => '服务器内部错误'], 500);
}

// 业务返回码映射为 HTTP 状态码
$httpStatus = [
    0   => 200,
    400 => 400,
    401 => 401,
    403 => 403,
    404 => 404,
    405 => 405,
    409 => 409,
    422 => 422,
    429 => 429,
][$response['code']] ?? 200;

json_response($response, $httpStatus);
