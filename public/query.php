<?php
/**
 * 订单查询入口（已废弃）
 * ------------------------------------------------------------
 * 商城已改为账号体系：登录后在「我的订单」即可查看全部订单与卡密，
 * 无需再记忆订单号。此页面仅做兼容跳转。
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\Auth;

if (Auth::check()) {
    redirect('account.php');
}

redirect('login.php?redirect=' . urlencode('account.php'));
