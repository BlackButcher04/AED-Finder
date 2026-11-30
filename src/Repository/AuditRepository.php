<?php

declare(strict_types=1);

namespace AEDFinder\Repository;

use PDO;

/**
 * Append-only audit trail.
 *
 * This class deliberately has no update or delete method. The database
 * refuses both anyway (db/grants.sql, plus triggers from schema.sql
 * section 11), but a class that cannot express the operation is a
 * stronger statement than a class that merely does not call it.
 */
final class AuditRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * @param string      $actionType  must match AUDIT_TRAIL.action_type
     * @param string|null $actorLabel  for events with no authenticated actor
     */
    public function log(
        string $actionType,
        ?int $actorUserId = null,
        ?string $actorLabel = null,
        ?string $table = null,
        ?int $recordId = null,
        ?string $details = null,
        ?string $ip = null,
    ): void {
        $this->db->prepare(
            'INSERT INTO AUDIT_TRAIL
               (actor_user_id, actor_label, action_type, target_table, target_record_id, action_details, ip_address)
             VALUES (:uid, :label, :action, :table, :rid, :details, :ip)'
        )->execute([
            ':uid'     => $actorUserId,
            ':label'   => $actorUserId === null ? ($actorLabel ?? 'anonymous') : $actorLabel,
            ':action'  => $actionType,
            ':table'   => $table,
            ':rid'     => $recordId,
            ':details' => $details,
            ':ip'      => $ip,
        ]);
    }

    /**
     * Failed logins for one identifier inside a window. Used as the
     * lockout counter, so the audit trail is load-bearing rather than
     * decorative: the same rows that prove an attack also stop it.
     */
    public function failedLoginsSince(string $actorLabel, int $minutes): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) AS total
             FROM AUDIT_TRAIL
             WHERE action_type = :action
               AND actor_label = :label
               AND logged_at >= UTC_TIMESTAMP() - INTERVAL ' . max(1, $minutes) . ' MINUTE'
        );
        $stmt->execute([':action' => 'AUTH_FAILED', ':label' => $actorLabel]);

        return (int) ($stmt->fetch()['total'] ?? 0);
    }

    /**
     * @param array{action?: string, actor?: int, since?: string} $filters
     * @return list<array<string, mixed>>
     */
    public function recent(array $filters = [], int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));

        $sql = 'SELECT a.audit_id, a.actor_user_id, a.actor_label, a.action_type,
                       a.target_table, a.target_record_id, a.action_details,
                       a.ip_address, a.logged_at, u.full_name AS actor_name
                FROM AUDIT_TRAIL a
                LEFT JOIN SYSTEM_USER u ON u.user_id = a.actor_user_id
                WHERE 1 = 1';

        $params = [];

        if (!empty($filters['action'])) {
            $sql .= ' AND a.action_type = :action';
            $params[':action'] = $filters['action'];
        }

        if (!empty($filters['actor'])) {
            $sql .= ' AND a.actor_user_id = :actor';
            $params[':actor'] = (int) $filters['actor'];
        }

        if (!empty($filters['since'])) {
            $sql .= ' AND a.logged_at >= :since';
            $params[':since'] = $filters['since'];
        }

        $sql .= " ORDER BY a.audit_id DESC LIMIT {$limit}";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /** @return list<string> distinct action types present in the trail */
    public function actionTypes(): array
    {
        return $this->db
            ->query('SELECT DISTINCT action_type FROM AUDIT_TRAIL ORDER BY action_type')
            ->fetchAll(PDO::FETCH_COLUMN);
    }
}
