<?php

declare(strict_types=1);

namespace AEDFinder\Auth;

use PDO;

/**
 * Bearer tokens for the Android client.
 *
 * Only the SHA-256 of the token is stored, so a database dump cannot be
 * replayed against the API. Tokens are revocable and expiring, which a
 * static key compiled into an APK never is.
 */
final class TokenService
{
    public function __construct(
        private readonly PDO $db,
        private readonly int $ttlMinutes = 480,
    ) {
    }

    /** @return array{token: string, expires_at: ?string} */
    public function issue(int $userId, ?string $deviceLabel = null): array
    {
        $token     = bin2hex(random_bytes(32));
        $expiresAt = $this->ttlMinutes > 0
            ? gmdate('Y-m-d H:i:s', time() + $this->ttlMinutes * 60)
            : null;

        $stmt = $this->db->prepare(
            'INSERT INTO API_TOKEN (user_id, token_hash, device_label, expires_at)
             VALUES (:uid, :hash, :label, :exp)'
        );
        $stmt->execute([
            ':uid'   => $userId,
            ':hash'  => hash('sha256', $token),
            ':label' => $deviceLabel,
            ':exp'   => $expiresAt,
        ]);

        return ['token' => $token, 'expires_at' => $expiresAt];
    }

    /**
     * @return array<string, mixed>|null the authenticated user, or null
     */
    public function authenticate(?string $token): ?array
    {
        if ($token === null || $token === '') {
            return null;
        }

        $stmt = $this->db->prepare(
            "SELECT u.user_id, u.full_name, u.email, u.phone_number, u.user_role, t.token_id
             FROM API_TOKEN t
             JOIN SYSTEM_USER u ON u.user_id = t.user_id
             WHERE t.token_hash = :hash
               AND t.revoked_at IS NULL
               AND (t.expires_at IS NULL OR t.expires_at > UTC_TIMESTAMP())
               AND u.account_status = 'ACTIVE'
             LIMIT 1"
        );
        $stmt->execute([':hash' => hash('sha256', $token)]);

        $row = $stmt->fetch();

        if ($row === false) {
            return null;
        }

        $this->db->prepare('UPDATE API_TOKEN SET last_used_at = UTC_TIMESTAMP() WHERE token_id = :id')
            ->execute([':id' => (int) $row['token_id']]);

        unset($row['token_id']);

        return $row;
    }

    public function revokeAllFor(int $userId): void
    {
        $this->db->prepare(
            'UPDATE API_TOKEN SET revoked_at = UTC_TIMESTAMP()
             WHERE user_id = :uid AND revoked_at IS NULL'
        )->execute([':uid' => $userId]);
    }

    /**
     * Revoke exactly one token — what "sign out" means for the app. A
     * missing or already-revoked token is not an error: the caller only
     * needs the end state.
     */
    public function revoke(string $token): void
    {
        $this->db->prepare(
            'UPDATE API_TOKEN SET revoked_at = UTC_TIMESTAMP()
             WHERE token_hash = :hash AND revoked_at IS NULL'
        )->execute([':hash' => hash('sha256', $token)]);
    }
}
