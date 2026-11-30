<?php

declare(strict_types=1);

namespace AEDFinder\Service;

use AEDFinder\Auth\TokenService;
use AEDFinder\Repository\AuditRepository;
use AEDFinder\Repository\UserRepository;
use AEDFinder\Support\ValidationException;

/**
 * UC_11 Authenticate_User for the Android client.
 *
 * The app needs to register a bystander and get a token without a
 * browser, so this is intentionally the same rules as the portal but a
 * different transport: JSON in, JSON plus a bearer token out.
 *
 * The token is issued on registration as well as on login. A new user
 * who has just registered is about to press SOS; making them perform a
 * second round-trip first is a way to lose an emergency report.
 */
final class AuthService
{
    private const MIN_PASSWORD_LENGTH = 8;

    public function __construct(
        private readonly UserRepository $users,
        private readonly AuditRepository $audit,
        private readonly TokenService $tokens,
    ) {
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function register(array $input, string $ip): array
    {
        $fullName = trim((string) ($input['full_name'] ?? ''));
        $email    = strtolower(trim((string) ($input['email'] ?? '')));
        $phone    = trim((string) ($input['phone_number'] ?? $input['phone'] ?? ''));
        $password = (string) ($input['password'] ?? '');

        if (mb_strlen($fullName) < 2 || mb_strlen($fullName) > 100) {
            throw new ValidationException('INVALID_NAME', 'full_name must be 2 to 100 characters.');
        }

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ValidationException('INVALID_EMAIL', 'A valid email address is required.');
        }

        $phone = $this->normalisePhone($phone);

        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new ValidationException(
                'WEAK_PASSWORD',
                'password must be at least ' . self::MIN_PASSWORD_LENGTH . ' characters.'
            );
        }

        // Checked before the insert so the client gets a clear code rather
        // than a duplicate-key error it cannot act on.
        if ($this->users->emailExists($email)) {
            throw new ValidationException('EMAIL_TAKEN', 'That email is already registered.', 409);
        }

        if ($this->users->phoneExists($phone)) {
            throw new ValidationException('PHONE_TAKEN', 'That phone number is already registered.', 409);
        }

        $contact = isset($input['emergency_contact']) && is_string($input['emergency_contact'])
            ? $this->normalisePhone($input['emergency_contact'], false)
            : null;

        $userId = $this->users->createPublic(
            $fullName,
            $email,
            $phone,
            password_hash($password, PASSWORD_DEFAULT),
            $contact,
        );

        $this->audit->log('AUTH_SUCCESS', $userId, null, 'SYSTEM_USER', $userId, 'Registered via API', $ip);

        $issued = $this->tokens->issue($userId, $this->deviceLabel($input));

        return [
            'user' => [
                'user_id'     => $userId,
                'full_name'   => $fullName,
                'email'       => $email,
                'phone_number'=> $phone,
                'user_role'   => 'PUBLIC',
            ],
            'token'      => $issued['token'],
            'expires_at' => $issued['expires_at'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function login(array $input, string $ip): array
    {
        $email    = strtolower(trim((string) ($input['email'] ?? '')));
        $password = (string) ($input['password'] ?? '');

        if ($email === '' || $password === '') {
            throw new ValidationException('INVALID_CREDENTIALS', 'Email and password are required.');
        }

        $user = $this->users->findForLogin($email);

        // One message for both "no such account" and "wrong password":
        // an API is the easiest place in the system to enumerate accounts.
        if ($user === null || !is_string($user['password_hash']) || $user['password_hash'] === '') {
            $this->audit->log('AUTH_FAILED', null, $email, 'SYSTEM_USER', null, 'Unknown account', $ip);

            throw new ValidationException('INVALID_CREDENTIALS', 'Email or password is incorrect.', 401);
        }

        if (!password_verify($password, $user['password_hash'])) {
            $this->audit->log('AUTH_FAILED', (int) $user['user_id'], $email, 'SYSTEM_USER', null, 'Invalid credentials', $ip);

            throw new ValidationException('INVALID_CREDENTIALS', 'Email or password is incorrect.', 401);
        }

        if (($user['account_status'] ?? 'ACTIVE') !== 'ACTIVE') {
            throw new ValidationException('ACCOUNT_INACTIVE', 'This account is deactivated.', 403);
        }

        $this->audit->log('AUTH_SUCCESS', (int) $user['user_id'], null, 'SYSTEM_USER', (int) $user['user_id'], 'API login', $ip);

        $issued = $this->tokens->issue((int) $user['user_id'], $this->deviceLabel($input));

        return [
            'user' => [
                'user_id'      => (int) $user['user_id'],
                'full_name'    => (string) $user['full_name'],
                'email'        => $user['email'] !== null ? (string) $user['email'] : null,
                'phone_number' => (string) $user['phone_number'],
                'user_role'    => (string) $user['user_role'],
            ],
            'token'      => $issued['token'],
            'expires_at' => $issued['expires_at'],
        ];
    }

    private function normalisePhone(string $phone, bool $required = true): string
    {
        $clean = preg_replace('/[^0-9+]/', '', $phone);

        if (!is_string($clean) || mb_strlen($clean) < 7 || mb_strlen($clean) > 20) {
            if (!$required && $clean === '') {
                return '';
            }

            throw new ValidationException('INVALID_PHONE', 'phone_number is not a valid number.');
        }

        return $clean;
    }

    /** @param array<string, mixed> $input */
    private function deviceLabel(array $input): ?string
    {
        $label = $input['device_label'] ?? null;

        return is_string($label) && trim($label) !== '' ? mb_substr(trim($label), 0, 80) : null;
    }
}
