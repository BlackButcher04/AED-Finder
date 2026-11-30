<?php

declare(strict_types=1);

/**
 * End-to-end smoke test against a running instance.
 *
 *   php tools/smoke-test.php [base-url]
 *
 * Default base: http://127.0.0.1:8080
 *
 * Exercises both surfaces — the JSON API and the HTML portal — so a
 * change that breaks the SOS path cannot pass because the pages still
 * render, and vice versa. It mutates data (creates alerts and users,
 * records a dispatch), so point it at the development database.
 *
 * Exits 0 when every check passes, 1 otherwise.
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8080', '/');

$staffPassword = getenv('AED_SMOKE_STAFF_PW') ?: 'Staff#2026';
$adminPassword = getenv('AED_SMOKE_ADMIN_PW') ?: 'Admin#2026';

$pass = 0;
$fail = 0;
$failures = [];

/**
 * @param bool   $ok
 * @param string $label
 * @param string $detail
 */
function check(bool $ok, string $label, string $detail = ''): void
{
    global $pass, $fail, $failures;

    if ($ok) {
        $pass++;
        printf("  PASS  %s\n", $label);

        return;
    }

    $fail++;
    $failures[] = $label . ($detail !== '' ? ' — ' . $detail : '');
    printf("  FAIL  %s%s\n", $label, $detail !== '' ? ' — ' . $detail : '');
}

function section(string $title): void
{
    printf("\n%s\n%s\n", $title, str_repeat('-', strlen($title)));
}

/**
 * @param list<string> $headers
 * @return array{status: int, body: string, headers: string, json: mixed}
 */
function request(
    string $method,
    string $url,
    ?string $body = null,
    array $headers = [],
    ?string $cookieJar = null,
    bool $follow = false,
): array {
    $ch = curl_init($url);

    $headerLines = $headers;
    $responseHeaders = [];

    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => false,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => $headerLines,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
            $responseHeaders[] = trim($line);

            return strlen($line);
        },
    ]);

    if ($cookieJar !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieJar);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieJar);
    }

    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }

    $raw = curl_exec($ch);

    if ($raw === false) {
        $error = curl_error($ch);
        curl_close($ch);

        return ['status' => 0, 'body' => 'CURL ERROR: ' . $error, 'headers' => '', 'json' => null];
    }

    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return [
        'status'  => $status,
        'body'    => (string) $raw,
        'headers' => implode("\n", $responseHeaders),
        'json'    => json_decode((string) $raw, true),
    ];
}

function jsonBody(array $payload): string
{
    return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

/** Pull the CSRF token out of a rendered form. */
function csrfFrom(string $html): string
{
    if (preg_match('/name="_csrf" value="([a-f0-9]+)"/', $html, $m) === 1) {
        return $m[1];
    }

    return '';
}

printf("AEDFinder smoke test against %s\n", $base);

// ---------------------------------------------------------------------
section('API — bootstrap and proximity');

$r = request('GET', $base . '/api/bootstrap');
check($r['status'] === 200, 'GET /api/bootstrap returns 200', 'got ' . $r['status']);
check(isset($r['json']['config']['app.name']), 'bootstrap exposes app.name');
check(!isset($r['json']['config']['aed.external.api_key']), 'bootstrap leaks no SECRET key');

$r = request('GET', $base . '/api/aed/search?lat=6.4631&lng=100.5064');
check($r['status'] === 200 && ($r['json']['count'] ?? 0) > 0, 'GET /api/aed/search finds AEDs');

$r = request('GET', $base . '/api/aed/search');
check($r['status'] === 422, 'GET /api/aed/search without coordinates is rejected', 'got ' . $r['status']);

$r = request('GET', $base . '/api/aed/nearest?lat=6.4631&lng=100.5064&limit=2');
check($r['status'] === 200 && count($r['json']['aed'] ?? []) === 2, 'GET /api/aed/nearest honours limit');

// ---------------------------------------------------------------------
section('API — SOS path');

$r = request('POST', $base . '/api/alerts', jsonBody([
    'latitude'       => 6.4631,
    'longitude'      => 100.5064,
    'accuracy_m'     => 12,
    'incident_type'  => 'CARDIAC_ARREST',
    'reporter_phone' => '+60123450001',
]), ['Content-Type: application/json']);

check($r['status'] === 201, 'guest SOS is accepted with 201', 'got ' . $r['status']);
check(isset($r['json']['alert_id']), 'SOS response carries an alert_id');
check(($r['json']['nearest_aed']['aed_id'] ?? null) !== null, 'SOS resolves a nearest AED');

$guestAlertId = (int) ($r['json']['alert_id'] ?? 0);

$r = request('POST', $base . '/api/alerts', jsonBody([
    'latitude'  => 6.4631,
    'longitude' => 100.5064,
]), ['Content-Type: application/json']);
check($r['status'] === 422 && ($r['json']['error']['code'] ?? '') === 'REPORTER_REQUIRED',
    'SOS without reporter is rejected');

$r = request('POST', $base . '/api/alerts', jsonBody([
    'latitude'  => 0,
    'longitude' => 0,
    'reporter_phone' => '+60123450002',
]), ['Content-Type: application/json']);
check($r['status'] === 422, 'SOS from (0,0) is rejected as a failed fix');

// ---------------------------------------------------------------------
section('API — authentication and ownership');

$email = 'smoke' . bin2hex(random_bytes(4)) . '@example.test';

$r = request('POST', $base . '/api/auth/register', jsonBody([
    'full_name'    => 'Smoke Tester',
    'email'        => $email,
    'phone_number' => '+6012345' . random_int(1000, 9999),
    'password'     => 'SmokeTest#2026',
]), ['Content-Type: application/json']);

check($r['status'] === 201, 'POST /api/auth/register returns 201', 'got ' . $r['status']);
$registeredToken = (string) ($r['json']['token'] ?? '');
check($registeredToken !== '', 'registration returns a bearer token');

$r = request('POST', $base . '/api/auth/register', jsonBody([
    'full_name'    => 'Smoke Tester',
    'email'        => $email,
    'phone_number' => '+6012345' . random_int(1000, 9999),
    'password'     => 'SmokeTest#2026',
]), ['Content-Type: application/json']);
check($r['status'] === 409, 'duplicate registration returns 409', 'got ' . $r['status']);

$r = request('POST', $base . '/api/auth/register', jsonBody([
    'full_name'    => 'Weak',
    'email'        => 'weak' . bin2hex(random_bytes(3)) . '@example.test',
    'phone_number' => '+6012345' . random_int(1000, 9999),
    'password'     => 'short',
]), ['Content-Type: application/json']);
check($r['status'] === 422, 'weak password is rejected', 'got ' . $r['status']);

$r = request('POST', $base . '/api/auth/login', jsonBody([
    'email'    => $email,
    'password' => 'SmokeTest#2026',
]), ['Content-Type: application/json']);
check($r['status'] === 200 && ($r['json']['token'] ?? '') !== '', 'login returns a token');
$loginToken = (string) ($r['json']['token'] ?? '');

$r = request('POST', $base . '/api/auth/login', jsonBody([
    'email'    => $email,
    'password' => 'wrong-password',
]), ['Content-Type: application/json']);
check($r['status'] === 401, 'wrong password returns 401', 'got ' . $r['status']);

$r = request('GET', $base . '/api/alerts/' . $guestAlertId);
check($r['status'] === 401, 'alert polling without a token returns 401', 'got ' . $r['status']);

$r = request('GET', $base . '/api/alerts/' . $guestAlertId, null, ['Authorization: Bearer ' . $loginToken]);
check($r['status'] === 403, 'a guest bystander\'s alert is not readable by an unrelated user', 'got ' . $r['status']);

$r = request('POST', $base . '/api/alerts', jsonBody([
    'latitude'       => 6.4652,
    'longitude'      => 100.5081,
    'incident_type'  => 'UNRESPONSIVE',
    'accuracy_m'     => 20,
]), ['Content-Type: application/json', 'Authorization: Bearer ' . $loginToken]);
check($r['status'] === 201, 'authenticated SOS needs no phone number', 'got ' . $r['status']);
$ownAlertId = (int) ($r['json']['alert_id'] ?? 0);

$r = request('GET', $base . '/api/alerts/' . $ownAlertId, null, ['Authorization: Bearer ' . $loginToken]);
check($r['status'] === 200, 'a reporter can read their own alert', 'got ' . $r['status']);

$r = request('POST', $base . '/api/auth/logout', null, ['Authorization: Bearer ' . $loginToken]);
check($r['status'] === 200, 'logout returns 200', 'got ' . $r['status']);

$r = request('GET', $base . '/api/alerts/' . $ownAlertId, null, ['Authorization: Bearer ' . $loginToken]);
check($r['status'] === 401, 'a revoked token no longer authenticates', 'got ' . $r['status']);

// ---------------------------------------------------------------------
section('Portal — session, roles and CSRF');

$staffJar = tempnam(sys_get_temp_dir(), 'aedstaff');
$adminJar = tempnam(sys_get_temp_dir(), 'aedadmin');

$r = request('GET', $base . '/portal/login');
check($r['status'] === 200 && str_contains($r['body'], 'Sign in'), 'login page renders');

$r = request('GET', $base . '/portal/alerts');
check(in_array($r['status'], [302, 200], true), 'unauthenticated board access does not 500', 'got ' . $r['status']);
$redirected = str_contains($r['headers'], '/portal/login') || str_contains($r['body'], 'Sign in');
check($redirected, 'unauthenticated board access goes to login');

// Staff session
$loginPage = request('GET', $base . '/portal/login', null, [], $staffJar);
$r = request('POST', $base . '/portal/login', http_build_query([
    'email'    => 'staff@aedfinder.local',
    'password' => $staffPassword,
    '_csrf'    => csrfFrom($loginPage['body']),
]), ['Content-Type: application/x-www-form-urlencoded'], $staffJar);

check($r['status'] === 302, 'staff login redirects to the board',
    'got ' . $r['status'] . ' (a 200 means the form was re-rendered with an error)');

$r = request('GET', $base . '/portal/alerts', null, [], $staffJar);
check($r['status'] === 200 && str_contains($r['body'], 'Alert board'), 'staff sees the board');

$staffSeesOtherHospital = str_contains($r['body'], 'ALT-5');
check(!$staffSeesOtherHospital, 'staff does not see another hospital\'s alert');

$r = request('GET', $base . '/portal/audit', null, [], $staffJar);
check($r['status'] === 403, 'staff is refused the audit trail', 'got ' . $r['status']);

$r = request('GET', $base . '/portal/settings', null, [], $staffJar);
check($r['status'] === 403, 'staff is refused settings', 'got ' . $r['status']);

$r = request('GET', $base . '/portal/aed/new', null, [], $staffJar);
check($r['status'] === 403, 'staff is refused AED creation', 'got ' . $r['status']);

$r = request('GET', $base . '/portal/aed/1/edit', null, [], $staffJar);
check($r['status'] === 403, 'staff is refused the AED edit form', 'got ' . $r['status']);

$r = request('GET', $base . '/portal/users', null, [], $staffJar);
check($r['status'] === 403, 'staff is refused user management', 'got ' . $r['status']);

// Admin session
$loginPage = request('GET', $base . '/portal/login', null, [], $adminJar);
$r = request('POST', $base . '/portal/login', http_build_query([
    'email'    => 'admin@aedfinder.local',
    'password' => $adminPassword,
    '_csrf'    => csrfFrom($loginPage['body']),
]), ['Content-Type: application/x-www-form-urlencoded'], $adminJar);

check($r['status'] === 302, 'admin login redirects to the board', 'got ' . $r['status'] . ' - a 200 here means the login form was re-rendered with an error');

$r = request('GET', $base . '/portal/audit', null, [], $adminJar);
check($r['status'] === 200 && str_contains($r['body'], 'Audit trail'), 'admin sees the audit trail');

$r = request('GET', $base . '/portal/settings', null, [], $adminJar);
check($r['status'] === 200 && str_contains($r['body'], 'System settings'), 'admin sees settings');

$r = request('GET', $base . '/portal/aed/new', null, [], $adminJar);
check($r['status'] === 200 && str_contains($r['body'], 'Add an AED'), 'admin can open the create-AED page');

$r = request('GET', $base . '/portal/aed/1/edit', null, [], $adminJar);
check($r['status'] === 200 && str_contains($r['body'], 'Edit'), 'admin can open the AED edit form');

$r = request('GET', $base . '/portal/users', null, [], $adminJar);
check($r['status'] === 200 && str_contains($r['body'], 'Users'), 'admin can open user management');

$r = request('GET', $base . '/portal/users/new', null, [], $adminJar);
check($r['status'] === 200 && str_contains($r['body'], 'Add a user'), 'admin can open the add-user form');

// CSRF: an admin POST without a token must be refused.
$r = request('POST', $base . '/portal/settings', http_build_query([
    'cfg_keys[0]'   => 'app.version',
    'cfg_fields[0]' => '9.9.9',
]), ['Content-Type: application/x-www-form-urlencoded'], $adminJar);
check($r['status'] === 403, 'settings POST without a CSRF token is refused', 'got ' . $r['status']);

// Dispatch on a pending alert
$board = request('GET', $base . '/portal/alerts?status=PENDING', null, [], $adminJar);
$pendingId = 0;

if (preg_match('#/portal/alerts/(\d+)#', $board['body'], $m) === 1) {
    $pendingId = (int) $m[1];
}

if ($pendingId > 0) {
    $page = request('GET', $base . '/portal/alerts/' . $pendingId, null, [], $adminJar);
    $r = request('POST', $base . '/portal/alerts/' . $pendingId . '/dispatch', http_build_query([
        'ambulance_unit'  => 'SMOKE-1',
        'dispatch_status' => 'DISPATCHED',
        'action_notes'    => 'smoke test',
        '_csrf'           => csrfFrom($page['body']),
    ]), ['Content-Type: application/x-www-form-urlencoded'], $adminJar);

    check(in_array($r['status'], [302, 200], true) && $r['status'] !== 500,
        'dispatch is recorded without a server error', 'got ' . $r['status']);
} else {
    check(false, 'a pending alert exists to dispatch against');
}

// ---------------------------------------------------------------------

@unlink($staffJar);
@unlink($adminJar);

printf("\n%d passed, %d failed\n", $pass, $fail);

if ($fail > 0) {
    echo "\nFailures:\n";

    foreach ($failures as $failure) {
        echo '  - ' . $failure . "\n";
    }

    exit(1);
}

echo "All checks passed.\n";
exit(0);
