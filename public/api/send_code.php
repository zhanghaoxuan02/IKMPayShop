<?php
/**
 * 发送邮箱验证码 AJAX 接口
 * ------------------------------------------------------------
 * POST 参数：email, purpose(register|reset), csrf_token
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Services\Auth;

if (!is_post()) {
    json_response(['ok' => false, 'message' => '仅支持 POST'], 405);
}
if (!check_csrf()) {
    json_response(['ok' => false, 'message' => '页面已过期，请刷新后重试'], 403);
}

$result = Auth::sendCode(input('email'), input('purpose', 'register'));

json_response($result, $result['ok'] ? 200 : 400);
