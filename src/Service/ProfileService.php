<?php

declare(strict_types=1);

namespace AEDFinder\Service;

use AEDFinder\Repository\AuditRepository;
use AEDFinder\Repository\ProfileRepository;
use AEDFinder\Support\ValidationException;

/**
 * UC_11 profile: read and update the signed-in user's own record.
 *
 * <p>Only self-service fields are accepted. Email, role and account status are
 * deliberately not here — changing those is an administrative action, and
 * accepting them from this route would turn a profile form into a privilege
 * escalation.
 */
final class ProfileService
{
    /** Must match the values the portal's user form offers. */
    private const BLOOD_TYPES = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

    private const MAX_NOTES = 1000;

    public function __construct(
        private readonly ProfileRepository $profiles,
        private readonly AuditRepository $audit,
    ) {
    }

    /** @return array<string, mixed> */
    public function read(int $userId): array
    {
        $row = $this->profiles->find($userId);

        if ($row === null) {
            throw new ValidationException('NOT_FOUND', 'No such account.', 404);
        }

        return $this->shape($row);
    }

    /**
     * Partial update: a field that is absent keeps its stored value.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(int $userId, array $input, string $ip): array
    {
        $current = $this->profiles->find($userId);

        if ($current === null) {
            throw new ValidationException('NOT_FOUND', 'No such account.', 404);
        }

        $fullName = array_key_exists('full_name', $input)
            ? trim((string) $input['full_name'])
            : (string) $current['full_name'];

        if (mb_strlen($fullName) < 2 || mb_strlen($fullName) > 100) {
            throw new ValidationException('INVALID_NAME', 'full_name must be 2 to 100 characters.');
        }

        $phone = array_key_exists('phone_number', $input)
            ? $this->requiredPhone((string) $input['phone_number'])
            : (string) $current['phone_number'];

        $contact = array_key_exists('emergency_contact', $input)
            ? $this->optionalPhone($input['emergency_contact'])
            : $this->nullableString($current['emergency_contact']);

        $bloodType = array_key_exists('blood_type', $input)
            ? $this->bloodType($input['blood_type'])
            : $this->nullableString($current['blood_type']);

        $notes = array_key_exists('medical_notes', $input)
            ? $this->notes($input['medical_notes'])
            : $this->nullableString($current['medical_notes']);

        $this->profiles->update($userId, $fullName, $phone, $contact, $bloodType, $notes);

        $this->audit->log(
            // AUDIT_TRAIL.action_type is an ENUM and has no PROFILE_UPDATED;
            // USER_MODIFIED is the existing value that covers a self-service
            // change to one's own record. Reusing it avoids a schema migration
            // on a deployment that is already running.
            'USER_MODIFIED',
            $userId,
            null,
            'PUBLIC_USER',
            $userId,
            'Updated own emergency information',
            $ip,
        );

        return $this->read($userId);
    }

    // ------------------------------------------------------------------ shape

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function shape(array $row): array
    {
        return [
            'user' => [
                'user_id'      => (int) $row['user_id'],
                'full_name'    => (string) $row['full_name'],
                'email'        => $row['email'],
                'phone_number' => (string) $row['phone_number'],
                'user_role'    => (string) $row['user_role'],
            ],
            'profile' => [
                'emergency_contact' => $this->nullableString($row['emergency_contact']),
                'blood_type'        => $this->nullableString($row['blood_type']),
                'medical_notes'     => $this->nullableString($row['medical_notes']),
            ],
        ];
    }

    // ------------------------------------------------------------- validation

    private function bloodType(mixed $value): ?string
    {
        $candidate = $this->nullableString($value);

        if ($candidate === null) {
            return null;
        }

        $candidate = strtoupper(str_replace(' ', '', $candidate));

        if (!in_array($candidate, self::BLOOD_TYPES, true)) {
            throw new ValidationException(
                'INVALID_BLOOD_TYPE',
                'blood_type must be one of: ' . implode(', ', self::BLOOD_TYPES) . '.'
            );
        }

        return $candidate;
    }

    private function notes(mixed $value): ?string
    {
        $candidate = $this->nullableString($value);

        if ($candidate === null) {
            return null;
        }

        if (mb_strlen($candidate) > self::MAX_NOTES) {
            throw new ValidationException(
                'INVALID_NOTES',
                'medical_notes must be at most ' . self::MAX_NOTES . ' characters.'
            );
        }

        return $candidate;
    }

    private function requiredPhone(string $value): string
    {
        $clean = preg_replace('/[^0-9+]/', '', $value);

        if (!is_string($clean) || strlen($clean) < 7 || strlen($clean) > 20) {
            throw new ValidationException('INVALID_PHONE', 'phone_number is not valid.');
        }

        return $clean;
    }

    private function optionalPhone(mixed $value): ?string
    {
        $candidate = $this->nullableString($value);

        if ($candidate === null) {
            return null;
        }

        $clean = preg_replace('/[^0-9+]/', '', $candidate);

        if (!is_string($clean) || strlen($clean) < 7 || strlen($clean) > 20) {
            throw new ValidationException('INVALID_PHONE', 'emergency_contact is not valid.');
        }

        return $clean;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
