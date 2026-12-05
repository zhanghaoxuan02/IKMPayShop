<?php
/**
 * 退出登录
 */
declare(strict_types=1);

require_once __DIR__ . '/_init.php';

// 清除登录态（保留购物车等其它 Session 数据）
unset($_SESSION['admin_id']);
session_regenerate_id(true);

flash('info', '已退出登录');
redirect('admin/login.php');
