<?php

declare(strict_types=1);

namespace AEDFinder\Support;

use PDO;
use RuntimeException;

/**
 * PDO connection factory.
 *
 * Database credentials deliberately do NOT live in SYSTEM_CONFIG: the
 * database must be reachable before configuration can be read. They sit
 * in a file outside the document root, mode 0600:
 *
 *   /etc/aedfinder/db.php
 *   <?php return [
 *       'host'     => '127.0.0.1',
 *       'port'     => 3306,
 *       'database' => 'aedfinder',
 *       'user'     => 'aed_app',
 *       'password' => '...',
 *   ];
 *
 * Override the path with the AED_DB_CONFIG environment variable.
 */
final class Database
{
    public static function connect(?string $credentialsFile = null): PDO
    {
        $file = $credentialsFile ?? (getenv('AED_DB_CONFIG') ?: '/etc/aedfinder/db.php');

        if (!is_file($file) || !is_readable($file)) {
            throw new RuntimeException("Database credentials file not readable: {$file}");
        }

        $creds = require $file;

        if (!is_array($creds)) {
            throw new RuntimeException("Database credentials file must return an array: {$file}");
        }

        foreach (['host', 'database', 'user', 'password'] as $key) {
            if (!array_key_exists($key, $creds)) {
                throw new RuntimeException("Database credentials missing '{$key}' in {$file}");
            }
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            (string) $creds['host'],
            (int) ($creds['port'] ?? 3306),
            (string) $creds['database'],
            (string) ($creds['charset'] ?? 'utf8mb4')
        );

        $pdo = new PDO($dsn, (string) $creds['user'], (string) $creds['password'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);

        // Fail loudly on truncation instead of silently storing
        // 999.99999999 for a coordinate.
        $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");

        // TIMESTAMP columns are stored in UTC; keep the session aligned so
        // NOW() and UTC_TIMESTAMP() cannot disagree.
        $pdo->exec("SET time_zone = '+00:00'");

        return $pdo;
    }
}
