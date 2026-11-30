<?php

declare(strict_types=1);

/**
 * Minimal PSR-4 autoloader. No Composer: the report documents a plain
 * LAMP install, and an extra dependency manager would need explaining.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'AEDFinder\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path     = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';

    if (is_file($path)) {
        require $path;
    }
});
