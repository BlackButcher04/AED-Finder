<?php

declare(strict_types=1);

/**
 * Copy to config/dev.php to run on a workstation.
 *
 *   cp config/dev.example.php config/dev.php
 *
 * src/bootstrap.php loads config/dev.php only when it exists, and uses it
 * to point AED_DB_CONFIG and AED_CONFIG_KEY_FILE at project-local files.
 * On the server the file is absent and the /etc/aedfinder defaults apply.
 */

return [
    'db_config'  => __DIR__ . '/db.php',
    'config_key' => __DIR__ . '/config.key',
];
