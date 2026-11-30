<?php

declare(strict_types=1);

namespace AEDFinder\Portal;

use AEDFinder\Repository\AedRepository;
use AEDFinder\Repository\AuditRepository;
use AEDFinder\Repository\UserRepository;
use PDO;

/**
 * Portal authentication: one endpoint, three outcomes.
 *
 *   1. Correct credentials and a STAFF/ADMIN role -> session.
 *   2. Correct credentials but a PUBLIC account -> refused, because the
 *      portal is the hospital's operational surface, not the end-user app.
 *   3. Anything else -> AUTH_FAILED, which is also the lockout counter.
 *
 * Every outcome is recorded, including the failures. A login page that
 * only logs successes cannot show an examiner a brute-force attempt.
 */
final class Auth
{
    private const LOCKOUT_WINDOW_MINUTES = 15;

    public function __construct(
        private readonly PDO $db,
        private readonly UserRepository $users,
        private readonly AuditRepository $audit,
    ) {
    }

    /**
     * @return array{ok: bool, user?: array<string, mixed>, error?: string, locked?: bool}
     */
    public function attempt(string $email, string $password, string $ip, int $maxAttempts): array
    {
        $email = strtolower(trim($email));

        if ($email === '' || $password === '') {
            return ['ok' => false, 'error' => 'Enter your email and password.'];
        }

        if ($maxAttempts > 0) {
            $failures = $this->audit->failedLoginsSince($email, self::LOCKOUT_WINDOW_MINUTES);

            if ($failures >= $maxAttempts) {
                $this->audit->log(
                    'AUTH_FAILED',
                    null,
                    $email,
                    'SYSTEM_USER',
                    null,
                    'Locked out after ' . $failures . ' failed attempts',
                    $ip,
                );

                return [
                    'ok'     => false,
                    'locked' => true,
                    'error'  => 'Too many failed attempts. Try again in 15 minutes.',
                ];
            }
        }

        $user = $this->users->findForLogin($email);

        // Constant-ish work whether or not the account exists: verifying
        // against a dummy hash keeps a missing email from being
        // distinguishable by response time.
        $hash = $user['password_hash'] ?? '$2y$12$invalidinvalidinvalidinvalidinvalidinvalidinvalidinvalidinvalid';

        if (!is_string($hash) || $hash === '' || $hash === null) {
            $hash = '$2y$12$invalidinvalidinvalidinvalidinvalidinvalidinvalidinvalidinvalid';
        }

        if (!password_verify($password, $hash) || $user === null) {
            $this->audit->log('AUTH_FAILED', $user['user_id'] ?? null, $email, 'SYSTEM_USER', null, 'Invalid credentials', $ip);

            return ['ok' => false, 'error' => 'Email or password is incorrect.'];
        }

        if (($user['account_status'] ?? 'ACTIVE') !== 'ACTIVE') {
            $this->audit->log('ACCESS_DENIED', (int) $user['user_id'], null, 'SYSTEM_USER', (int) $user['user_id'], 'Deactivated account tried to log in', $ip);

            return ['ok' => false, 'error' => 'This account is suspended. Contact an administrator.'];
        }

        if (!in_array($user['user_role'], ['STAFF', 'ADMIN'], true)) {
            $this->audit->log('ACCESS_DENIED', (int) $user['user_id'], null, 'SYSTEM_USER', (int) $user['user_id'], 'PUBLIC account attempted portal login', $ip);

            return ['ok' => false, 'error' => 'The portal is for hospital staff. Use the Android app instead.'];
        }

        // Upgrade the stored hash if the cost factor moved on.
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $this->db->prepare('UPDATE SYSTEM_USER SET password_hash = :h WHERE user_id = :id')
                ->execute([':h' => password_hash($password, PASSWORD_DEFAULT), ':id' => (int) $user['user_id']]);
        }

        $this->audit->log('AUTH_SUCCESS', (int) $user['user_id'], null, 'SYSTEM_USER', (int) $user['user_id'], 'Portal login', $ip);

        return ['ok' => true, 'user' => $user];
    }

    /**
     * Register a PUBLIC user for the Android client. The portal never
     * creates staff accounts — those are provisioned by an administrator.
     */
    public function register(
        string $fullName,
        string $email,
        string $phone,
        string $password,
        ?string $emergencyContact,
        string $ip,
    ): int {
        $hash  = password_hash($password, PASSWORD_DEFAULT);
        $id    = $this->users->createPublic($fullName, $email, $phone, $hash, $emergencyContact);

        $this->audit->log('AUTH_SUCCESS', $id, null, 'SYSTEM_USER', $id, 'Registered via API', $ip);

        return $id;
    }
}
