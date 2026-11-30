<?php

declare(strict_types=1);

namespace AEDFinder\Portal;

use AEDFinder\Repository\AuditRepository;

/**
 * Role checks for portal routes.
 *
 * Kept in one class so a new page cannot invent its own rule. The
 * ACCESS_DENIED row is written here, which means an unauthorised request
 * is always visible on the Audit Trail page — the demonstration in
 * BUILD_PLAN §8 depends on that.
 */
final class Authorize
{
    public const STAFF_ROLES = ['STAFF', 'ADMIN'];
    public const ADMIN_ONLY  = ['ADMIN'];

    public function __construct(
        private readonly AuditRepository $audit,
        private readonly string $ip,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function requireLogin(): array
    {
        $user = Session::user();

        if ($user === null) {
            throw HttpError::redirect(View::url('/portal/login'));
        }

        return $user;
    }

    /**
     * @param list<string> $roles
     * @return array<string, mixed>
     */
    public function requireRole(array $roles, string $what = 'this page'): array
    {
        $user = $this->requireLogin();

        if (in_array((string) $user['user_role'], $roles, true)) {
            return $user;
        }

        $this->audit->log(
            'ACCESS_DENIED',
            (int) $user['user_id'],
            null,
            'SYSTEM_ADMIN',
            null,
            'Role ' . $user['user_role'] . ' requested ' . $what,
            $this->ip,
        );

        throw HttpError::forbidden('Your role (' . $user['user_role'] . ') may not access ' . $what . '.');
    }

    public function isAdmin(): bool
    {
        return Session::role() === 'ADMIN';
    }
}
