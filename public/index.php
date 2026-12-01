<?php

declare(strict_types=1);

/**
 * Single front controller. Apache sends every /api/* and /portal/*
 * request here; there are no per-endpoint PHP files, so authorisation and
 * error handling cannot be forgotten on a new route.
 */

use AEDFinder\Auth\TokenService;
use AEDFinder\Config\SystemConfig;
use AEDFinder\Http\Request;
use AEDFinder\Http\Response;
use AEDFinder\Portal\Auth as PortalAuth;
use AEDFinder\Portal\Authorize;
use AEDFinder\Portal\Router as PortalRouter;
use AEDFinder\Portal\Session;
use AEDFinder\Portal\View;
use AEDFinder\Repository\AedRepository;
use AEDFinder\Repository\AlertRepository;
use AEDFinder\Repository\AuditRepository;
use AEDFinder\Repository\ProfileRepository;
use AEDFinder\Repository\UserRepository;
use AEDFinder\Service\AlertService;
use AEDFinder\Service\AuthService;
use AEDFinder\Service\ProfileService;
use AEDFinder\Support\Clock;
use AEDFinder\Support\Database;
use AEDFinder\Support\ValidationException;

require __DIR__ . '/../src/bootstrap.php';

try {
    $request = Request::fromGlobals();
} catch (JsonException) {
    Response::error('MALFORMED_JSON', 'Request body must be a JSON object.', 400);
}

$path = $request->path();

// ---------------------------------------------------------------------
// There is no page at the root. Sending visitors to the portal beats
// showing them a JSON 404 — and a QR code usually encodes the bare host,
// so this is the route most people meet first.
// ---------------------------------------------------------------------
if ($path === '/') {
    header('Location: ' . app_base_path() . '/portal/login', true, 302);
    exit;
}

// ---------------------------------------------------------------------
// The portal is HTML; the API is JSON. They share repositories and the
// audit trail, but never the response envelope.
// ---------------------------------------------------------------------
if (str_starts_with($path, '/portal')) {
    runPortal($request);
    exit;
}

$route = $request->method() . ' ' . $path;

try {
    $db     = Database::connect();
    $config = new SystemConfig(
        $db,
        getenv('AED_CONFIG_KEY_FILE') ?: '/etc/aedfinder/config.key'
    );
    $tokens = new TokenService($db, $config->getInt('api.token_ttl_min', 480));

    // -----------------------------------------------------------------
    // Client bootstrap: public settings only. The key file is not touched
    // because nothing here decrypts a SECRET.
    // -----------------------------------------------------------------
    if ($route === 'GET /api/bootstrap') {
        Response::json([
            'config' => $config->publicConfig(),
            'server_time' => gmdate('c'),
        ]);
    }

    // -----------------------------------------------------------------
    // UC_11 Authenticate_User — the half of the use case the portal does
    // not cover: the app has no browser session, so it trades email and
    // password for a bearer token.
    // -----------------------------------------------------------------
    if ($route === 'POST /api/auth/register') {
        $service = new AuthService(new UserRepository($db), new AuditRepository($db), $tokens);

        Response::json($service->register($request->body(), $request->ip()), 201);
    }

    if ($route === 'POST /api/auth/login') {
        $service = new AuthService(new UserRepository($db), new AuditRepository($db), $tokens);

        Response::json($service->login($request->body(), $request->ip()));
    }

    if ($route === 'POST /api/auth/logout') {
        $token = $request->bearerToken();

        if ($token === null) {
            Response::error('UNAUTHORIZED', 'A bearer token is required to sign out.', 401);
        }

        $tokens->revoke($token);

        Response::json(['revoked' => true]);
    }

    // -----------------------------------------------------------------
    // UC_03 Get_nearby_AED_Location — proximity without creating an alert
    // -----------------------------------------------------------------
    if ($route === 'GET /api/aed/nearest') {
        $lat = $request->query('lat');
        $lng = $request->query('lng');

        if ($lat === null || $lng === null || !is_numeric($lat) || !is_numeric($lng)) {
            throw new ValidationException(
                'INVALID_COORDINATE',
                'lat and lng query parameters are required and must be numeric.'
            );
        }

        $limit   = (int) ($request->query('limit') ?? 3);
        $results = (new AedRepository($db))->nearest((float) $lat, (float) $lng, $limit);

        Response::json([
            'count' => count($results),
            'aed'   => $results,
        ]);
    }

    // -----------------------------------------------------------------
    // UC_01 Search_AED
    // -----------------------------------------------------------------
    if ($route === 'GET /api/aed/search') {
        $lat = $request->query('lat');
        $lng = $request->query('lng');

        if ($lat === null || $lng === null || !is_numeric($lat) || !is_numeric($lng)) {
            throw new ValidationException(
                'INVALID_COORDINATE',
                'lat and lng query parameters are required and must be numeric.'
            );
        }

        $results = (new AedRepository($db))->search((float) $lat, (float) $lng, $request->query('q'), 20);

        Response::json([
            'count' => count($results),
            'aed'   => $results,
        ]);
    }

    // -----------------------------------------------------------------
    // UC_02 Trigger_Alert / UC_10 Send_Coordinates
    // Authentication is optional: a guest bystander may report with only a
    // phone number. Requiring registration before an SOS is bad design.
    // -----------------------------------------------------------------
    if ($route === 'POST /api/alerts') {
        $user = $tokens->authenticate($request->bearerToken());

        $service = new AlertService($db, new AedRepository($db), $config);

        Response::json($service->create($request->body(), $user, $request->ip()), 201);
    }

    // -----------------------------------------------------------------
    // UC_04 Display_Information — the list half. A reporter's own alerts,
    // newest first. Ownership matches the single-alert route below: you see
    // only what you created, and guests cannot appear here at all.
    // -----------------------------------------------------------------
    if ($route === 'GET /api/alerts') {
        $user = $tokens->authenticate($request->bearerToken());

        if ($user === null) {
            Response::error('UNAUTHORIZED', 'A bearer token is required.', 401);
        }

        $limit  = (int) ($request->query('limit') ?? 50);
        $alerts = (new AlertRepository($db))->forReporter((int) $user['user_id'], $limit);

        Response::json([
            'count'  => count($alerts),
            'alerts' => $alerts,
        ]);
    }

    // -----------------------------------------------------------------
    // UC_11 profile — the signed-in user's own emergency information.
    // Email, role and account status are absent on purpose: changing those
    // is an administrative action, not a profile edit.
    // -----------------------------------------------------------------
    if ($route === 'GET /api/profile') {
        $user = $tokens->authenticate($request->bearerToken());

        if ($user === null) {
            Response::error('UNAUTHORIZED', 'A bearer token is required.', 401);
        }

        $service = new ProfileService(new ProfileRepository($db), new AuditRepository($db));

        Response::json($service->read((int) $user['user_id']));
    }

    // POST is accepted as an alias for PATCH: java.net.HttpURLConnection
    // refuses PATCH on the desktop JVM, and the app should not depend on
    // Android's implementation being more permissive than the platform spec.
    if ($route === 'PATCH /api/profile' || $route === 'POST /api/profile') {
        $user = $tokens->authenticate($request->bearerToken());

        if ($user === null) {
            Response::error('UNAUTHORIZED', 'A bearer token is required.', 401);
        }

        $service = new ProfileService(new ProfileRepository($db), new AuditRepository($db));

        Response::json($service->update((int) $user['user_id'], $request->body(), $request->ip()));
    }

    // -----------------------------------------------------------------
    // UC_04 Display_Information — poll an alert's status and dispatch state
    // -----------------------------------------------------------------
    if (preg_match('#^GET /api/alerts/(\d+)$#', $route, $matches) === 1) {
        $user = $tokens->authenticate($request->bearerToken());

        if ($user === null) {
            Response::error('UNAUTHORIZED', 'A bearer token is required.', 401);
        }

        $alertId = (int) $matches[1];

        $stmt = $db->prepare('SELECT * FROM v_alert_board WHERE alert_id = :id');
        $stmt->execute([':id' => $alertId]);
        $alert = $stmt->fetch();

        if ($alert === false) {
            Response::error('NOT_FOUND', 'Alert not found.', 404);
        }

        $isOwner = (int) ($alert['reporter_user_id'] ?? 0) === (int) $user['user_id'];
        $isStaff = in_array($user['user_role'], ['STAFF', 'ADMIN'], true);

        if (!$isOwner && !$isStaff) {
            recordDenial($db, $user, $request->ip(), 'Requested alert ' . $alertId . ' belonging to another reporter');

            Response::error('FORBIDDEN', 'You may only view your own alerts.', 403);
        }

        Response::json(['alert' => $alert]);
    }

    Response::error('NOT_FOUND', 'No route for ' . $route . '.', 404);
} catch (ValidationException $e) {
    Response::error($e->errorCode(), $e->getMessage(), $e->status());
} catch (Throwable $e) {
    error_log('[aedfinder] ' . $e::class . ': ' . $e->getMessage());

    Response::error('SERVER_ERROR', 'The request could not be completed.', 500);
}

/**
 * Authorisation failures are events worth keeping: an examiner cannot see
 * a 403 that leaves no trace, and brute-force attempts look identical to
 * broken links without it.
 *
 * @param array<string, mixed> $user
 */
function recordDenial(PDO $db, array $user, string $ip, string $detail): void
{
    try {
        $db->prepare(
            'INSERT INTO AUDIT_TRAIL
               (actor_user_id, action_type, target_table, target_record_id, action_details, ip_address)
             VALUES (:uid, :action, :table, :rid, :details, :ip)'
        )->execute([
            ':uid'     => $user['user_id'],
            ':action'  => 'ACCESS_DENIED',
            ':table'   => 'EMERGENCY_ALERT',
            ':rid'     => null,
            ':details' => $detail,
            ':ip'      => $ip,
        ]);
    } catch (Throwable $e) {
        error_log('[aedfinder] could not record access denial: ' . $e->getMessage());
    }
}

/**
 * Application base path, used for every generated URL.
 *
 * Apache rewrites to /index.php, so SCRIPT_NAME ends in .php and its
 * directory is the app root ('/index.php' -> '', '/aedfinder/index.php'
 * -> '/aedfinder'). PHP's built-in server reports the *request* path
 * there instead ('/portal/login'), which is not a script and must be
 * ignored.
 */
function app_base_path(): string
{
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));

    if (!str_ends_with($script, '.php')) {
        return '';
    }

    // dirname() returns a backslash on Windows ('\'), so normalise before
    // trimming — otherwise the base becomes '\' and URLs turn into /\/path.
    $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');

    return ($dir === '.' || $dir === '/') ? '' : $dir;
}

/**
 * Portal bootstrap.
 *
 * Wrapped so that a fatal error still produces a page a human can read,
 * rather than a blank 500 in front of an examiner.
 */
function runPortal(Request $request): void
{
    try {
        $db     = Database::connect();
        $config = new SystemConfig(
            $db,
            getenv('AED_CONFIG_KEY_FILE') ?: '/etc/aedfinder/config.key'
        );

        Clock::setTimezone($config->getString('app.timezone', 'UTC'));

        Session::start(($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off');

        View::setBase(app_base_path());

        $audit  = new AuditRepository($db);
        $users  = new UserRepository($db);
        $tokens = new TokenService($db, $config->getInt('api.token_ttl_min', 480));

        $router = new PortalRouter(
            $db,
            $config,
            $audit,
            $users,
            new AlertRepository($db),
            new AedRepository($db),
            new Authorize($audit, $request->ip()),
            new PortalAuth($db, $users, $audit),
            $request->ip(),
            $tokens,
        );

        $router->handle($request);
    } catch (Throwable $e) {
        error_log('[aedfinder] portal bootstrap: ' . $e::class . ': ' . $e->getMessage());

        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=utf-8');
        }

        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<title>Portal unavailable</title></head><body style="font-family:system-ui;padding:40px">'
            . '<h1>Portal unavailable</h1>'
            . '<p>The portal could not start. The error has been logged to the server error log.</p>'
            . '</body></html>';
    }

    exit;
}
