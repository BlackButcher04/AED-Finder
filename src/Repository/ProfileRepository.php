<?php

declare(strict_types=1);

namespace AEDFinder\Repository;

use PDO;

/**
 * The signed-in user's own profile.
 *
 * <p>Two tables, deliberately: identity (name, phone) lives on SYSTEM_USER,
 * while emergency information lives on PUBLIC_USER. A STAFF or ADMIN account
 * can hold emergency information too, so the PUBLIC_USER row is upserted
 * rather than assumed to exist.
 */
final class ProfileRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(int $userId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT u.user_id, u.full_name, u.email, u.phone_number, u.user_role, u.account_status,
                    p.emergency_contact, p.blood_type, p.medical_notes
               FROM SYSTEM_USER u
               LEFT JOIN PUBLIC_USER p ON p.user_id = u.user_id
              WHERE u.user_id = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $userId]);

        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Writes all five editable values. The service merges unspecified fields
     * with what is already stored, so this is always a complete row and there
     * is no half-updated profile.
     */
    public function update(
        int $userId,
        string $fullName,
        string $phoneNumber,
        ?string $emergencyContact,
        ?string $bloodType,
        ?string $medicalNotes,
    ): void {
        $stmt = $this->db->prepare(
            'UPDATE SYSTEM_USER SET full_name = :name, phone_number = :phone WHERE user_id = :id'
        );
        $stmt->execute([
            ':name'  => $fullName,
            ':phone' => $phoneNumber,
            ':id'    => $userId,
        ]);

        // VALUES() is still supported on MariaDB 11.4, which is the target.
        $stmt = $this->db->prepare(
            'INSERT INTO PUBLIC_USER (user_id, emergency_contact, blood_type, medical_notes)
             VALUES (:id, :contact, :blood, :notes)
             ON DUPLICATE KEY UPDATE
                emergency_contact = VALUES(emergency_contact),
                blood_type        = VALUES(blood_type),
                medical_notes     = VALUES(medical_notes)'
        );
        $stmt->execute([
            ':id'      => $userId,
            ':contact' => $emergencyContact,
            ':blood'   => $bloodType,
            ':notes'   => $medicalNotes,
        ]);
    }
}
