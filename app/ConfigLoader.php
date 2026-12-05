<?php
/**
 * 配置读取器：把 config.php 的数组做成静态单例，方便全局取用。
 */
declare(strict_types=1);

namespace App;

final class ConfigLoader
{
    /** @var array<string,mixed>|null */
    private static ?array $data = null;

    /**
     * 读取全部配置
     * @return array<string,mixed>
     */
    public static function all(): array
    {
        if (self::$data === null) {
            /** @var array<string,mixed> $cfg */
            $cfg = require __DIR__ . '/config.php';
            self::$data = $cfg;
        }
        return self::$data;
    }

    /**
     * 读取单个配置项
     * @param mixed $default
     * @return mixed
     */
    public static function get(string $key, $default = null)
    {
        $all = self::all();
        return array_key_exists($key, $all) ? $all[$key] : $default;
    }
}
