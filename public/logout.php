<?php
/**
 * 用户退出登录
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\Auth;

Auth::logout();
flash('info', '已退出登录');
redirect('index.php');
