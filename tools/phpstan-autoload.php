<?php

// Register package extensions only. Never load the consuming Composer autoloader.
$package = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($package): void {
    $prefix = 'D3R\\Standards\\StaticAnalysis\\';
    if (str_starts_with($class, $prefix)) {
        $file = $package . '/src/StaticAnalysis/' . substr($class, strlen($prefix)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
