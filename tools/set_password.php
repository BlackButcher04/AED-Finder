<?php

declare(strict_types=1);

/**
 * Set a user's portal password. Works on a live server.
 *
 *   php tools/set_password.php admin@aedfinder.local
 *
 * The seed leaves password_hash NULL on purpose, so no known credential
 * ships in the database. tools/dev_seed_passwords.php fills that gap on a
 * workstation, but refuses to run without config/dev.php — which a server
 * correctly does not have. This is the supported path there.
 *
 * The password is read from the terminal with echo disabled. When stdin
 * is piped (automation), it is read as a single line instead, so it never
 * appears in shell history or in `ps`.
 */

require dirname(__DIR__) . '/src/bootstrap.php';

use AEDFinder\Repository\AuditRepository;
use AEDFinder\Support\Database;

$email = isset($argv[1]) ? strtolower(trim((string) $argv[1])) : '';

if ($email === '') {
    fwrite(STDERR, "Usage: php tools/set_password.php <email>\n");
    exit(1);
}

try {
    $db = Database::connect();
} catch (Throwable $e) {
    fwrite(STDERR, 'Cannot connect: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

$stmt = $db->prepare('SELECT user_id, full_name, user_role FROM SYSTEM_USER WHERE email = :e');
$stmt->execute([':e' => $email]);
$user = $stmt->fetch();

if ($user === false) {
    fwrite(STDERR, "No account with that email: {$email}\n");
    exit(1);
}

$password = readPassword('New password: ');

if (mb_strlen($password) < 8) {
    fwrite(STDERR, "Refusing: password must be at least 8 characters.\n");
    exit(1);
}

if (stream_isatty(STDIN)) {
    $again = readPassword('Repeat password: ');

    if ($again !== $password) {
        fwrite(STDERR, "Refusing: the two passwords do not match.\n");
        exit(1);
    }
}

$db->prepare('UPDATE SYSTEM_USER SET password_hash = :h WHERE user_id = :id')
   ->execute([':h' => password_hash($password, PASSWORD_DEFAULT), ':id' => (int) $user['user_id']]);

// A password change is an administrative event; record it without an actor
// because this runs from a shell, not an authenticated session.
(new AuditRepository($db))->log(
    'USER_MODIFIED',
    null,
    'cli:set_password',
    'SYSTEM_USER',
    (int) $user['user_id'],
    'Password set from the command line for ' . $email,
    null,
);

printf(
    "Password updated for %s (%s, %s).\n",
    $email,
    (string) $user['full_name'],
    (string) $user['user_role'],
);

exit(0);

/**
 * Read a secret without echoing it.
 *
 * Falls back to a plain read when the platform has no stty (Windows) or
 * when stdin is a pipe, in which case the caller is automation and there
 * is no terminal to hide anything from.
 */
function readPassword(string $prompt): string
{
    $interactive = PHP_OS_FAMILY !== 'Windows' && stream_isatty(STDIN);

    if ($interactive) {
        shell_exec('stty -echo');
    }

    fwrite(STDERR, $prompt);
    $value = fgets(STDIN);
    fwrite(STDERR, PHP_EOL);

    if ($interactive) {
        shell_exec('stty echo');
    }

    return rtrim((string) $value, "\r\n");
}
