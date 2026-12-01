<?php

declare(strict_types=1);

namespace AEDFinder\Repository;

use PDO;
use RuntimeException;

/**
 * The staff-side alert board and dispatch record (UC_06, UC_07).
 *
 * A STAFF user is scoped to their own hospital by hospital_id; an ADMIN
 * sees every hospital. The scoping is done in SQL, not by filtering rows
 * in PHP after fetching them, so a bug in a template cannot leak another
 * hospital's alerts.
 */
final class AlertRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function board(?int $hospitalId = null, ?string $status = null, int $limit = 100): array
    {
        $limit = max(1, min(200, $limit));

        $sql = 'SELECT * FROM v_alert_board WHERE 1 = 1';
        $params = [];

        if ($hospitalId !== null) {
            $sql .= ' AND hospital_id = :hid';
            $params[':hid'] = $hospitalId;
        }

        if ($status !== null && $status !== '') {
            $sql .= ' AND alert_status = :status';
            $params[':status'] = $status;
        }

        $sql .= " ORDER BY (alert_status = 'PENDING') DESC, checkin_time DESC LIMIT {$limit}";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function find(int $alertId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM v_alert_board WHERE alert_id = :id');
        $stmt->execute([':id' => $alertId]);

        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * A reporter's own alerts, newest first.
     *
     * Same ownership rule as GET /api/alerts/{id}: a reporter sees only what
     * they created. Guest reports carry reporter_user_id = NULL and are
     * therefore absent by construction rather than by a filter — the app says
     * so instead of showing an empty list.
     *
     * @return list<array<string, mixed>>
     */
    public function forReporter(int $userId, int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));

        // $limit is a bounded int interpolated into the statement: MySQL does
        // not accept a bound placeholder in LIMIT.
        $stmt = $this->db->prepare(
            "SELECT * FROM v_alert_board
              WHERE reporter_user_id = :uid
              ORDER BY checkin_time DESC, alert_id DESC
              LIMIT {$limit}"
        );
        $stmt->execute([':uid' => $userId]);

        return $stmt->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public function dispatches(int $alertId): array
    {
        $stmt = $this->db->prepare(
            'SELECT d.dispatch_id, d.ambulance_unit, d.dispatch_status, d.dispatch_time,
                    d.arrival_time, d.action_notes, d.handled_by_staff_id, u.full_name AS staff_name
             FROM DISPATCH_LOG d
             LEFT JOIN SYSTEM_USER u ON u.user_id = d.handled_by_staff_id
             WHERE d.alert_id = :id
             ORDER BY d.dispatch_time DESC, d.dispatch_id DESC'
        );
        $stmt->execute([':id' => $alertId]);

        return $stmt->fetchAll();
    }

    /**
     * Append a dispatch event and roll the alert's status forward.
     *
     * One transaction: a dispatch that silently failed to update the
     * board would leave the two screens disagreeing, which is exactly the
     * failure a demo cannot survive.
     */
    public function recordDispatch(
        int $alertId,
        string $unit,
        string $dispatchStatus,
        ?string $notes,
        ?int $staffId,
        ?string $arrivalTime,
        ?int $actorUserId,
    ): int {
        $allowed = ['DISPATCHED', 'EN_ROUTE', 'ARRIVED', 'CLOSED'];

        if (!in_array($dispatchStatus, $allowed, true)) {
            throw new RuntimeException('Unknown dispatch status: ' . $dispatchStatus);
        }

        $alertStatus = match ($dispatchStatus) {
            'CLOSED'               => 'CLOSED',
            'DISPATCHED', 'EN_ROUTE', 'ARRIVED' => 'ACTIVE',
            default                => 'ACTIVE',
        };

        $this->db->beginTransaction();

        try {
            $this->db->prepare(
                'INSERT INTO DISPATCH_LOG
                   (alert_id, handled_by_staff_id, ambulance_unit, dispatch_status, arrival_time, action_notes)
                 VALUES (:alert, :staff, :unit, :status, :arrival, :notes)'
            )->execute([
                ':alert'   => $alertId,
                ':staff'   => $staffId,
                ':unit'    => $unit,
                ':status'  => $dispatchStatus,
                ':arrival' => $arrivalTime,
                ':notes'   => $notes,
            ]);

            $dispatchId = (int) $this->db->lastInsertId();

            if ($alertStatus === 'CLOSED') {
                $this->db->prepare(
                    'UPDATE EMERGENCY_ALERT
                     SET alert_status = :status, closed_at = COALESCE(closed_at, UTC_TIMESTAMP())
                     WHERE alert_id = :id'
                )->execute([':status' => $alertStatus, ':id' => $alertId]);
            } else {
                $this->db->prepare(
                    'UPDATE EMERGENCY_ALERT SET alert_status = :status WHERE alert_id = :id'
                )->execute([':status' => $alertStatus, ':id' => $alertId]);
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }

        return $dispatchId;
    }

    /**
     * Board counters for the dashboard header.
     *
     * @return array{pending: int, active: int, closed: int, total: int}
     */
    public function counts(?int $hospitalId = null): array
    {
        $sql = "SELECT alert_status, COUNT(*) AS total FROM EMERGENCY_ALERT WHERE 1 = 1";
        $params = [];

        if ($hospitalId !== null) {
            $sql .= ' AND hospital_id = :hid';
            $params[':hid'] = $hospitalId;
        }

        $sql .= ' GROUP BY alert_status';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        $counts = ['pending' => 0, 'active' => 0, 'closed' => 0, 'total' => 0];

        foreach ($stmt->fetchAll() as $row) {
            $key = strtolower((string) $row['alert_status']);
            $counts[$key] = (int) $row['total'];
            $counts['total'] += (int) $row['total'];
        }

        return $counts;
    }
}
