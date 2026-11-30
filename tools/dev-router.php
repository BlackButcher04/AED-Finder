<?php

declare(strict_types=1);

/**
 * Router for PHP's built-in server, so local development needs no Apache.
 *
 *   php -S 127.0.0.1:8080 -t public tools/dev-router.php
 *
 * Returning false hands the request back to the built-in server, which
 * serves the file from the document root — the same behaviour as the
 * `RewriteCond %{REQUEST_FILENAME} -f` rule in public/.htaccess.
 */

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$path = is_string($path) ? $path : '/';

if ($path !== '/') {
    $candidate = dirname(__DIR__) . '/public' . $path;

    if (is_file($candidate)) {
        return false;
    }
}

require dirname(__DIR__) . '/public/index.php';
