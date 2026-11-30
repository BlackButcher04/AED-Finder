<?php

declare(strict_types=1);

namespace AEDFinder\Portal;

/**
 * Portal session state.
 *
 * The Android client uses bearer tokens; the portal uses a cookie
 * session, because a browser cannot hold a bearer token safely. Both
 * paths end up calling the same repositories and the same audit trail.
 *
 * Cookie flags are set here and nowhere else: HttpOnly (no JavaScript
 * access), SameSite=Lax (no cross-site POST), Secure when served over
 * TLS. session_regenerate_id() on login prevents session fixation.
 */
final class Session
{
    private const COOKIE_NAME = 'aedfinder_portal';
    private const CSRF_KEY    = '_csrf';

    public static function start(bool $secure): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        session_name(self::COOKIE_NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => $secure,
        ]);

        session_start();
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function login(array $user): void
    {
        // Drop any pre-login session id: an attacker who fixed the id
        // before login would otherwise inherit the authenticated state.
        session_regenerate_id(true);

        $_SESSION['user'] = [
            'user_id'      => (int) $user['user_id'],
            'full_name'    => (string) $user['full_name'],
            'email'        => $user['email'] !== null ? (string) $user['email'] : null,
            'user_role'    => (string) $user['user_role'],
            'hospital_id'  => $user['hospital_id'] !== null ? (int) $user['hospital_id'] : null,
            'hospital_name'=> $user['hospital_name'] !== null ? (string) $user['hospital_name'] : null,
        ];

        $_SESSION['last_seen'] = time();
    }

    /** @return array<string, mixed>|null */
    public static function user(): ?array
    {
        $user = $_SESSION['user'] ?? null;

        return is_array($user) ? $user : null;
    }

    public static function userId(): ?int
    {
        $user = self::user();

        return $user === null ? null : (int) $user['user_id'];
    }

    public static function role(): ?string
    {
        $user = self::user();

        return $user === null ? null : (string) $user['user_role'];
    }

    /**
     * Idle timeout. Returns false when the session has expired, having
     * cleared it, so the caller can bounce to the login page with a
     * message rather than showing a half-working page.
     */
    public static function enforceIdleTimeout(int $ttlMinutes): bool
    {
        $last = $_SESSION['last_seen'] ?? null;

        if (!is_int($last)) {
            $_SESSION['last_seen'] = time();

            return true;
        }

        if ($ttlMinutes > 0 && (time() - $last) > $ttlMinutes * 60) {
            self::logout();

            return false;
        }

        $_SESSION['last_seen'] = time();

        return true;
    }

    public static function logout(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(self::COOKIE_NAME, '', [
                'expires'  => time() - 42000,
                'path'     => $params['path'],
                'domain'   => $params['domain'],
                'secure'   => (bool) $params['secure'],
                'httponly' => (bool) $params['httponly'],
                'samesite' => 'Lax',
            ]);
        }

        session_destroy();
    }

    // ------------------------------------------------------------------
    // CSRF
    // ------------------------------------------------------------------

    public static function csrfToken(): string
    {
        if (!isset($_SESSION[self::CSRF_KEY]) || !is_string($_SESSION[self::CSRF_KEY])) {
            $_SESSION[self::CSRF_KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::CSRF_KEY];
    }

    public static function validateCsrf(mixed $submitted): bool
    {
        $expected = $_SESSION[self::CSRF_KEY] ?? null;

        if (!is_string($expected) || !is_string($submitted) || $submitted === '') {
            return false;
        }

        return hash_equals($expected, $submitted);
    }

    // ------------------------------------------------------------------
    // Flash messages — survive one redirect
    // ------------------------------------------------------------------

    public static function flash(string $type, string $message): void
    {
        $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
    }

    /** @return list<array{type: string, message: string}> */
    public static function takeFlash(): array
    {
        $messages = $_SESSION['_flash'] ?? [];
        unset($_SESSION['_flash']);

        return is_array($messages) ? $messages : [];
    }
}
