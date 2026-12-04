<?php

declare(strict_types=1);

// Standalone mode uses only a test-local copy of the PSR-20 contract.
// Composer/PHPUnit mode always uses the real dependency.
if (is_file(__DIR__ . '/../vendor/autoload.php')) {
    require __DIR__ . '/../vendor/autoload.php';
} else {
    require __DIR__ . '/ClockFixture.php';
    spl_autoload_register(static function (string $class): void {
        $prefix = 'Componenta\\Scheduler\\';
        if (str_starts_with($class, $prefix)) {
            $path = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($path)) {
                require $path;
            }
        }
    });
}
