<?php

declare(strict_types=1);

namespace AEDFinder\Repository;

use PDO;

/**
 * AED proximity and search.
 *
 * All distance maths happens in MariaDB. The Android client receives a
 * ranked list and renders it: it never computes a distance itself, so a
 * future iOS client inherits identical results with no server change.
 */
final class AedRepository
{
    /** ~5.5 km. */
    private const BOX_DEGREES = 0.05;

    /** ~111 km, used when nothing is close enough. */
    private const FALLBACK_BOX_DEGREES = 1.0;

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Nearest available AEDs, nearest first. Empty array when the
     * registry has nothing reachable — the caller must treat that as a
     * valid outcome, not an error (BR-03).
     *
     * @return list<array<string, mixed>>
     */
    public function nearest(float $lat, float $lng, int $limit = 3): array
    {
        $rows = $this->callNearest($lat, $lng, $limit, self::BOX_DEGREES);

        if ($rows === []) {
            $rows = $this->callNearest($lat, $lng, $limit, self::FALLBACK_BOX_DEGREES);
        }

        return $rows;
    }

    /**
     * Keyword or proximity search across non-maintenance AEDs.
     *
     * @return list<array<string, mixed>>
     */
    public function search(float $lat, float $lng, ?string $term = null, int $limit = 20): array
    {
        $limit = max(1, min(50, $limit));
        $box   = self::BOX_DEGREES;

        // Distinct placeholder names: PDO with native prepares rejects a
        // named parameter used twice in the same statement.
        $sql = 'SELECT aed_id, location_name, building_name, building_floor,
                       operational_status, latitude, longitude,
                       ROUND(6371 * 2 * ASIN(SQRT(
                         POW(SIN(RADIANS(:lat_a - latitude) / 2), 2) +
                         COS(RADIANS(:lat_b)) * COS(RADIANS(latitude)) *
                         POW(SIN(RADIANS(:lng_a - longitude) / 2), 2)
                       )), 3) AS distance_km
                FROM AED_LOCATION
                WHERE operational_status <> :maint
                  AND is_active = 1
                  AND latitude  BETWEEN :lat_min AND :lat_max
                  AND longitude BETWEEN :lng_min AND :lng_max';

        $params = [
            ':lat_a'   => $lat,
            ':lat_b'   => $lat,
            ':lng_a'   => $lng,
            ':maint'   => 'MAINT',
            ':lat_min' => $lat - $box,
            ':lat_max' => $lat + $box,
            ':lng_min' => $lng - $box,
            ':lng_max' => $lng + $box,
        ];

        if ($term !== null && trim($term) !== '') {
            $sql .= ' AND (location_name LIKE :term_a OR building_name LIKE :term_b)';
            $params[':term_a'] = '%' . trim($term) . '%';
            $params[':term_b'] = '%' . trim($term) . '%';
        }

        // Available first, then nearest. LIMIT is interpolated from a
        // bounded int because MySQL rejects a bound string in LIMIT.
        $sql .= " ORDER BY (operational_status = 'AVAILABLE') DESC, distance_km ASC LIMIT {$limit}";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public function find(int $aedId): array
    {
        $stmt = $this->db->prepare(
            'SELECT aed_id, hospital_id, location_name, building_name, building_floor,
                    latitude, longitude, operational_status, is_active, last_synced_at, updated_at
             FROM AED_LOCATION WHERE aed_id = :id'
        );
        $stmt->execute([':id' => $aedId]);

        return $stmt->fetchAll();
    }

    /**
     * Every AED, optionally scoped to one hospital, for the management
     * page. Ordered so that units needing attention surface first.
     *
     * @return list<array<string, mixed>>
     */
    public function all(?int $hospitalId = null): array
    {
        $sql = "SELECT a.aed_id, a.hospital_id, a.location_name, a.building_name, a.building_floor,
                       a.latitude, a.longitude, a.operational_status, a.is_active, a.source, a.updated_at,
                       h.hospital_name
                FROM AED_LOCATION a
                LEFT JOIN HOSPITAL h ON h.hospital_id = a.hospital_id
                WHERE 1 = 1";

        $params = [];

        if ($hospitalId !== null) {
            $sql .= ' AND (a.hospital_id = :hid OR a.hospital_id IS NULL)';
            $params[':hid'] = $hospitalId;
        }

        // Retired units sort to the bottom so they do not compete with the
        // units a responder can actually use.
        $sql .= " ORDER BY a.is_active DESC, FIELD(a.operational_status, 'MAINT', 'IN_USE', 'AVAILABLE'), a.location_name";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * Hospital-entered AED. source = MANUAL lets a later API sync skip it
     * rather than overwrite a hand-checked location.
     */
    public function create(
        int $adminUserId,
        ?int $hospitalId,
        string $locationName,
        ?string $buildingName,
        ?string $buildingFloor,
        float $latitude,
        float $longitude,
        string $status = 'AVAILABLE',
    ): int {
        $this->db->prepare(
            "INSERT INTO AED_LOCATION
               (hospital_id, managed_by_admin_id, source, location_name, building_name,
                building_floor, latitude, longitude, operational_status)
             VALUES (:hid, :admin, 'MANUAL', :name, :building, :floor, :lat, :lng, :status)"
        )->execute([
            ':hid'      => $hospitalId,
            ':admin'    => $adminUserId,
            ':name'     => $locationName,
            ':building' => $buildingName,
            ':floor'    => $buildingFloor,
            ':lat'      => $latitude,
            ':lng'      => $longitude,
            ':status'   => $status,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * Quick status-only change, used by the per-row control on the list.
     *
     * A full edit (coordinates, floor, name) goes through update() — UC_08
     * HAS_08_03 requires those fields to be editable, not just the status.
     */
    public function updateStatus(int $aedId, string $status): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE AED_LOCATION SET operational_status = :status WHERE aed_id = :id'
        );
        $stmt->execute([':status' => $status, ':id' => $aedId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Full edit of an AED station (UC_08 HAS_08_03).
     *
     * `source` is deliberately not rewritten: an admin correcting an
     * imported row leaves its provenance intact, so the next sync still
     * recognises it as upstream-owned. Coordinates are written as given —
     * the caller has already range-checked them (C-08).
     */
    public function update(
        int $aedId,
        string $locationName,
        ?string $buildingName,
        ?string $buildingFloor,
        float $latitude,
        float $longitude,
        string $status,
        ?int $hospitalId,
    ): void {
        $this->db->prepare(
            'UPDATE AED_LOCATION
                SET location_name = :name,
                    building_name = :building,
                    building_floor = :floor,
                    latitude = :lat,
                    longitude = :lng,
                    operational_status = :status,
                    hospital_id = :hid
              WHERE aed_id = :id'
        )->execute([
            ':name'     => $locationName,
            ':building' => $buildingName,
            ':floor'    => $buildingFloor,
            ':lat'      => $latitude,
            ':lng'      => $longitude,
            ':status'   => $status,
            ':hid'      => $hospitalId,
            ':id'       => $aedId,
        ]);
    }

    /**
     * Soft retire / restore.
     *
     * Deletion is not offered: EMERGENCY_ALERT.nearest_aed_id is an
     * ON DELETE SET NULL foreign key, so a hard delete would strip the AED
     * reference out of historical alerts, which UC_08 A1 forbids.
     */
    public function setActive(int $aedId, bool $active): void
    {
        $this->db->prepare(
            'UPDATE AED_LOCATION SET is_active = :active WHERE aed_id = :id'
        )->execute([':active' => $active ? 1 : 0, ':id' => $aedId]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function callNearest(float $lat, float $lng, int $limit, float $box): array
    {
        $limit = max(1, min(10, $limit));

        $stmt = $this->db->prepare('CALL sp_nearest_aed(:lat, :lng, :lim, :box)');
        $stmt->execute([
            ':lat' => $lat,
            ':lng' => $lng,
            ':lim' => $limit,
            ':box' => $box,
        ]);

        $rows = $stmt->fetchAll();

        // Required: without closeCursor() the next statement on this
        // connection fails with "unbuffered queries are active".
        $stmt->closeCursor();

        return $rows;
    }
}
