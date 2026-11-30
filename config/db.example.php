<?php

declare(strict_types=1);

/**
 * Copy to config/db.php and fill in your local values.
 *
 *   cp config/db.example.php config/db.php
 *
 * On the Debian server this array lives at /etc/aedfinder/db.php with
 * mode 0600, owned by www-data, outside the document root.
 */

return [
    'host'     => '127.0.0.1',
    'port'     => 3306,
    'database' => 'aedfinder',
    'user'     => 'aed_app',
    'password' => 'change-me',
    'charset'  => 'utf8mb4',
];
