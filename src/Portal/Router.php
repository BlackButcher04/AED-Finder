<?php

declare(strict_types=1);

namespace AEDFinder\Portal;

use AEDFinder\Auth\TokenService;
use AEDFinder\Config\SystemConfig;
use AEDFinder\Http\Request;
use AEDFinder\Repository\AedRepository;
use AEDFinder\Repository\AlertRepository;
use AEDFinder\Repository\AuditRepository;
use AEDFinder\Repository\UserRepository;
use AEDFinder\Support\Clock;
use PDO;
use Throwable;

/**
 * The web portal: UC_06 View_Alert, UC_07 Manage_Dispatch_Log,
 * UC_08 Manage_Location, UC_09 View_Audit_Trail, plus the Settings page
 * that edits SYSTEM_CONFIG and the login that UC_11 shares with the app.
 *
 * Routing, authorisation and CSRF all pass through this one method, so
 * no page can be added without meeting all three.
 */
final class Router
{
    /** Board cap. A notice is rendered when the result fills it. */
    private const BOARD_LIMIT = 100;

    /** Audit page cap, likewise disclosed when reached. */
    private const AUDIT_LIMIT = 200;

    public function __construct(
        private readonly PDO $db,
        private readonly SystemConfig $config,
        private readonly AuditRepository $audit,
        private readonly UserRepository $users,
        private readonly AlertRepository $alerts,
        private readonly AedRepository $aeds,
        private readonly Authorize $authorize,
        private readonly Auth $auth,
        private readonly string $ip,
        private readonly ?TokenService $tokens = null,
    ) {
    }

    public function handle(Request $request): never
    {
        try {
            $this->dispatch($request);
        } catch (HttpError $e) {
            if ($e->redirectTo !== null) {
                header('Location: ' . $e->redirectTo, true, 302);
                exit;
            }

            $this->renderError($e->status, $e->getMessage());
        } catch (Throwable $e) {
            error_log('[aedfinder] portal ' . $e::class . ': ' . $e->getMessage());

            $this->renderError(500, 'Something went wrong. The error has been logged.');
        }

        // dispatch() always exits; reaching here means no route matched.
        $this->renderError(404, 'Page not found.');
    }

    private function dispatch(Request $request): never
    {
        $method = $request->method();
        $path   = $request->path();

        if ($path === '/' || $path === '') {
            throw HttpError::redirect(View::url('/portal/alerts'));
        }

        // -----------------------------------------------------------------
        // Login â€” the only page reachable without a session.
        // -----------------------------------------------------------------
        if ($path === '/portal/login') {
            if ($method === 'GET') {
                if (Session::user() !== null) {
                    throw HttpError::redirect(View::url('/portal/alerts'));
                }

                $this->renderLogin(null, '');
            }

            if ($method === 'POST') {
                $this->assertCsrf($request);

                $result = $this->auth->attempt(
                    (string) $request->input('email', ''),
                    (string) $request->input('password', ''),
                    $this->ip,
                    $this->config->getInt('security.max_login_attempts', 5),
                );

                if ($result['ok'] !== true) {
                    $this->renderLogin($result['error'] ?? 'Login failed.', (string) $request->input('email', ''));
                }

                Session::login($result['user']);
                Session::flash('success', 'Signed in as ' . $result['user']['full_name'] . '.');
                throw HttpError::redirect(View::url('/portal/alerts'));
            }

            throw HttpError::notFound();
        }

        if ($path === '/portal/logout') {
            if ($method !== 'POST') {
                throw HttpError::notFound();
            }

            $this->assertCsrf($request);
            Session::logout();
            throw HttpError::redirect(View::url('/portal/login'));
        }

        // -----------------------------------------------------------------
        // Everything below requires a live session.
        // -----------------------------------------------------------------
        $this->authorize->requireLogin();

        if (!Session::enforceIdleTimeout($this->config->getInt('security.session_ttl_min', 30))) {
            Session::flash('error', 'Your session expired. Please sign in again.');
            throw HttpError::redirect(View::url('/portal/login'));
        }

        // ---- UC_06 View_Alert: the live board ----------------------------
        if ($path === '/portal' || $path === '/portal/alerts') {
            $this->assertMethod($method, 'GET');

            $this->renderBoard($request);
        }

        if (preg_match('#^/portal/alerts/(\d+)$#', $path, $m) === 1) {
            $this->assertMethod($method, 'GET');

            $this->renderAlert($request, (int) $m[1]);
        }

        // ---- UC_07 Manage_Dispatch_Log -----------------------------------
        if (preg_match('#^/portal/alerts/(\d+)/dispatch$#', $path, $m) === 1) {
            $this->assertMethod($method, 'POST');

            $this->recordDispatch($request, (int) $m[1]);
        }

        // ---- UC_08 Manage_Location ---------------------------------------
        if ($path === '/portal/aed') {
            $this->assertMethod($method, 'GET');

            $this->renderAedList($request);
        }

        // Creating an AED is its own page: a ten-field form stacked under
        // the registry table made both harder to use.
        if ($path === '/portal/aed/new') {
            $this->assertMethod($method, 'GET');

            $this->renderAedNew();
        }

        if ($path === '/portal/aed/create') {
            $this->assertMethod($method, 'POST');

            $this->createAed($request);
        }

        if (preg_match('#^/portal/aed/(\d+)/status$#', $path, $m) === 1) {
            $this->assertMethod($method, 'POST');

            $this->updateAedStatus($request, (int) $m[1]);
        }

        // UC_08 HAS_08_03: an admin edits the station itself â€” name, floor,
        // coordinates, status â€” not just its operational flag.
        if (preg_match('#^/portal/aed/(\d+)/edit$#', $path, $m) === 1) {
            $this->assertMethod($method, 'GET');

            $this->renderAedEdit((int) $m[1]);
        }

        if (preg_match('#^/portal/aed/(\d+)/(retire|restore)$#', $path, $m) === 1) {
            $this->assertMethod($method, 'POST');

            $this->setAedActive($request, (int) $m[1], $m[2] === 'restore');
        }

        if (preg_match('#^/portal/aed/(\d+)$#', $path, $m) === 1) {
            $this->assertMethod($method, 'POST');

            $this->updateAed($request, (int) $m[1]);
        }

        // ---- UC_09 Manage_User -------------------------------------------
        if ($path === '/portal/users') {
            if ($method === 'GET') {
                $this->renderUsers($request);
            }

            $this->assertMethod($method, 'POST');
            $this->createUser($request);
        }

        if ($path === '/portal/users/new') {
            $this->assertMethod($method, 'GET');

            $this->renderUserForm(null);
        }

        if (preg_match('#^/portal/users/(\d+)/edit$#', $path, $m) === 1) {
            $this->assertMethod($method, 'GET');

            $this->renderUserForm((int) $m[1]);
        }

        if (preg_match('#^/portal/users/(\d+)/status$#', $path, $m) === 1) {
            $this->assertMethod($method, 'POST');

            $this->setUserStatus($request, (int) $m[1]);
        }

        if (preg_match('#^/portal/users/(\d+)/password$#', $path, $m) === 1) {
            $this->assertMethod($method, 'POST');

            $this->resetUserPassword($request, (int) $m[1]);
        }

        if (preg_match('#^/portal/users/(\d+)$#', $path, $m) === 1) {
            $this->assertMethod($method, 'POST');

            $this->updateUser($request, (int) $m[1]);
        }

        // ---- UC_10 View_Audit_Trail ---------------------------------------
        if ($path === '/portal/audit') {
            $this->assertMethod($method, 'GET');

            $this->renderAudit($request);
        }

        // ---- SYSTEM_CONFIG administration ---------------------------------
        if ($path === '/portal/settings') {
            if ($method === 'GET') {
                $this->renderSettings($request);
            }

            $this->assertMethod($method, 'POST');
            $this->saveSettings($request);
        }

        throw HttpError::notFound();
    }

    // =====================================================================
    // Pages
    // =====================================================================

    private function renderBoard(Request $request): never
    {
        $user       = $this->authorize->requireRole(Authorize::STAFF_ROLES, 'the alert board');
        $hospitalId = $this->scopedHospital($user);
        $status     = $request->query('status');

        $this->audit->log(
            'ALERT_VIEWED',
            (int) $user['user_id'],
            null,
            'EMERGENCY_ALERT',
            null,
            'Viewed the alert board',
            $this->ip,
        );

        $alerts = $this->alerts->board($hospitalId, $status, self::BOARD_LIMIT);
        $counts = $this->alerts->counts($hospitalId);

        // Map points: the AED network plus every alert that is still open.
        // Closed alerts would clutter the picture without telling a
        // responder anything actionable.
        $mapPoints = [];

        foreach ($this->aeds->all($hospitalId) as $aedRow) {
            if ((int) ($aedRow['is_active'] ?? 1) !== 1) {
                continue;
            }

            $mapPoints[] = [
                'lat'   => (float) $aedRow['latitude'],
                'lng'   => (float) $aedRow['longitude'],
                'kind'  => 'aed',
                'label' => (string) $aedRow['location_name'],
                'sub'   => str_replace('_', ' ', (string) $aedRow['operational_status']),
            ];
        }

        foreach ($alerts as $row) {
            if ((string) $row['alert_status'] === 'CLOSED') {
                continue;
            }

            $mapPoints[] = [
                'lat'   => (float) $row['latitude'],
                'lng'   => (float) $row['longitude'],
                'kind'  => 'sos',
                'label' => 'ALT-' . (int) $row['alert_id'],
                'sub'   => str_replace('_', ' ', (string) $row['incident_type']),
            ];
        }

        $this->html('alerts', [
            'user'      => $user,
            'alerts'    => $alerts,
            'counts'    => $counts,
            'status'    => $status,
            'scope'     => $hospitalId === null ? 'All hospitals' : (string) ($user['hospital_name'] ?? 'Your hospital'),
            // The list is capped; say so rather than letting the page
            // imply it has shown everything.
            'truncated' => count($alerts) >= self::BOARD_LIMIT,
            'asOf'      => gmdate('Y-m-d H:i:s'),
            'map'       => $this->mapPayload($mapPoints),
            'mapAssets' => true,
        ], 'Alert board');
    }

    private function renderAlert(Request $request, int $alertId): never
    {
        $user  = $this->authorize->requireRole(Authorize::STAFF_ROLES, 'alert details');
        $alert = $this->alerts->find($alertId);

        if ($alert === null) {
            throw HttpError::notFound('No alert with that reference.');
        }

        $hospitalId = $this->scopedHospital($user);

        // A STAFF account may only open alerts dispatched to its own
        // hospital. The check is here as well as in the board query,
        // because a URL can be typed by hand.
        if ($hospitalId !== null && (int) $alert['hospital_id'] !== $hospitalId) {
            $this->audit->log(
                'ACCESS_DENIED',
                (int) $user['user_id'],
                null,
                'EMERGENCY_ALERT',
                $alertId,
                'Attempted to open an alert belonging to another hospital',
                $this->ip,
            );

            throw HttpError::forbidden('That alert belongs to another hospital.');
        }

        $this->audit->log(
            'ALERT_VIEWED',
            (int) $user['user_id'],
            null,
            'EMERGENCY_ALERT',
            $alertId,
            'Opened alert details',
            $this->ip,
        );

        $mapPoints = [[
            'lat'   => (float) $alert['latitude'],
            'lng'   => (float) $alert['longitude'],
            'kind'  => 'sos',
            'label' => 'ALT-' . $alertId,
            'sub'   => str_replace('_', ' ', (string) $alert['incident_type']),
        ]];

        if (($alert['nearest_aed_id'] ?? null) !== null) {
            $nearest = $this->aeds->find((int) $alert['nearest_aed_id']);

            if ($nearest !== []) {
                $mapPoints[] = [
                    'lat'   => (float) $nearest[0]['latitude'],
                    'lng'   => (float) $nearest[0]['longitude'],
                    'kind'  => 'aed',
                    'label' => (string) $nearest[0]['location_name'],
                    'sub'   => str_replace('_', ' ', (string) $nearest[0]['operational_status']),
                ];
            }
        }

        $this->html('alert-show', [
            'user'       => $user,
            'alert'      => $alert,
            'dispatches' => $this->alerts->dispatches($alertId),
            'isAdmin'    => $this->authorize->isAdmin(),
            'map'        => $this->mapPayload($mapPoints),
            'mapAssets'  => true,
        ], 'Alert ' . $alertId);
    }

    private function recordDispatch(Request $request, int $alertId): never
    {
        $user  = $this->authorize->requireRole(Authorize::STAFF_ROLES, 'the dispatch log');
        $alert = $this->alerts->find($alertId);

        if ($alert === null) {
            throw HttpError::notFound('No alert with that reference.');
        }

        $hospitalId = $this->scopedHospital($user);

        if ($hospitalId !== null && (int) $alert['hospital_id'] !== $hospitalId) {
            throw HttpError::forbidden('That alert belongs to another hospital.');
        }

        $this->assertCsrf($request);

        $unit      = trim((string) $request->input('ambulance_unit', ''));
        $status    = strtoupper(trim((string) $request->input('dispatch_status', '')));
        $notes     = trim((string) $request->input('action_notes', ''));
        $arrivalIn = trim((string) $request->input('arrival_time', ''));

        if ($unit === '' || mb_strlen($unit) > 40) {
            Session::flash('error', 'Ambulance unit is required (max 40 characters).');
            throw HttpError::redirect(View::url('/portal/alerts/' . $alertId));
        }

        if (!in_array($status, ['DISPATCHED', 'EN_ROUTE', 'ARRIVED', 'CLOSED'], true)) {
            Session::flash('error', 'Choose a dispatch status.');
            throw HttpError::redirect(View::url('/portal/alerts/' . $alertId));
        }

        $arrival = null;

        if ($arrivalIn !== '') {
            // Interpreted in the portal's display zone, not the server's
            // default zone. See Clock::toUtc().
            $arrival = Clock::toUtc($arrivalIn);

            if ($arrival === null) {
                Session::flash('error', 'Arrival time was not understood.');
                throw HttpError::redirect(View::url('/portal/alerts/' . $alertId));
            }
        }

        // DISPATCH_LOG.handled_by_staff_id is a foreign key to
        // HOSPITAL_STAFF, so an administrator acting on the board cannot
        // be written there â€” the insert would fail on that constraint and
        // take the whole dispatch with it. The actor is never lost: the
        // AUDIT_TRAIL row below records the account that saved it.
        $staffId = (string) $user['user_role'] === 'STAFF' ? (int) $user['user_id'] : null;

        $this->alerts->recordDispatch(
            $alertId,
            $unit,
            $status,
            $notes === '' ? null : mb_substr($notes, 0, 1000),
            $staffId,
            $arrival,
            (int) $user['user_id'],
        );

        $this->audit->log(
            'DISPATCH_UPDATED',
            (int) $user['user_id'],
            null,
            'EMERGENCY_ALERT',
            $alertId,
            $unit . ' -> ' . $status,
            $this->ip,
        );

        Session::flash('success', 'Dispatch updated: ' . $unit . ' ' . strtolower(str_replace('_', ' ', $status)) . '.');
        throw HttpError::redirect(View::url('/portal/alerts/' . $alertId));
    }

    private function renderAedList(Request $request): never
    {
        $user = $this->authorize->requireRole(Authorize::STAFF_ROLES, 'the AED registry');

        $this->html('aed', [
            'user'    => $user,
            'aeds'    => $this->aeds->all($this->scopedHospital($user)),
            'isAdmin' => $this->authorize->isAdmin(),
        ], 'AED registry');
    }

    private function renderAedNew(): never
    {
        $user = $this->authorize->requireRole(Authorize::ADMIN_ONLY, 'AED management');

        $this->html('aed-new', [
            'user'      => $user,
            'hospitals' => $this->db->query(
                'SELECT hospital_id, hospital_name FROM HOSPITAL WHERE is_active = 1 ORDER BY hospital_name'
            )->fetchAll(),
        ], 'Add an AED');
    }

    private function createAed(Request $request): never
    {
        $user = $this->authorize->requireRole(Authorize::ADMIN_ONLY, 'AED management');

        $this->assertCsrf($request);

        $name = trim((string) $request->input('location_name', ''));
        $lat  = $request->input('latitude');
        $lng  = $request->input('longitude');

        if ($name === '' || !is_numeric($lat) || !is_numeric($lng)) {
            Session::flash('error', 'Location name, latitude and longitude are required.');
            throw HttpError::redirect(View::url('/portal/aed/new'));
        }

        $lat = (float) $lat;
        $lng = (float) $lng;

        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            Session::flash('error', 'Coordinates are outside the valid range.');
            throw HttpError::redirect(View::url('/portal/aed/new'));
        }

        $hospitalId = $request->input('hospital_id');
        $status     = strtoupper((string) $request->input('operational_status', 'AVAILABLE'));

        if (!in_array($status, ['AVAILABLE', 'IN_USE', 'MAINT'], true)) {
            $status = 'AVAILABLE';
        }

        $aedId = $this->aeds->create(
            (int) $user['user_id'],
            is_numeric($hospitalId) ? (int) $hospitalId : null,
            $name,
            $this->nullable($request->input('building_name')),
            $this->nullable($request->input('building_floor')),
            $lat,
            $lng,
            $status,
        );

        $this->audit->log('LOCATION_CREATED', (int) $user['user_id'], null, 'AED_LOCATION', $aedId, 'Created ' . $name, $this->ip);

        Session::flash('success', 'AED added: ' . $name . '.');
        throw HttpError::redirect(View::url('/portal/aed'));
    }

    private function updateAedStatus(Request $request, int $aedId): never
    {
        $user = $this->authorize->requireRole(Authorize::ADMIN_ONLY, 'AED management');

        $this->assertCsrf($request);

        $status = strtoupper(trim((string) $request->input('operational_status', '')));

        if (!in_array($status, ['AVAILABLE', 'IN_USE', 'MAINT'], true)) {
            Session::flash('error', 'Unknown operational status.');
            throw HttpError::redirect(View::url('/portal/aed'));
        }

        $existing = $this->aeds->find($aedId);

        if ($existing === []) {
            throw HttpError::notFound('No AED with that id.');
        }

        $this->aeds->updateStatus($aedId, $status);

        $this->audit->log(
            'LOCATION_UPDATED',
            (int) $user['user_id'],
            null,
            'AED_LOCATION',
            $aedId,
            $existing[0]['location_name'] . ' -> ' . $status,
            $this->ip,
        );

        Session::flash('success', 'Status updated to ' . strtolower(str_replace('_', ' ', $status)) . '.');
        throw HttpError::redirect(View::url('/portal/aed'));
    }

    private function renderAedEdit(int $aedId): never
    {
        $user = $this->authorize->requireRole(Authorize::ADMIN_ONLY, 'AED management');

        $rows = $this->aeds->find($aedId);

        if ($rows === []) {
            throw HttpError::notFound('No AED with that id.');
        }

        $this->html('aed-edit', [
            'user'      => $user,
            'aed'       => $rows[0],
            'hospitals' => $this->db->query(
                'SELECT hospital_id, hospital_name FROM HOSPITAL WHERE is_active = 1 ORDER BY hospital_name'
            )->fetchAll(),
        ], 'Edit AED');
    }

    /**
     * UC_08 HAS_08_03 / HAS_08_04: save the edited station, validate the
     * coordinate ranges (C-08), and record the change in AUDIT_TRAIL.
     */
    private function updateAed(Request $request, int $aedId): never
    {
        $user = $this->authorize->requireRole(Authorize::ADMIN_ONLY, 'AED management');

        $this->assertCsrf($request);

        $rows = $this->aeds->find($aedId);

        if ($rows === []) {
            throw HttpError::notFound('No AED with that id.');
        }

        $before = $rows[0];
        $edit   = View::url('/portal/aed/' . $aedId . '/edit');

        $name = trim((string) $request->input('location_name', ''));
        $lat  = $request->input('latitude');
        $lng  = $request->input('longitude');
        $status = strtoupper(trim((string) $request->input('operational_status', '')));

        if ($name === '' || !is_numeric($lat) || !is_numeric($lng)) {
            Session::flash('error', 'Location name, latitude and longitude are required.');
            throw HttpError::redirect($edit);
        }

        $lat = (float) $lat;
        $lng = (float) $lng;

        // C-08: latitude within [-90, 90], longitude within [-180, 180].
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            Session::flash('error', 'Coordinates are outside the valid range.');
            throw HttpError::redirect($edit);
        }

        if (!in_array($status, ['AVAILABLE', 'IN_USE', 'MAINT'], true)) {
            Session::flash('error', 'Unknown operational status.');
            throw HttpError::redirect($edit);
        }

        $hospitalId = $request->input('hospital_id');
        $hospitalId = is_numeric($hospitalId) ? (int) $hospitalId : null;

        $this->aeds->update(
            $aedId,
            $name,
            $this->nullable($request->input('building_name')),
            $this->nullable($request->input('building_floor')),
            $lat,
            $lng,
            $status,
            $hospitalId,
        );

        // Record which fields moved, not just "updated": an audit entry
        // that says what changed is the difference between a log and a
        // receipt.
        $changes = [];

        if ((string) $before['location_name'] !== $name) {
            $changes[] = 'name';
        }
        if ((string) ($before['building_name'] ?? '') !== (string) $this->nullable($request->input('building_name'))) {
            $changes[] = 'building';
        }
        if ((string) ($before['building_floor'] ?? '') !== (string) $this->nullable($request->input('building_floor'))) {
            $changes[] = 'floor';
        }
        if (abs((float) $before['latitude'] - $lat) > 0.00000001
            || abs((float) $before['longitude'] - $lng) > 0.00000001) {
            $changes[] = 'coordinates';
        }
        if ((string) $before['operational_status'] !== $status) {
            $changes[] = 'status';
        }

        $this->audit->log(
            'LOCATION_UPDATED',
            (int) $user['user_id'],
            null,
            'AED_LOCATION',
            $aedId,
            $changes === []
                ? $before['location_name'] . ': saved with no field changes'
                : $before['location_name'] . ': changed ' . implode(', ', $changes),
            $this->ip,
        );

        Session::flash('success', 'AED updated: ' . $name . '.');
        throw HttpError::redirect(View::url('/portal/aed'));
    }

    /**
     * Retire or restore a unit. Deletion is not offered â€” see
     * AedRepository::setActive() for why.
     */
    private function setAedActive(Request $request, int $aedId, bool $active): never
    {
        $user = $this->authorize->requireRole(Authorize::ADMIN_ONLY, 'AED management');

        $this->assertCsrf($request);

        $rows = $this->aeds->find($aedId);

        if ($rows === []) {
            throw HttpError::notFound('No AED with that id.');
        }

        $this->aeds->setActive($aedId, $active);

        $this->audit->log(
            $active ? 'LOCATION_UPDATED' : 'LOCATION_DELETED',
            (int) $user['user_id'],
            null,
            'AED_LOCATION',
            $aedId,
            ($active ? 'Restored ' : 'Retired ') . $rows[0]['location_name'],
            $this->ip,
        );

        Session::flash(
            'success',
            $active
                ? $rows[0]['location_name'] . ' restored to the matching pool.'
                : $rows[0]['location_name'] . ' retired. Historical alerts keep their AED reference.',
        );

        throw HttpError::redirect(View::url('/portal/aed'));
    }

    // =====================================================================
    // UC_09 Manage_User
    // =====================================================================

    private function renderUsers(Request $request): never
    {
        $user = $this->authorize->requireRole(Authorize::ADMIN_ONLY, 'user management');
        $term = $request->query('q');

        $this->html('users', [
            'user'  => $user,
            'users' => $this->users->directory($term),
            'term'  => $term,
        ], 'Users');
    }

    private function renderUserForm(?int $userId): never
    {
        $user = $this->authorize->requireRole(Authorize::ADMIN_ONLY, 'user management');

        $account = null;

        if ($userId !== null) {
            $account = $this->users->findDetailed($userId);

            if ($account === null) {
                throw HttpError::notFound('No user with that id.');
            }
        }

        $this->html('user-edit', [
            'user'      => $user,
            'account'   => $account,
            'hospitals' => $this->db->query(
                'SELECT hospital_id, hospital_name FROM HOSPITAL WHERE is_active = 1 ORDER BY hospital_name'
            )->fetchAll(),
        ], $account === null ? 'Add a user' : 'Edit ' . $account['full_name']);
    }

    private function createUser(Request $request): never
    {
        $actor = $this->authorize->requireRole(Authorize::ADMIN_ONLY, 'user management');

        $this->assertCsrf($request);

        $form = $this->userFormInput($request);

        if ($form['errors'] !== []) {
            Session::flash('error', implode(' ', $form['errors']));
            throw HttpError::redirect(View::url('/portal/users/new'));
        }

        if ($this->users->emailExists($form['email'])) {
            Session::flash('error', 'Email already registered.');   // E1
            throw HttpError::redirect(View::url('/portal/users/new'));
        }

        if ($this->users->phoneExists($form['phone'])) {
            Session::flash('error', 'Phone number already registered.'); // E1
            throw HttpError::redirect(View::url('/portal/users/new'));
        }

        if ($form['password'] === '' || mb_strlen($form['password']) < 8) {
            Session::flash('error', 'Password must be at least 8 characters.');
            throw HttpError::redirect(View::url('/portal/users/new'));
        }

        try {
            $userId = $this->users->createAccount(
                $form['full_name'],
                $form['email'],
                $form['phone'],
                $form['role'],
                $form['status'],
                password_hash($form['password'], PASSWORD_DEFAULT),
                $form['details'],
            );
        } catch (\PDOException $e) {
            Session::flash('error', $this->describeConstraint($e));
            throw HttpError::redirect(View::url('/portal/users/new'));
        }

        $this->audit->log(
            'USER_MODIFIED',
            (int) $actor['user_id'],
            null,
            'SYSTEM_USER',
            $userId,
            'Created ' . $form['role'] . ' account ' . $form['email'],
            $this->ip,
        );

        Session::flash('success', 'User created: ' . $form['full_name'] . '.');
        throw HttpError::redirect(View::url('/portal/users'));
    }

    private function updateUser(Request $request, int $userId): never
    {
        $actor = $this->authorize->requireRole(Authorize::ADMIN_ONLY, 'user management');

        $this->assertCsrf($request);

        $existing = $this->users->findDetailed($userId);

        if ($existing === null) {
            throw HttpError::notFound('No user with that id.');
        }

        $back = View::url('/portal/users/' . $userId . '/edit');
        $form = $this->userFormInput($request);

        if ($form['errors'] !== []) {
            Session::flash('error', implode(' ', $form['errors']));
            throw HttpError::redirect($back);
        }

        if ($this->users->emailExists($form['email'], $userId)) {
            Session::flash('error', 'Email already registered.');
            throw HttpError::redirect($back);
        }

        if ($this->users->phoneExists($form['phone'], $userId)) {
            Session::flash('error', 'Phone number already registered.');
            throw HttpError::redirect($back);
        }

        // E2: an admin may not demote or suspend themselves while they are
        // the only active administrator left.
        $this->guardLastAdmin($actor, $userId, $form['role'], $form['status'], $back);

        try {
            if ($form['role'] !== (string) $existing['user_role']) {
                $this->users->changeRole($userId, $form['role'], $form['details']);
            }

            $this->users->updateAccount(
                $userId,
                $form['full_name'],
                $form['email'],
                $form['phone'],
                $form['status'],
                $form['details'],
            );
        } catch (\PDOException $e) {
            Session::flash('error', $this->describeConstraint($e));
            throw HttpError::redirect($back);
        }

        $changes = [];

        if ((string) $existing['full_name'] !== $form['full_name']) {
            $changes[] = 'name';
        }
        if ((string) ($existing['email'] ?? '') !== $form['email']) {
            $changes[] = 'email';
        }
        if ((string) ($existing['phone_number'] ?? '') !== $form['phone']) {
            $changes[] = 'phone';
        }
        if ((string) $existing['user_role'] !== $form['role']) {
            $changes[] = 'role ' . $existing['user_role'] . '->' . $form['role'];
        }
        if ((string) $existing['account_status'] !== $form['status']) {
            $changes[] = 'status ' . $existing['account_status'] . '->' . $form['status'];
        }

        $this->audit->log(
            'USER_MODIFIED',
            (int) $actor['user_id'],
            null,
            'SYSTEM_USER',
            $userId,
            $form['full_name'] . ($changes === [] ? ': saved with no field changes' : ': changed ' . implode(', ', $changes)),
            $this->ip,
        );

        Session::flash('success', 'User updated: ' . $form['full_name'] . '.');
        throw HttpError::redirect(View::url('/portal/users'));
    }

    /** A1: suspend / reactivate. */
    private function setUserStatus(Request $request, int $userId): never
    {
        $actor = $this->authorize->requireRole(Authorize::ADMIN_ONLY, 'user management');

        $this->assertCsrf($request);

        $existing = $this->users->findDetailed($userId);

        if ($existing === null) {
            throw HttpError::notFound('No user with that id.');
        }

        $status = strtoupper(trim((string) $request->input('account_status', '')));

        if (!in_array($status, UserRepository::STATUSES, true)) {
            Session::flash('error', 'Unknown account status.');
            throw HttpError::redirect(View::url('/portal/users'));
        }

        $this->guardLastAdmin($actor, $userId, (string) $existing['user_role'], $status, View::url('/portal/users'));

        $this->users->setAccountStatus($userId, $status);

        // Revoke live sessions: suspending an account must take effect now,
        // not when its bearer token happens to expire.
        if ($status === 'SUSPENDED') {
            $this->tokens?->revokeAllFor($userId);
        }

        $this->audit->log(
            'USER_MODIFIED',
            (int) $actor['user_id'],
            null,
            'SYSTEM_USER',
            $userId,
            ($status === 'SUSPENDED' ? 'Suspended ' : 'Reactivated ') . $existing['full_name'],
            $this->ip,
        );

        Session::flash('success', $existing['full_name'] . ' is now ' . strtolower($status) . '.');
        throw HttpError::redirect(View::url('/portal/users'));
    }

    /** A2: password reset for a locked-out account. */
    private function resetUserPassword(Request $request, int $userId): never
    {
        $actor = $this->authorize->requireRole(Authorize::ADMIN_ONLY, 'user management');

        $this->assertCsrf($request);

        $existing = $this->users->findDetailed($userId);

        if ($existing === null) {
            throw HttpError::notFound('No user with that id.');
        }

        $password = (string) $request->input('new_password', '');

        if (mb_strlen($password) < 8) {
            Session::flash('error', 'Password must be at least 8 characters.');
            throw HttpError::redirect(View::url('/portal/users/' . $userId . '/edit'));
        }

        $this->users->setPasswordHash($userId, password_hash($password, PASSWORD_DEFAULT));
        $this->tokens?->revokeAllFor($userId);

        $this->audit->log(
            'USER_MODIFIED',
            (int) $actor['user_id'],
            null,
            'SYSTEM_USER',
            $userId,
            'Password reset for ' . $existing['full_name'],
            $this->ip,
        );

        Session::flash('success', 'Password reset for ' . $existing['full_name'] . '.');
        throw HttpError::redirect(View::url('/portal/users/' . $userId . '/edit'));
    }

    /**
     * @return array{full_name: string, email: string, phone: string, role: string, status: string, password: string, details: array<string, mixed>, errors: list<string>}
     */
    private function userFormInput(Request $request): array
    {
        $fullName = trim((string) $request->input('full_name', ''));
        $email    = strtolower(trim((string) $request->input('email', '')));
        $phone    = preg_replace('/[^0-9+]/', '', (string) $request->input('phone_number', ''));
        $role     = strtoupper(trim((string) $request->input('user_role', '')));
        $status   = strtoupper(trim((string) $request->input('account_status', 'ACTIVE')));

        $errors = [];

        if (mb_strlen($fullName) < 2 || mb_strlen($fullName) > 100) {
            $errors[] = 'Full name must be 2 to 100 characters.';
        }

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'A valid email address is required.';
        }

        if (!is_string($phone) || mb_strlen($phone) < 7 || mb_strlen($phone) > 20) {
            $errors[] = 'Phone number is not valid.';
        }

        if (!in_array($role, UserRepository::ROLES, true)) {
            $errors[] = 'Choose a role.';
        }

        if (!in_array($status, UserRepository::STATUSES, true)) {
            $errors[] = 'Choose an account status.';
        }

        $details = [
            'hospital_id'       => $request->input('hospital_id'),
            'staff_badge_no'    => $this->nullable($request->input('staff_badge_no')),
            'department'        => $this->nullable($request->input('department')),
            'shift_status'      => strtoupper((string) $request->input('shift_status', 'ON')),
            'admin_level'       => $this->nullable($request->input('admin_level')) ?? 'STANDARD',
            'access_scope'      => $this->nullable($request->input('access_scope')),
            'emergency_contact' => $this->nullable($request->input('emergency_contact')),
            'blood_type'        => $this->nullable($request->input('blood_type')),
            'medical_notes'     => $this->nullable($request->input('medical_notes')),
        ];

        if ($role === 'STAFF' && (!is_numeric($details['hospital_id']) || (int) $details['hospital_id'] <= 0)) {
            $errors[] = 'A staff account needs a hospital.';
        }

        return [
            'full_name' => $fullName,
            'email'     => $email,
            'phone'     => (string) $phone,
            'role'      => $role,
            'status'    => $status,
            'password'  => (string) $request->input('password', ''),
            'details'   => $details,
            'errors'    => $errors,
        ];
    }

    /**
     * E2: block self-suspension or self-demotion when this is the last
     * active administrator.
     *
     * @param array<string, mixed> $actor
     */
    private function guardLastAdmin(array $actor, int $targetId, string $role, string $status, string $back): void
    {
        if ($targetId !== (int) $actor['user_id']) {
            return;
        }

        $losingAdmin = $role !== 'ADMIN' || $status !== 'ACTIVE';

        if ($losingAdmin && $this->users->otherActiveAdmins((int) $actor['user_id']) === 0) {
            Session::flash('error', 'You are the only active administrator. Add another admin before changing your own role or status.');
            throw HttpError::redirect($back);
        }
    }

    private function describeConstraint(\PDOException $e): string
    {
        $message = $e->getMessage();

        if (str_contains($message, 'uq_staff_badge')) {
            return 'That staff badge number is already in use.';
        }

        if (str_contains($message, 'uq_user_email')) {
            return 'Email already registered.';
        }

        if (str_contains($message, 'uq_user_phone')) {
            return 'Phone number already registered.';
        }

        error_log('[aedfinder] user write failed: ' . $message);

        return 'The user could not be saved.';
    }

    private function renderAudit(Request $request): never
    {
        $user = $this->authorize->requireRole(Authorize::ADMIN_ONLY, 'the audit trail');

        $range = $request->query('range');
        $since = null;

        if ($range === '24h') {
            $since = gmdate('Y-m-d H:i:s', time() - 86400);
        } elseif ($range === '7d') {
            $since = gmdate('Y-m-d H:i:s', time() - 7 * 86400);
        }

        $filters = array_filter([
            'action' => $request->query('action'),
            'since'  => $since,
        ], static fn ($v) => $v !== null && $v !== '');

        $this->audit->log('AUDIT_VIEWED', (int) $user['user_id'], null, 'AUDIT_TRAIL', null, 'Viewed the audit trail', $this->ip);

        $entries = $this->audit->recent($filters, self::AUDIT_LIMIT);

        $this->html('audit', [
            'user'        => $user,
            'entries'     => $entries,
            'actionTypes' => $this->audit->actionTypes(),
            'filters'     => $filters,
            'range'       => $range,
            // Say when the list is cut off rather than implying it is complete.
            'capped'      => count($entries) >= self::AUDIT_LIMIT,
        ], 'Audit trail');
    }

    private function renderSettings(Request $request): never
    {
        $user = $this->authorize->requireRole(Authorize::ADMIN_ONLY, 'system settings');

        $catalogue = $this->config->catalogue();

        // One group at a time. The selected group lives in the URL so a
        // reload, a bookmark or a back button all land on the same form,
        // and so the page works without JavaScript.
        $active = strtoupper(trim((string) ($request->query('group') ?? '')));

        if ($active === '' || !isset($catalogue[$active])) {
            $first  = array_key_first($catalogue);
            $active = is_string($first) ? $first : 'APP';
        }

        $this->html('settings', [
            'user'      => $user,
            'catalogue' => $catalogue,
            'active'    => $active,
        ], 'System settings');
    }

    private function saveSettings(Request $request): never
    {
        $user = $this->authorize->requireRole(Authorize::ADMIN_ONLY, 'system settings');

        $this->assertCsrf($request);

        // Field names are positional (cfg_keys[n] / cfg_fields[n]) rather
        // than cfg[aed.source_mode]: PHP rewrites dots in incoming form
        // names to underscores, so a dotted key would silently arrive as
        // aed_source_mode and never match a real config row.
        $keys   = $request->input('cfg_keys', []);
        $values = $request->input('cfg_fields', []);

        if (!is_array($keys) || !is_array($values)) {
            Session::flash('error', 'The settings form was not submitted correctly.');
            throw HttpError::redirect(View::url('/portal/settings'));
        }

        // One form per group, so a save can only ever touch the group the
        // operator was looking at. An empty group falls back to "all",
        // which keeps a single-form client working.
        $group     = strtoupper(trim((string) $request->input('group', '')));
        $catalogue = $this->config->catalogue();

        if ($group !== '' && !isset($catalogue[$group])) {
            Session::flash('error', 'Unknown settings group.');
            throw HttpError::redirect(View::url('/portal/settings'));
        }

        $allowed = [];

        foreach ($catalogue as $groupName => $rows) {
            if ($group !== '' && $groupName !== $group) {
                continue;
            }

            foreach ($rows as $row) {
                $allowed[$row['key']] = $row['type'];
            }
        }

        $changed = 0;

        foreach ($keys as $index => $key) {
            if (!is_scalar($key)) {
                continue;
            }

            $key   = (string) $key;
            $value = $values[$index] ?? null;

            // Only keys that already exist in SYSTEM_CONFIG can be
            // written: the form cannot invent a setting, and therefore
            // cannot invent one that the app then reads.
            if (!isset($allowed[$key]) || !is_scalar($value)) {
                continue;
            }

            $type  = $allowed[$key];
            $value = trim((string) $value);

            // A masked SECRET left untouched must not be overwritten with
            // the literal placeholder or with an empty string.
            if ($type === 'SECRET' && ($value === '' || $value === '__SET__')) {
                continue;
            }

            if ($type === 'BOOL') {
                $value = in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true) ? 'true' : 'false';
            }

            if ($type === 'INT' && !is_numeric($value)) {
                continue;
            }

            $this->config->set($key, $value, (int) $user['user_id']);
            $changed++;
        }

        if ($changed === 0) {
            Session::flash('info', 'No changes submitted.');
        } else {
            Session::flash(
                'success',
                $changed . ' setting' . ($changed === 1 ? '' : 's') . ' saved'
                . ($group !== '' ? ' in ' . $group : '') . '.',
            );
        }

        throw HttpError::redirect(
            View::url('/portal/settings') . ($group !== '' ? '?group=' . rawurlencode($group) : '')
        );
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    /**
     * Staff see one hospital; administrators see everything. Returning
     * null for an admin is what "no hospital filter" means downstream.
     */
    private function scopedHospital(array $user): ?int
    {
        if ((string) $user['user_role'] === 'ADMIN') {
            return null;
        }

        $hospitalId = $user['hospital_id'] ?? null;

        return $hospitalId === null ? null : (int) $hospitalId;
    }

    /**
     * Map payload for View::mapBox().
     *
     * Every value — tile URL, attribution, centre, zoom — is read from
     * SYSTEM_CONFIG, so an operator can repoint the tiles from the
     * Settings page without touching this code.
     *
     * @param list<array<string, mixed>> $points
     * @return array<string, mixed>
     */
    private function mapPayload(array $points): array
    {
        return [
            'center' => [
                (float) $this->config->getString('map.default_lat', '6.4631'),
                (float) $this->config->getString('map.default_lng', '100.5064'),
            ],
            'zoom'  => max(1, min(19, $this->config->getInt('map.default_zoom', 16))),
            'tiles' => [
                'url'         => (string) $this->config->getString('map.tile_url', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'),
                'attribution' => (string) $this->config->getString('map.attribution', '© OpenStreetMap contributors'),
            ],
            'points' => $points,
        ];
    }

    private function assertCsrf(Request $request): void
    {
        if (!Session::validateCsrf($request->input('_csrf'))) {
            // A rejected CSRF token is a security event in its own right.
            $this->audit->log(
                'ACCESS_DENIED',
                Session::userId(),
                null,
                null,
                null,
                'CSRF token missing or invalid on ' . $request->path(),
                $this->ip,
            );

            throw HttpError::forbidden('Your form session expired. Reload the page and try again.');
        }
    }

    private function assertMethod(string $actual, string $expected): void
    {
        if ($actual !== $expected) {
            throw new HttpError(405, 'Method not allowed.');
        }
    }

    private function nullable(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, 120);
    }

    private function renderLogin(?string $error, string $email): never
    {
        $this->htmlBare('login', [
            'error' => $error,
            'email' => $email,
        ], 'Sign in');
    }

    /** @param array<string, mixed> $data */
    private function html(string $template, array $data, string $title): never
    {
        $this->sendHeaders();

        View::page($template, $data + ['title' => $title, 'flash' => Session::takeFlash()], $title);

        exit;
    }

    /** @param array<string, mixed> $data */
    private function htmlBare(string $template, array $data, string $title): never
    {
        $this->sendHeaders();

        View::bare($template, $data + ['title' => $title, 'flash' => Session::takeFlash()], $title);

        exit;
    }

    private function renderError(int $status, string $message): never
    {
        if (!headers_sent()) {
            http_response_code($status);
            header_remove('X-Powered-By');
            header('Content-Type: text/html; charset=utf-8');
        }

        $user = Session::user();

        View::page('error', [
            'title'   => 'Error ' . $status,
            'status'  => $status,
            'message' => $message,
            'user'    => $user,
            'flash'   => [],
        ], 'Error ' . $status);

        exit;
    }

    private function sendHeaders(): void
    {
        if (headers_sent()) {
            return;
        }

        header_remove('X-Powered-By');
        header('Content-Type: text/html; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header('X-Frame-Options: DENY');
    }
}
