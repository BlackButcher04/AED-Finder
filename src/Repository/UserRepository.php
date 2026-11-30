<?php

declare(strict_types=1);

namespace AEDFinder\Repository;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Users, and the role specialisations behind them.
 *
 * SYSTEM_USER is a supertype with three disjoint subtypes, so a single
 * login query joins the subtype tables rather than branching on role in
 * PHP. Staff carry a hospital_id, which is what scopes their alert board.
 *
 * UC_09 Manage_User adds administration: a directory across all three
 * roles, creation and editing of STAFF/ADMIN accounts, role changes that
 * migrate the subtype row, suspension instead of deletion (C-09), and
 * password resets.
 */
final class UserRepository
{
    public const ROLES = ['PUBLIC', 'STAFF', 'ADMIN'];
    public const STATUSES = ['ACTIVE', 'SUSPENDED'];

    public function __construct(private readonly PDO $db)
    {
    }

    // ------------------------------------------------------------------
    // Reads
    // ------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function findForLogin(string $email): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT u.user_id, u.full_name, u.email, u.phone_number, u.password_hash,
                    u.user_role, u.account_status,
                    s.hospital_id, h.hospital_name, s.staff_badge_no, s.department
             FROM SYSTEM_USER u
             LEFT JOIN HOSPITAL_STAFF s ON s.user_id = u.user_id
             LEFT JOIN HOSPITAL h       ON h.hospital_id = s.hospital_id
             WHERE u.email = :email
             LIMIT 1'
        );
        $stmt->execute([':email' => $email]);

        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public function findById(int $userId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT u.user_id, u.full_name, u.email, u.phone_number, u.user_role, u.account_status,
                    u.created_at, s.hospital_id, h.hospital_name
             FROM SYSTEM_USER u
             LEFT JOIN HOSPITAL_STAFF s ON s.user_id = u.user_id
             LEFT JOIN HOSPITAL h       ON h.hospital_id = s.hospital_id
             WHERE u.user_id = :id'
        );
        $stmt->execute([':id' => $userId]);

        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * One row with every subtype's columns, for the edit form.
     *
     * @return array<string, mixed>|null
     */
    public function findDetailed(int $userId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT u.user_id, u.full_name, u.email, u.phone_number, u.user_role,
                    u.account_status, u.created_at,
                    p.emergency_contact, p.blood_type, p.medical_notes,
                    s.hospital_id, s.staff_badge_no, s.department, s.shift_status,
                    a.admin_level, a.access_scope,
                    h.hospital_name
             FROM SYSTEM_USER u
             LEFT JOIN PUBLIC_USER p    ON p.user_id = u.user_id
             LEFT JOIN HOSPITAL_STAFF s ON s.user_id = u.user_id
             LEFT JOIN HOSPITAL h       ON h.hospital_id = s.hospital_id
             LEFT JOIN SYSTEM_ADMIN a   ON a.user_id = u.user_id
             WHERE u.user_id = :id'
        );
        $stmt->execute([':id' => $userId]);

        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Searchable directory across all three roles (HAS_09_02).
     *
     * @return list<array<string, mixed>>
     */
    public function directory(?string $term = null): array
    {
        $sql = 'SELECT u.user_id, u.full_name, u.email, u.phone_number, u.user_role,
                       u.account_status, u.created_at,
                       h.hospital_name, s.staff_badge_no, s.department,
                       a.admin_level
                FROM SYSTEM_USER u
                LEFT JOIN HOSPITAL_STAFF s ON s.user_id = u.user_id
                LEFT JOIN HOSPITAL h       ON h.hospital_id = s.hospital_id
                LEFT JOIN SYSTEM_ADMIN a   ON a.user_id = u.user_id';

        $params = [];

        if ($term !== null && trim($term) !== '') {
            // Distinct placeholders: PDO with native prepares rejects a named
            // parameter used twice in the same statement.
            $sql .= ' WHERE (u.full_name LIKE :t1 OR u.email LIKE :t2
                            OR u.phone_number LIKE :t3 OR u.user_role LIKE :t4)';
            $like = '%' . trim($term) . '%';
            $params = [':t1' => $like, ':t2' => $like, ':t3' => $like, ':t4' => strtoupper(trim($term))];
        }

        $sql .= " ORDER BY FIELD(u.user_role, 'ADMIN', 'STAFF', 'PUBLIC'), u.full_name";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    public function emailExists(string $email, ?int $exceptUserId = null): bool
    {
        $sql = 'SELECT 1 FROM SYSTEM_USER WHERE email = :e';
        $params = [':e' => $email];

        if ($exceptUserId !== null) {
            $sql .= ' AND user_id <> :id';
            $params[':id'] = $exceptUserId;
        }

        $stmt = $this->db->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);

        return $stmt->fetchColumn() !== false;
    }

    public function phoneExists(string $phone, ?int $exceptUserId = null): bool
    {
        $sql = 'SELECT 1 FROM SYSTEM_USER WHERE phone_number = :p';
        $params = [':p' => $phone];

        if ($exceptUserId !== null) {
            $sql .= ' AND user_id <> :id';
            $params[':id'] = $exceptUserId;
        }

        $stmt = $this->db->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);

        return $stmt->fetchColumn() !== false;
    }

    /** E2: is there another ACTIVE admin besides this one? */
    public function otherActiveAdmins(int $exceptUserId): int
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) AS total FROM SYSTEM_USER
             WHERE user_role = 'ADMIN' AND account_status = 'ACTIVE' AND user_id <> :id"
        );
        $stmt->execute([':id' => $exceptUserId]);

        return (int) ($stmt->fetch()['total'] ?? 0);
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->directory();
    }

    // ------------------------------------------------------------------
    // Writes
    // ------------------------------------------------------------------

    /**
     * Register a PUBLIC user: supertype row plus its subtype row, in one
     * transaction so a half-created account cannot exist.
     */
    public function createPublic(
        string $fullName,
        string $email,
        string $phone,
        string $passwordHash,
        ?string $emergencyContact = null,
    ): int {
        return $this->createAccount(
            $fullName,
            $email,
            $phone,
            'PUBLIC',
            'ACTIVE',
            $passwordHash,
            ['emergency_contact' => $emergencyContact],
        );
    }

    /**
     * Create any role (HAS_09_03). The supertype row and its subtype row are
     * written in one transaction — a half-created account would fail every
     * join the portal makes.
     *
     * @param array<string, mixed> $details
     */
    public function createAccount(
        string $fullName,
        string $email,
        string $phone,
        string $role,
        string $accountStatus,
        ?string $passwordHash,
        array $details = [],
    ): int {
        if (!in_array($role, self::ROLES, true)) {
            throw new RuntimeException('Unknown role: ' . $role);
        }

        $this->db->beginTransaction();

        try {
            $this->db->prepare(
                'INSERT INTO SYSTEM_USER (full_name, email, phone_number, password_hash, user_role, account_status)
                 VALUES (:name, :email, :phone, :hash, :role, :status)'
            )->execute([
                ':name'   => $fullName,
                ':email'  => $email,
                ':phone'  => $phone,
                ':hash'   => $passwordHash,
                ':role'   => $role,
                ':status' => $accountStatus,
            ]);

            $userId = (int) $this->db->lastInsertId();
            $this->insertSubtype($userId, $role, $details);

            $this->db->commit();

            return $userId;
        } catch (PDOException $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Update the shared columns and the subtype details.
     *
     * @param array<string, mixed> $details
     */
    public function updateAccount(
        int $userId,
        string $fullName,
        string $email,
        string $phone,
        string $accountStatus,
        array $details = [],
    ): void {
        $this->db->beginTransaction();

        try {
            $this->db->prepare(
                'UPDATE SYSTEM_USER
                    SET full_name = :name, email = :email, phone_number = :phone, account_status = :status
                  WHERE user_id = :id'
            )->execute([
                ':name'   => $fullName,
                ':email'  => $email,
                ':phone'  => $phone,
                ':status' => $accountStatus,
                ':id'     => $userId,
            ]);

            $role = (string) $this->db
                ->query('SELECT user_role FROM SYSTEM_USER WHERE user_id = ' . $userId)
                ->fetchColumn();

            $this->updateSubtype($userId, $role, $details);

            $this->db->commit();
        } catch (PDOException $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Change a user's role, migrating the subtype row (D2).
     *
     * The old subtype row is deleted and the new one inserted in the same
     * transaction, because a PUBLIC_USER row on a STAFF account would make
     * every join ambiguous.
     *
     * @param array<string, mixed> $details
     */
    public function changeRole(int $userId, string $newRole, array $details = []): void
    {
        if (!in_array($newRole, self::ROLES, true)) {
            throw new RuntimeException('Unknown role: ' . $newRole);
        }

        $stmt = $this->db->prepare('SELECT user_role FROM SYSTEM_USER WHERE user_id = :id');
        $stmt->execute([':id' => $userId]);
        $current = $stmt->fetchColumn();

        if ($current === false) {
            throw new RuntimeException('No such user: ' . $userId);
        }

        if ($current === $newRole) {
            $this->updateSubtype($userId, $newRole, $details);

            return;
        }

        $this->db->beginTransaction();

        try {
            foreach (['PUBLIC_USER', 'HOSPITAL_STAFF', 'SYSTEM_ADMIN'] as $table) {
                $this->db->prepare("DELETE FROM {$table} WHERE user_id = :id")->execute([':id' => $userId]);
            }

            $this->db->prepare('UPDATE SYSTEM_USER SET user_role = :role WHERE user_id = :id')
                ->execute([':role' => $newRole, ':id' => $userId]);

            $this->insertSubtype($userId, $newRole, $details);

            $this->db->commit();
        } catch (PDOException $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }
    }

    public function setAccountStatus(int $userId, string $status): void
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new RuntimeException('Unknown account status: ' . $status);
        }

        $this->db->prepare('UPDATE SYSTEM_USER SET account_status = :status WHERE user_id = :id')
            ->execute([':status' => $status, ':id' => $userId]);
    }

    /** A2: admin-triggered password reset. */
    public function setPasswordHash(int $userId, string $hash): void
    {
        $this->db->prepare('UPDATE SYSTEM_USER SET password_hash = :hash WHERE user_id = :id')
            ->execute([':hash' => $hash, ':id' => $userId]);
    }

    // ------------------------------------------------------------------
    // Subtype helpers
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $details */
    private function insertSubtype(int $userId, string $role, array $details): void
    {
        if ($role === 'PUBLIC') {
            $this->db->prepare(
                'INSERT INTO PUBLIC_USER (user_id, emergency_contact, blood_type, medical_notes)
                 VALUES (:id, :contact, :blood, :notes)'
            )->execute([
                ':id'      => $userId,
                ':contact' => $details['emergency_contact'] ?? null,
                ':blood'   => $details['blood_type'] ?? null,
                ':notes'   => $details['medical_notes'] ?? null,
            ]);

            return;
        }

        if ($role === 'STAFF') {
            if (empty($details['hospital_id'])) {
                throw new RuntimeException('A STAFF account needs a hospital_id.');
            }

            $this->db->prepare(
                "INSERT INTO HOSPITAL_STAFF (user_id, hospital_id, staff_badge_no, department, shift_status)
                 VALUES (:id, :hid, :badge, :dept, :shift)"
            )->execute([
                ':id'    => $userId,
                ':hid'   => (int) $details['hospital_id'],
                ':badge' => (string) ($details['staff_badge_no'] ?? ('STAFF-' . $userId)),
                ':dept'  => $details['department'] ?? null,
                ':shift' => in_array($details['shift_status'] ?? 'ON', ['ON', 'OFF'], true)
                    ? $details['shift_status']
                    : 'ON',
            ]);

            return;
        }

        $this->db->prepare(
            'INSERT INTO SYSTEM_ADMIN (user_id, admin_level, access_scope) VALUES (:id, :level, :scope)'
        )->execute([
            ':id'    => $userId,
            ':level' => (string) ($details['admin_level'] ?? 'STANDARD'),
            ':scope' => $details['access_scope'] ?? null,
        ]);
    }

    /** @param array<string, mixed> $details */
    private function updateSubtype(int $userId, string $role, array $details): void
    {
        if ($role === 'PUBLIC') {
            $this->db->prepare(
                'UPDATE PUBLIC_USER
                    SET emergency_contact = :contact, blood_type = :blood, medical_notes = :notes
                  WHERE user_id = :id'
            )->execute([
                ':id'      => $userId,
                ':contact' => $details['emergency_contact'] ?? null,
                ':blood'   => $details['blood_type'] ?? null,
                ':notes'   => $details['medical_notes'] ?? null,
            ]);

            return;
        }

        if ($role === 'STAFF') {
            $this->db->prepare(
                'UPDATE HOSPITAL_STAFF
                    SET hospital_id = :hid, staff_badge_no = :badge, department = :dept, shift_status = :shift
                  WHERE user_id = :id'
            )->execute([
                ':id'    => $userId,
                ':hid'   => (int) ($details['hospital_id'] ?? 0),
                ':badge' => (string) ($details['staff_badge_no'] ?? ''),
                ':dept'  => $details['department'] ?? null,
                ':shift' => in_array($details['shift_status'] ?? 'ON', ['ON', 'OFF'], true)
                    ? $details['shift_status']
                    : 'ON',
            ]);

            return;
        }

        $this->db->prepare(
            'UPDATE SYSTEM_ADMIN SET admin_level = :level, access_scope = :scope WHERE user_id = :id'
        )->execute([
            ':id'    => $userId,
            ':level' => (string) ($details['admin_level'] ?? 'STANDARD'),
            ':scope' => $details['access_scope'] ?? null,
        ]);
    }
}
