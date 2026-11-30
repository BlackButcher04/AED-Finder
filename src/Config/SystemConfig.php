<?php

declare(strict_types=1);

namespace AEDFinder\Config;

use PDO;
use RuntimeException;
use SensitiveParameter;

/**
 * System configuration read from the SYSTEM_CONFIG table.
 *
 * Every API key, base URL, timeout, hostname and toggle lives in the
 * database, so operations can change integration behaviour without a
 * deploy. Two properties make that safe:
 *
 *   1. Secrets are encrypted at rest with libsodium. The 32-byte key is
 *      read from a file outside the database (default
 *      /etc/aedfinder/config.key, mode 0600) so a database dump on its
 *      own does not expose upstream API credentials.
 *   2. Only rows with is_public = 1 are ever handed to the Android app
 *      via publicConfig().
 *
 * Usage:
 *   $config = new SystemConfig($pdo, getenv('AED_CONFIG_KEY_FILE') ?: '/etc/aedfinder/config.key');
 *   $timeout = $config->getInt('api.timeout_ms', 8000);
 *   $upstream = $config->secret('aed.external.api_key');
 */
final class SystemConfig
{
    private const CACHE_TTL_SECONDS = 60;
    /**
     * Literal sizes, not SODIUM_CRYPTO_SECRETBOX_* constants.
     *
     * Referencing those constants here would make the class depend on the
     * sodium extension at *load* time, so a host without sodium would fail
     * on every route — including /api/bootstrap, which never touches a
     * secret. Keeping the values literal confines the sodium requirement
     * to the methods that actually encrypt or decrypt.
     */
    private const SECRET_KEY_BYTES = 32;
    private const NONCE_BYTES      = 24;

    /** @var array<string, array{value: ?string, type: string, public: bool, group: string}>|null */
    private ?array $cache = null;

    private int $loadedAt = 0;

    public function __construct(
        private readonly PDO $db,
        #[SensitiveParameter] private readonly string $keyFile,
    ) {
    }

    // ------------------------------------------------------------------
    // Reads
    // ------------------------------------------------------------------

    /** @return array<string, array{value: ?string, type: string, public: bool, group: string}> */
    public function all(): array
    {
        if ($this->cache !== null && (time() - $this->loadedAt) < self::CACHE_TTL_SECONDS) {
            return $this->cache;
        }

        $stmt = $this->db->query(
            'SELECT config_key, config_value, value_type, is_public, config_group FROM SYSTEM_CONFIG'
        );

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[(string) $row['config_key']] = [
                'value'  => $row['config_value'] !== null ? (string) $row['config_value'] : null,
                'type'   => (string) $row['value_type'],
                'public' => (bool) $row['is_public'],
                'group'  => (string) $row['config_group'],
            ];
        }

        $this->cache    = $rows;
        $this->loadedAt = time();

        return $rows;
    }

    /**
     * Full catalogue for the Settings page: grouped, with operator-facing
     * help text. Secret values are never decrypted for display — the page
     * shows whether a secret is set, not what it is.
     *
     * @return array<string, list<array{key: string, value: ?string, type: string, public: bool, description: ?string, updated_at: ?string}>>
     */
    public function catalogue(): array
    {
        $stmt = $this->db->query(
            'SELECT config_group, config_key, config_value, value_type, is_public, description, updated_at
             FROM SYSTEM_CONFIG
             ORDER BY config_group, config_key'
        );

        $grouped = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $type  = (string) $row['value_type'];
            $value = $row['config_value'] !== null ? (string) $row['config_value'] : null;

            if ($type === 'SECRET') {
                $value = ($value === null || $value === '') ? null : '__SET__';
            }

            $grouped[(string) $row['config_group']][] = [
                'key'         => (string) $row['config_key'],
                'value'       => $value,
                'type'        => $type,
                'public'      => (bool) $row['is_public'],
                'description' => $row['description'] !== null ? (string) $row['description'] : null,
                'updated_at'  => $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
            ];
        }

        return $grouped;
    }

    public function refresh(): void
    {
        $this->cache = null;
        $this->all();
    }

    public function getString(string $key, ?string $default = null): ?string
    {
        return $this->all()[$key]['value'] ?? $default;
    }

    public function getInt(string $key, int $default = 0): int
    {
        $value = $this->all()[$key]['value'] ?? null;

        return ($value === null || $value === '') ? $default : (int) $value;
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $value = $this->all()[$key]['value'] ?? null;

        if ($value === null || $value === '') {
            return $default;
        }

        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @return array<mixed>
     */
    public function getJson(string $key): array
    {
        $value = $this->all()[$key]['value'] ?? null;

        if ($value === null || $value === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Decrypt a SECRET row. Returns null when unset or when the row is
     * not typed SECRET, so a misconfigured key fails closed instead of
     * being used as a plaintext credential.
     */
    public function secret(string $key): ?string
    {
        $row = $this->all()[$key] ?? null;

        if ($row === null || $row['value'] === null || $row['value'] === '') {
            return null;
        }

        if ($row['type'] !== 'SECRET') {
            throw new RuntimeException("Config '{$key}' is not typed SECRET; refusing to treat it as one.");
        }

        return $this->decrypt($row['value'], $key);
    }

    /**
     * The only subset safe to serialise to the Android client.
     *
     * @return array<string, mixed>
     */
    public function publicConfig(): array
    {
        $out = [];

        foreach ($this->all() as $key => $row) {
            if (!$row['public'] || $row['type'] === 'SECRET') {
                continue;
            }

            $out[$key] = match ($row['type']) {
                'INT'  => (int) $row['value'],
                'BOOL' => in_array(strtolower((string) $row['value']), ['1', 'true', 'yes', 'on'], true),
                'JSON' => json_decode((string) $row['value'], true) ?? [],
                default => $row['value'],
            };
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Writes — administrator only; callers enforce Authorize::isAdmin()
    // ------------------------------------------------------------------

    /**
     * Update one setting. Secrets are encrypted here, never stored as
     * typed. Passing null clears the value but keeps the key.
     */
    public function set(string $key, ?string $value, ?int $actorUserId = null): void
    {
        $existing = $this->all()[$key] ?? throw new RuntimeException("Unknown config key '{$key}'.");

        $stored = ($value === null)
            ? null
            : ($existing['type'] === 'SECRET' ? $this->encrypt($value, $key) : $value);

        $stmt = $this->db->prepare(
            'UPDATE SYSTEM_CONFIG SET config_value = :v, updated_by = :u WHERE config_key = :k'
        );
        $stmt->execute([':v' => $stored, ':u' => $actorUserId, ':k' => $key]);

        $this->audit($actorUserId, $key);

        $this->cache = null;
    }

    /**
     * Generate a fresh key file. Run once, as root, at install time:
     *   php tools/gen_config_key.php /etc/aedfinder/config.key
     */
    public static function generateKeyMaterial(): string
    {
        return base64_encode(random_bytes(self::SECRET_KEY_BYTES));
    }

    // ------------------------------------------------------------------
    // Crypto
    // ------------------------------------------------------------------

    private function encrypt(#[SensitiveParameter] string $plaintext, string $key): string
    {
        $nonce  = random_bytes(self::NONCE_BYTES);
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, $this->encryptionKey($key));

        return base64_encode($nonce . $cipher);
    }

    private function decrypt(string $payload, string $key): string
    {
        $raw = base64_decode($payload, true);

        if ($raw === false || strlen($raw) <= self::NONCE_BYTES) {
            throw new RuntimeException("Secret for '{$key}' is not valid ciphertext.");
        }

        $nonce  = substr($raw, 0, self::NONCE_BYTES);
        $cipher = substr($raw, self::NONCE_BYTES);

        $plaintext = sodium_crypto_secretbox_open($cipher, $nonce, $this->encryptionKey($key));

        if ($plaintext === false) {
            throw new RuntimeException(
                "Unable to decrypt '{$key}'. The key file does not match the stored ciphertext."
            );
        }

        return $plaintext;
    }

    private function encryptionKey(string $key): string
    {
        static $material = null;

        if ($material === null) {
            if (!extension_loaded('sodium')) {
                throw new RuntimeException(
                    'The sodium extension is required to read SECRET configuration values. '
                    . 'Enable extension=sodium in php.ini and reload PHP. '
                    . '(Windows/Laragon: uncomment the line; Debian: apt install php8.2-common.)'
                );
            }

            if (!is_readable($this->keyFile)) {
                throw new RuntimeException("Config key file not readable: {$this->keyFile}");
            }

            // Portable control first: the key must never live under the
            // document root, on any platform.
            if ($this->isInsideDocumentRoot()) {
                throw new RuntimeException(
                    "Config key file {$this->keyFile} is inside the document root. "
                    . 'Move it outside the web root (default /etc/aedfinder/config.key).'
                );
            }

            $perms = fileperms($this->keyFile);

            // POSIX only. Windows has no group/other mode bits — PHP
            // reports 0666 for every file there, so this check would
            // reject a private file and prove nothing. On the Debian
            // target it is enforced; on a Windows dev box the equivalent
            // control is the directory ACL, which PHP cannot read.
            if (PHP_OS_FAMILY !== 'Windows' && $perms !== false && ($perms & 0o077) !== 0) {
                throw new RuntimeException(
                    "Config key file {$this->keyFile} must be mode 0600 (chmod 600 {$this->keyFile})."
                );
            }

            $contents = trim((string) file_get_contents($this->keyFile));
            $decoded  = base64_decode($contents, true);

            if ($decoded === false || strlen($decoded) !== self::SECRET_KEY_BYTES) {
                throw new RuntimeException(
                    "Config key file {$this->keyFile} must contain a base64-encoded 32-byte key."
                );
            }

            $material = $decoded;
        }

        // Bound the key to the setting name so one valid ciphertext cannot
        // be replayed under a different config_key.
        return hash_hkdf('sha256', $material, self::SECRET_KEY_BYTES, 'aedfinder.config:' . $key, true);
    }

    // ------------------------------------------------------------------

    /**
     * Is the key file inside the web root? A key reachable over HTTP is
     * not a secret, whatever its file mode says.
     */
    private function isInsideDocumentRoot(): bool
    {
        $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';

        if (!is_string($docRoot) || $docRoot === '') {
            return false;
        }

        $docRoot = realpath($docRoot);
        $keyFile = realpath($this->keyFile);

        if ($docRoot === false || $keyFile === false) {
            return false;
        }

        // Compare with a separator so /var/www/site-other is not treated
        // as being inside /var/www/site.
        return str_starts_with($keyFile, rtrim($docRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    }

    private function audit(?int $actorUserId, string $key): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO AUDIT_TRAIL (actor_user_id, actor_label, action_type, target_table, action_details)
             VALUES (:u, :label, :action, :table, :details)'
        );

        $stmt->execute([
            ':u'       => $actorUserId,
            ':label'   => $actorUserId === null ? 'system' : null,
            ':action'  => 'CONFIG_UPDATED',
            ':table'   => 'SYSTEM_CONFIG',
            ':details' => 'Updated ' . $key,
        ]);
    }
}
