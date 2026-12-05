<?php
/**
 * 易支付异步通知（notify_url）
 * ------------------------------------------------------------
 * 支付平台会反复回调此地址，直到返回 "success"。
 * 注意：此接口不能依赖 Session / Cookie，必须只靠签名与金额校验。
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\EasyPay;
use App\Services\OrderService;

// 兼容 GET / POST 两种回调方式
$params  = is_post() ? $_POST : $_GET;
$orderNo = (string) ($params['out_trade_no'] ?? '');

OrderService::logPayment($orderNo, 'notify', $params);

if (!EasyPay::configured() || !EasyPay::verify($params)) {
    http_response_code(400);
    echo 'fail';
    exit;
}

// 非成功状态直接确认收到，避免平台重复通知
if (($params['trade_status'] ?? '') !== 'TRADE_SUCCESS') {
    echo 'success';
    exit;
}

$result = OrderService::markPaid(
    $orderNo,
    (string) ($params['trade_no'] ?? ''),
    (string) ($params['type'] ?? ''),
    (float) ($params['money'] ?? 0)
);

echo $result['ok'] ? 'success' : 'fail';
