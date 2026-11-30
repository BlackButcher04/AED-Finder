<?php

declare(strict_types=1);

/**
 * Generate the SYSTEM_CONFIG encryption key.
 *
 *   sudo -u www-data php tools/gen_config_key.php /etc/aedfinder/config.key
 *
 * The key is written with mode 0600 and never touches the database.
 * SystemConfig refuses to load a key file readable by group or other,
 * so getting the permissions wrong fails loudly at the first secret
 * read rather than silently weakening storage.
 */

require __DIR__ . '/../src/Config/SystemConfig.php';

use AEDFinder\Config\SystemConfig;

$path = $argv[1] ?? '/etc/aedfinder/config.key';

if (is_file($path)) {
    fwrite(STDERR, "Refusing to overwrite existing key file: {$path}\n");
    fwrite(STDERR, "Rotating the key makes every stored SECRET undecryptable.\n");
    exit(1);
}

$material = SystemConfig::generateKeyMaterial();

$dir = dirname($path);
if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
    fwrite(STDERR, "Cannot create directory: {$dir}\n");
    exit(1);
}

// umask before fopen so the file is never briefly world-readable.
$previousUmask = umask(0077);

$handle = fopen($path, 'xb');
if ($handle === false) {
    umask($previousUmask);
    fwrite(STDERR, "Cannot create key file: {$path}\n");
    exit(1);
}

fwrite($handle, $material . PHP_EOL);
fclose($handle);
chmod($path, 0600);
umask($previousUmask);

$perms = substr(sprintf('%o', fileperms($path)), -4);

echo "Wrote configuration key to {$path} (mode {$perms})\n";
echo "Back this file up separately from the database. Losing it means\n";
echo "re-entering every SECRET value; it does not mean losing data.\n";
