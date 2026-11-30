#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * AED registry sync.
 *
 *   php bin/aed-sync.php [--force]
 *
 * Run by aed-sync.timer on the server. Exits 0 when there is nothing to
 * do (disabled, manual mode, or still inside the configured interval) and
 * 1 on a real failure, so systemd records a failed unit exactly when a
 * human should look.
 *
 * --force ignores aed.external.sync_interval_min. The timer fires on a
 * fixed cadence because systemd cannot read the database; the interval
 * setting is what actually governs how often an upstream is contacted.
 *
 * No settings live here: the enabled flag, the upstream URL, the
 * credential and the recorded outcome are all SYSTEM_CONFIG rows.
 */

require dirname(__DIR__) . '/src/bootstrap.php';

use AEDFinder\Config\SystemConfig;
use AEDFinder\Repository\AuditRepository;
use AEDFinder\Service\AedSyncService;
use AEDFinder\Support\Database;

try {
    $db     = Database::connect();
    $config = new SystemConfig(
        $db,
        getenv('AED_CONFIG_KEY_FILE') ?: '/etc/aedfinder/config.key'
    );

    $force = in_array('--force', $argv ?? [], true);

    $result = (new AedSyncService($db, $config, new AuditRepository($db)))->run($force);
} catch (Throwable $e) {
    fwrite(STDERR, 'aed-sync: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

if ($result['skipped'] ?? false) {
    fwrite(STDOUT, 'aed-sync: skipped — ' . ($result['reason'] ?? 'no reason recorded') . PHP_EOL);
    exit(0);
}

if (($result['ok'] ?? false) !== true) {
    fwrite(STDERR, 'aed-sync: failed — ' . ($result['error'] ?? 'unknown error') . PHP_EOL);
    exit(1);
}

printf("aed-sync: ok — fetched %d, wrote %d\n", $result['fetched'] ?? 0, $result['written'] ?? 0);
exit(0);
