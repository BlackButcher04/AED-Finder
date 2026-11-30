<?php

declare(strict_types=1);

/**
 * Shared bootstrap for every entry point (front controller, sync job,
 * CLI tools).
 *
 * Production reads everything from the fixed server paths. Development
 * overrides them with config/dev.php, which exists only on a workstation:
 *
 *   /etc/aedfinder/db.php         <- config/dev.php -> config/db.php
 *   /etc/aedfinder/config.key     <- config/dev.php -> config/config.key
 *
 * Because the override file is absent on the server, a local path cannot
 * follow the code into production.
 */

require __DIR__ . '/autoload.php';

$devConfig = dirname(__DIR__) . '/config/dev.php';

if (is_file($devConfig)) {
    $paths = require $devConfig;

    if (is_array($paths)) {
        $map = [
            'db_config'  => 'AED_DB_CONFIG',
            'config_key' => 'AED_CONFIG_KEY_FILE',
        ];

        foreach ($map as $fileKey => $envName) {
            $value = $paths[$fileKey] ?? null;

            if (is_string($value) && $value !== '') {
                putenv($envName . '=' . $value);
                $_ENV[$envName] = $value;
            }
        }
    }
}
