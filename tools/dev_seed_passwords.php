<?php

declare(strict_types=1);

/**
 * DEVELOPMENT ONLY — set known passwords on the seed accounts.
 *
 *   php tools/dev_seed_passwords.php
 *
 * db/seed.sql deliberately leaves password_hash NULL, so no guessable
 * credential ships in the schema. This script exists so a workstation can
 * log in without hand-crafting a hash, and it refuses to run unless the
 * local dev configuration file is present — a server with the production
 * paths has no config/dev.php and is therefore protected from it.
 */

require __DIR__ . '/../src/bootstrap.php';

use AEDFinder\Support\Database;

$devConfig = dirname(__DIR__) . '/config/dev.php';

if (!is_file($devConfig)) {
    fwrite(STDERR, "Refusing to run: config/dev.php is absent, so this looks like a server.\n");
    exit(1);
}

$accounts = [
    'admin@aedfinder.local'  => 'Admin#2026',
    'staff@aedfinder.local'  => 'Staff#2026',
    'public@aedfinder.local' => 'Public#2026',
];

try {
    $db = Database::connect();
} catch (Throwable $e) {
    fwrite(STDERR, 'Cannot connect: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

$stmt = $db->prepare('UPDATE SYSTEM_USER SET password_hash = :hash WHERE email = :email');

foreach ($accounts as $email => $password) {
    $stmt->execute([
        ':hash'  => password_hash($password, PASSWORD_DEFAULT),
        ':email' => $email,
    ]);

    $state = $stmt->rowCount() > 0 ? 'updated' : 'no such user';
    printf("%-24s %-14s %s\n", $email, $password, $state);
}

echo PHP_EOL . "Development credentials set. These are not for any deployed instance." . PHP_EOL;
