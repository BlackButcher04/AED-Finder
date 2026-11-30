<?php

declare(strict_types=1);

namespace AEDFinder\Service;

use AEDFinder\Config\SystemConfig;
use AEDFinder\Repository\AedRepository;
use AEDFinder\Support\ValidationException;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * The SOS path.
 *
 * Ordering is the whole point of this class:
 *
 *   1. Validate the report.
 *   2. INSERT the alert and COMMIT.
 *   3. Only then look up the nearest AED, best-effort.
 *
 * If the AED lookup is slow, wrong, or broken, the emergency alert is
 * already durable and already visible on the hospital dashboard. That is
 * BR-03 ("AED availability must never delay the alert") implemented as
 * control flow rather than asserted as a rule in a document, and it is
 * the difference between a prototype and something defensible.
 */
final class AlertService
{
    /** Must match the EMERGENCY_ALERT.incident_type ENUM. */
    private const INCIDENT_TYPES = [
        'CARDIAC_ARREST',
        'UNRESPONSIVE',
        'MEDICAL_EMERGENCY',
        'UNDETERMINED',
    ];

    private const RATE_WINDOW_MINUTES = 10;

    public function __construct(
        private readonly PDO $db,
        private readonly AedRepository $aeds,
        private readonly SystemConfig $config,
    ) {
    }

    /**
     * @param array<string, mixed>      $input
     * @param array<string, mixed>|null $user authenticated reporter, or null for a guest
     * @return array<string, mixed>
     */
    public function create(array $input, ?array $user, string $ip): array
    {
        $lat = $this->coordinate($input['latitude'] ?? null, 90.0, 'latitude');
        $lng = $this->coordinate($input['longitude'] ?? null, 180.0, 'longitude');

        if ($lat === 0.0 && $lng === 0.0) {
            // The spec's exceptional flow E1: (0,0) is a failed sensor
            // read, not the Gulf of Guinea.
            throw new ValidationException('INVALID_COORDINATE', 'Coordinates (0,0) indicate a failed GPS fix.');
        }

        $accuracy   = $this->optionalInt($input['accuracy_m'] ?? null);
        $maxAccuracy = $this->config->getInt('api.min_accuracy_m', 0);

        if ($accuracy !== null && $maxAccuracy > 0 && $accuracy > $maxAccuracy) {
            throw new ValidationException(
                'ACCURACY_TOO_LOW',
                "Location accuracy of {$accuracy} m is worse than the {$maxAccuracy} m limit."
            );
        }

        $incident = strtoupper(trim((string) ($input['incident_type'] ?? 'UNDETERMINED')));

        if (!in_array($incident, self::INCIDENT_TYPES, true)) {
            throw new ValidationException(
                'INVALID_INCIDENT_TYPE',
                'incident_type must be one of: ' . implode(', ', self::INCIDENT_TYPES) . '.'
            );
        }

        $phone = isset($input['reporter_phone']) && $input['reporter_phone'] !== null
            ? $this->phone((string) $input['reporter_phone'])
            : null;

        if ($user === null && $phone === null) {
            throw new ValidationException(
                'REPORTER_REQUIRED',
                'Provide a bearer token or a reporter_phone number.'
            );
        }

        $this->assertWithinRateLimit($user, $phone);

        $hospitalId = $this->resolveHospital($input['hospital_id'] ?? null);

        // ---- 1. Persist first, commit, then do anything that can be slow.
        $this->db->beginTransaction();

        try {
            $stmt = $this->db->prepare(
                'INSERT INTO EMERGENCY_ALERT
                   (hospital_id, reporter_user_id, reporter_phone, latitude, longitude,
                    accuracy_m, device_time, incident_type, remarks)
                 VALUES (:hid, :uid, :phone, :lat, :lng, :acc, :dev, :type, :notes)'
            );

            $stmt->execute([
                ':hid'   => $hospitalId,
                ':uid'   => $user['user_id'] ?? null,
                ':phone' => $phone,
                ':lat'   => $lat,
                ':lng'   => $lng,
                ':acc'   => $accuracy,
                ':dev'   => $this->deviceTime($input['device_time'] ?? null),
                ':type'  => $incident,
                ':notes' => $this->trimmed($input['remarks'] ?? null, 1000),
            ]);

            $alertId = (int) $this->db->lastInsertId();

            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }

        // ---- 2. Proximity is best-effort and must never lose an alert.
        $nearest = [];

        try {
            $nearest = $this->aeds->nearest($lat, $lng, 3);

            if ($nearest !== []) {
                $this->db->prepare(
                    'UPDATE EMERGENCY_ALERT SET nearest_aed_id = :aed WHERE alert_id = :id'
                )->execute([
                    ':aed' => (int) $nearest[0]['aed_id'],
                    ':id'  => $alertId,
                ]);
            }
        } catch (Throwable $e) {
            // Deliberately swallowed: the alert is already committed and
            // the ED already has it. Record the degradation, do not fail.
            error_log('[aedfinder] nearest-AED lookup failed for alert ' . $alertId . ': ' . $e->getMessage());
        }

        $this->audit($alertId, $user, $phone, $ip, count($nearest));

        return [
            'alert_id'               => $alertId,
            'alert_ref'              => 'ALT-' . gmdate('Y') . '-' . str_pad((string) $alertId, 4, '0', STR_PAD_LEFT),
            'status'                 => 'PENDING',
            'incident_type'          => $incident,
            'hospital_id'            => $hospitalId,
            'checkin_time'           => gmdate('c'),
            'nearest_aed'            => $nearest[0] ?? null,
            'nearest_aed_candidates' => $nearest,
            'aed_lookup_performed'   => $nearest !== [],
        ];
    }

    // ------------------------------------------------------------------
    // Validation helpers
    // ------------------------------------------------------------------

    private function coordinate(mixed $value, float $bound, string $label): float
    {
        $isNumeric = is_int($value) || is_float($value) || (is_string($value) && is_numeric($value));

        if (!$isNumeric) {
            throw new ValidationException(
                'INVALID_COORDINATE',
                "Missing or non-numeric {$label}."
            );
        }

        $number = (float) $value;

        if (!is_finite($number) || $number < -$bound || $number > $bound) {
            throw new ValidationException(
                'INVALID_COORDINATE',
                "{$label} must be between " . (-$bound) . " and {$bound}."
            );
        }

        return $number;
    }

    private function phone(string $value): string
    {
        $clean = preg_replace('/[^0-9+]/', '', $value);

        if (!is_string($clean) || strlen($clean) < 7 || strlen($clean) > 20) {
            throw new ValidationException('INVALID_PHONE', 'Reporter phone number is not valid.');
        }

        return $clean;
    }

    private function optionalInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    private function deviceTime(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            $parsed = new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }

        return $parsed->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function trimmed(mixed $value, int $maxLength): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $maxLength);
    }

    private function resolveHospital(mixed $requested): ?int
    {
        if ($requested !== null && is_numeric($requested)) {
            return (int) $requested;
        }

        $fallback = $this->config->getInt('demo.default_hospital_id', 0);

        return $fallback > 0 ? $fallback : null;
    }

    /**
     * A bystander in an emergency must not be blocked by a rate limiter,
     * so the limit is generous and the failure message points at 999.
     */
    private function assertWithinRateLimit(?array $user, ?string $phone): void
    {
        $limit = $this->config->getInt('api.alert_rate_limit_min', 0);

        if ($limit <= 0) {
            return;
        }

        // Interpolated constant, not a bound parameter: MySQL does not
        // accept a placeholder inside INTERVAL.
        $window = ' AND checkin_time >= UTC_TIMESTAMP() - INTERVAL ' . self::RATE_WINDOW_MINUTES . ' MINUTE';

        if ($user !== null) {
            $stmt = $this->db->prepare(
                'SELECT COUNT(*) AS total FROM EMERGENCY_ALERT WHERE reporter_user_id = :uid' . $window
            );
            $stmt->execute([':uid' => (int) $user['user_id']]);
        } else {
            $stmt = $this->db->prepare(
                'SELECT COUNT(*) AS total FROM EMERGENCY_ALERT WHERE reporter_phone = :phone' . $window
            );
            $stmt->execute([':phone' => $phone]);
        }

        $total = (int) ($stmt->fetch()['total'] ?? 0);

        if ($total >= $limit) {
            throw new ValidationException(
                'RATE_LIMITED',
                'Too many alerts from this reporter. Call 999 if this is a real emergency.',
                429
            );
        }
    }

    private function audit(int $alertId, ?array $user, ?string $phone, string $ip, int $aedCount): void
    {
        $this->db->prepare(
            'INSERT INTO AUDIT_TRAIL
               (actor_user_id, actor_label, action_type, target_table, target_record_id, action_details, ip_address)
             VALUES (:uid, :label, :action, :table, :rid, :details, :ip)'
        )->execute([
            ':uid'     => $user['user_id'] ?? null,
            ':label'   => $user === null ? ('guest:' . ($phone ?? 'unknown')) : null,
            ':action'  => 'ALERT_RECEIVED',
            ':table'   => 'EMERGENCY_ALERT',
            ':rid'     => $alertId,
            ':details' => 'SOS accepted; ' . $aedCount . ' AED candidate(s) resolved',
            ':ip'      => $ip,
        ]);
    }
}
