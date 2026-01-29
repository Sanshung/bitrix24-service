<?php
namespace Utils;

class Helpers
{
    public static function env(string $key, $default = null) {
        $val = getenv($key);
        return $val !== false ? $val : $default;
    }

    public static function now(): string {
        return date('c');
    }
}
