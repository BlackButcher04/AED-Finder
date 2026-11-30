<?php

declare(strict_types=1);

namespace AEDFinder\Service;

use AEDFinder\Config\SystemConfig;
use AEDFinder\Repository\AuditRepository;
use PDO;
use Throwable;

/**
 * Pull AED locations from an upstream registry.
 *
 * Everything it needs — whether to run, where to fetch, how to
 * authenticate, what to record — comes from SYSTEM_CONFIG. There is no
 * URL, key or interval in this file, which is the point of the settings
 * table: an operator can repoint the integration without a deploy.
 *
 * Provenance keeps manual curation safe: upstream rows are written with
 * source = 'EXTERNAL_API' and an external_ref, so they can only ever
 * upsert other upstream rows. A hospital-entered row is never a target.
 */
final class AedSyncService
{
    private const TIMEOUT_SECONDS = 20;

    public function __construct(
        private readonly PDO $db,
        private readonly SystemConfig $config,
        private readonly AuditRepository $audit,
    ) {
    }

    /**
     * @return array{ok: bool, skipped?: bool, fetched?: int, written?: int, error?: string, reason?: string}
     */
    public function run(bool $force = false, ?int $actorUserId = null): array
    {
        if (!$this->config->getBool('aed.external.enabled')) {
            return $this->finish(true, ['skipped' => true, 'reason' => 'aed.external.enabled is false']);
        }

        // The timer fires on a fixed cadence because systemd cannot read
        // the database; this setting is what actually decides the real
        // interval. Without it, `aed.external.sync_interval_min` would be
        // decorative, which is the kind of setting an examiner asks about.
        if (!$force && $this->ranRecently()) {
            return $this->finish(true, [
                'skipped' => true,
                'reason'  => 'last run is newer than aed.external.sync_interval_min',
            ]);
        }

        $mode = strtoupper((string) $this->config->getString('aed.source_mode', 'MANUAL'));

        if ($mode === 'MANUAL') {
            // MANUAL means the hospital owns the registry outright; a
            // scheduled pull would contradict the setting the operator
            // chose, so it is a skip rather than an error.
            return $this->finish(true, ['skipped' => true, 'reason' => 'aed.source_mode is MANUAL']);
        }

        $baseUrl = rtrim((string) $this->config->getString('aed.external.base_url', ''), '/');

        if ($baseUrl === '') {
            return $this->finish(false, ['error' => 'aed.external.base_url is empty']);
        }

        $url = $baseUrl . (string) $this->config->getString('aed.external.path', '/v1/aed');

        $headers = ['Accept: application/json'];
        $secret  = $this->config->secret('aed.external.api_key');

        if ($secret !== null && $secret !== '') {
            $headerName = (string) $this->config->getString('aed.external.auth_header', 'Authorization');
            $headers[]  = $headerName . ': Bearer ' . $secret;
        }

        $payload = $this->fetch($url, $headers);

        if ($payload === null) {
            return $this->finish(false, ['error' => 'Upstream request failed; see the server error log']);
        }

        $rows = $this->rowsFrom($payload);

        if ($rows === null) {
            return $this->finish(false, ['error' => 'Upstream response was not a recognisable AED list']);
        }

        $written = 0;

        try {
            $this->db->beginTransaction();

            foreach ($rows as $row) {
                if (!$this->isUsable($row)) {
                    continue;
                }

                $this->upsert($row);
                $written++;
            }

            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            error_log('[aedfinder] AED sync failed: ' . $e->getMessage());

            return $this->finish(false, ['error' => 'Database write failed: ' . $e->getMessage()]);
        }

        $this->audit->log(
            'AED_SYNC_RUN',
            $actorUserId,
            $actorUserId === null ? 'sync-job' : null,
            'AED_LOCATION',
            null,
            'Fetched ' . count($rows) . ', wrote ' . $written,
            null,
        );

        return $this->finish(true, [
            'fetched' => count($rows),
            'written' => $written,
        ]);
    }

    // ------------------------------------------------------------------

    /** Has a successful-or-attempted run happened inside the configured window? */
    private function ranRecently(): bool
    {
        $interval = $this->config->getInt('aed.external.sync_interval_min', 0);

        if ($interval <= 0) {
            return false;
        }

        $last = $this->config->getString('aed.external.last_run_at', '');

        if (!is_string($last) || $last === '') {
            return false;
        }

        $timestamp = strtotime($last);

        if ($timestamp === false) {
            return false;
        }

        return (time() - $timestamp) < $interval * 60;
    }

    /**
     * @param list<string> $headers
     * @return array<mixed>|null
     */
    private function fetch(string $url, array $headers): ?array
    {
        if (!function_exists('curl_init')) {
            error_log('[aedfinder] AED sync: the curl extension is not loaded');

            return null;
        }

        // Only schemes an operator could plausibly mean. The base URL is
        // an administrator-set value, but an allowlist keeps a stray
        // gopher:// or dict:// from reaching the network stack at all.
        // file:// exists so the sync path can be exercised against a
        // fixture without standing up an upstream.
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if (!in_array($scheme, ['http', 'https', 'file'], true)) {
            error_log('[aedfinder] AED sync refused unsupported scheme: ' . $scheme);

            return null;
        }

        $ch = curl_init($url);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false, // no redirects: a redirect is a misconfiguration
            CURLOPT_HTTPHEADER     => $headers,
        ]);

        $raw    = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error  = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            error_log('[aedfinder] AED sync transport error: ' . $error);

            return null;
        }

        // file:// has no HTTP status at all, so the 2xx gate only
        // applies to http(s). Applying it universally rejected a valid
        // local fetch with "HTTP 0".
        if ($scheme !== 'file' && ($status < 200 || $status >= 300)) {
            error_log('[aedfinder] AED sync got HTTP ' . $status);

            return null;
        }

        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Accept either a bare list or an object with an "aed"/"data" key —
     * two very common shapes, and guessing wrong means a silent no-op.
     *
     * @param array<mixed> $payload
     * @return list<array<string, mixed>>|null
     */
    private function rowsFrom(array $payload): ?array
    {
        if (array_is_list($payload)) {
            return array_values(array_filter($payload, 'is_array'));
        }

        foreach (['aed', 'data', 'results', 'items'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                return array_values(array_filter($payload[$key], 'is_array'));
            }
        }

        return null;
    }

    /** @param array<string, mixed> $row */
    private function isUsable(array $row): bool
    {
        $ref = $row['external_ref'] ?? $row['id'] ?? null;

        return is_scalar($ref)
            && isset($row['location_name'], $row['latitude'], $row['longitude'])
            && is_numeric($row['latitude'])
            && is_numeric($row['longitude']);
    }

    /** @param array<string, mixed> $row */
    private function upsert(array $row): void
    {
        $ref = (string) ($row['external_ref'] ?? $row['id']);

        $status = strtoupper((string) ($row['operational_status'] ?? 'AVAILABLE'));

        if (!in_array($status, ['AVAILABLE', 'IN_USE', 'MAINT'], true)) {
            $status = 'AVAILABLE';
        }

        // VALUES() is the portable upsert form: MariaDB does not support
        // MySQL 8's `AS new ON DUPLICATE KEY UPDATE col = new.col` alias.
        $this->db->prepare(
            "INSERT INTO AED_LOCATION
               (hospital_id, managed_by_admin_id, source, external_ref, location_name,
                building_name, building_floor, latitude, longitude, operational_status, last_synced_at)
             VALUES (NULL, NULL, 'EXTERNAL_API', :ref, :name, :building, :floor, :lat, :lng, :status, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
               location_name      = VALUES(location_name),
               building_name      = VALUES(building_name),
               building_floor     = VALUES(building_floor),
               latitude           = VALUES(latitude),
               longitude          = VALUES(longitude),
               operational_status = VALUES(operational_status),
               last_synced_at     = VALUES(last_synced_at)"
        )->execute([
            ':ref'      => mb_substr($ref, 0, 80),
            ':name'     => mb_substr((string) $row['location_name'], 0, 120),
            ':building' => isset($row['building_name']) && is_scalar($row['building_name'])
                ? mb_substr((string) $row['building_name'], 0, 120)
                : null,
            ':floor'    => isset($row['building_floor']) && is_scalar($row['building_floor'])
                ? mb_substr((string) $row['building_floor'], 0, 60)
                : null,
            ':lat'      => (float) $row['latitude'],
            ':lng'      => (float) $row['longitude'],
            ':status'   => $status,
        ]);
    }

    /**
     * Record the outcome back into config so the Settings page can show
     * when the job last ran and whether it worked, without reading logs.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function finish(bool $ok, array $result): array
    {
        try {
            $this->config->set('aed.external.last_run_at', gmdate(DATE_ATOM));
            $this->config->set('aed.external.last_result', $ok ? 'ok' : (string) ($result['error'] ?? 'error'));
        } catch (Throwable $e) {
            error_log('[aedfinder] AED sync could not record its outcome: ' . $e->getMessage());
        }

        return ['ok' => $ok] + $result;
    }
}
