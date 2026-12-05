<?php
/**
 * 易支付（聚合支付）驱动
 * ------------------------------------------------------------
 * 对接常见的「易支付」接口规范：
 *   发起支付：GET  {epay_url}/submit.php?pid=&type=&out_trade_no=&notify_url=&return_url=&name=&money=&sign=
 *   异步通知：GET/POST notify_url，带 trade_status=TRADE_SUCCESS
 *   主动查单：GET  {epay_url}/api.php?act=order&pid=&key=&out_trade_no=
 *
 * 签名规则（MD5）：
 *   1. 剔除 sign、sign_type 以及空值参数
 *   2. 参数名按 ASCII 升序排序
 *   3. 以 & 连接成 k1=v1&k2=v2
 *   4. 末尾直接拼接商户密钥，做 MD5（32 位小写）
 */
declare(strict_types=1);

namespace App\Services;

final class EasyPay
{
    /** 是否已在后台配置好易支付参数 */
    public static function configured(): bool
    {
        return setting('epay_url') !== ''
            && setting('epay_pid') !== ''
            && setting('epay_key') !== '';
    }

    /** 接口根地址（去掉末尾斜杠） */
    private static function baseUrl(): string
    {
        return rtrim(setting('epay_url'), '/');
    }

    /**
     * 生成跳转到支付平台的 URL
     * @param array<string,mixed> $order 订单行
     */
    public static function payUrl(array $order, string $payType = 'alipay'): string
    {
        $params = [
            'pid'          => setting('epay_pid'),
            'type'         => $payType,
            'out_trade_no' => (string) $order['order_no'],
            'notify_url'   => site_url('notify.php'),
            'return_url'   => site_url('return.php'),
            'name'         => setting('site_name', 'IKMPayShop') . ' 订单 ' . $order['order_no'],
            'money'        => money($order['pay_amount']),
            'clientip'     => client_ip(),
        ];

        $params['sign']      = self::sign($params);
        $params['sign_type'] = 'MD5';

        return self::baseUrl() . '/submit.php?' . http_build_query($params);
    }

    /**
     * 校验回调签名
     * @param array<string,mixed> $params $_GET 或 $_POST
     */
    public static function verify(array $params): bool
    {
        $sign = (string) ($params['sign'] ?? '');
        if ($sign === '') {
            return false;
        }
        return hash_equals(self::sign($params), $sign);
    }

    /**
     * 主动查单（用于掉单补偿）
     * @return array<string,mixed>|null 平台返回的订单信息，失败返回 null
     */
    public static function query(string $orderNo): ?array
    {
        $url = self::baseUrl() . '/api.php?' . http_build_query([
            'act'          => 'order',
            'pid'          => setting('epay_pid'),
            'key'          => setting('epay_key'),
            'out_trade_no' => $orderNo,
        ]);

        $raw = self::httpGet($url);
        if ($raw === null) {
            return null;
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }
        return $data;
    }

    /** 按规则计算签名 */
    private static function sign(array $params): string
    {
        unset($params['sign'], $params['sign_type']);

        // 剔除空值
        $params = array_filter($params, static function ($value): bool {
            return $value !== '' && $value !== null;
        });

        ksort($params);

        $pairs = [];
        foreach ($params as $key => $value) {
            $pairs[] = $key . '=' . $value;
        }

        return md5(implode('&', $pairs) . setting('epay_key'));
    }

    /** 简单的 GET 请求（curl 优先，失败回退到 stream） */
    private static function httpGet(string $url): ?string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 10,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_FOLLOWLOCATION => false,
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            // PHP 8.5 起 curl_close() 已废弃（句柄会随作用域自动释放），故不再调用

            if ($body === false || $code < 200 || $code >= 300) {
                return null;
            }
            return (string) $body;
        }

        $context = stream_context_create([
            'http' => ['timeout' => 10, 'ignore_errors' => true],
        ]);
        $body = @file_get_contents($url, false, $context);
        return $body === false ? null : $body;
    }
}
