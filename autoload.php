<?php
spl_autoload_register(function ($class) {
    $prefixes = [
        'Lib\\' => __DIR__ . '/lib/',
        'Services\\' => __DIR__ . '/services/',
        'Utils\\' => __DIR__ . '/utils/',
    ];
    foreach ($prefixes as $prefix => $dir) {
        $len = strlen($prefix);
        if (strncmp($prefix, $class, $len) !== 0) continue;
        $relative = substr($class, $len);
        $file = $dir . str_replace('\\', '/', $relative) . '.php';
        if (file_exists($file)) {
            require_once $file;
        }
    }
});
