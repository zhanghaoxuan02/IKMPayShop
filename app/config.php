<?php
/**
 * IKMPayShop 全局配置文件
 * ------------------------------------------------------------
 * 数据库文件放在 data/ 目录（不在 public/ 站点根目录内，外部无法直接访问）。
 * 部署到生产环境时，请务必修改 app_secret 并将 debug 设为 false。
 */
declare(strict_types=1);

return [
    // SQLite 数据库文件绝对路径
    'db_path' => dirname(__DIR__) . '/data/ikmpayshop.sqlite',

    // 应用密钥：用于 CSRF / 订单访问令牌等场景，部署时请替换为随机字符串
    'app_secret' => 'ikmpayshop-change-this-secret-9f3a2c',

    // 时区
    'timezone' => 'Asia/Shanghai',

    // 调试模式：true 时在页面上显示 PHP 错误（生产环境请改为 false）
    'debug' => true,

    // Session 名称
    'session_name' => 'IKMPAYSHOPSID',
];
