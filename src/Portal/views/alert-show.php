<?php
/**
 * UC_07 — alert detail and dispatch.
 *
 * The dispatch form leads. It is the reason a responder opens this page;
 * the facts sit beside it as context for that action, not as peers of it.
 *
 * Layout: one workspace, two columns. The main column is what changes —
 * the form, then the log it appends to. The side column is what the alert
 * already knows: the incident facts, who reported it, where it is going.
 * The two columns are independent, so a short card keeps its natural
 * height instead of being stretched to match a long one.
 *
 * @var array<string, mixed> $user
 * @var array<string, mixed> $alert
 * @var list<array<string, mixed>> $dispatches
 */

use AEDFinder\Portal\View;
use AEDFinder\Support\Clock;

$isClosed      = $alert['alert_status'] === 'CLOSED';
$ref           = 'ALT-' . (int) $alert['alert_id'];
$incidentType  = str_replace('_', ' ', (string) $alert['incident_type']);
$dispatchCount = count($dispatches);
?>
<div class="page-head">
    <div>
        <a class="back-link" href="<?= View::e(View::url('/portal/alerts')) ?>">
            <span aria-hidden="true">←</span> Back to the board
        </a>

        <div class="page-head__title">
            <h1><?= View::e($ref) ?></h1>
            <?= View::statusBadge((string) $alert['alert_status']) ?>
        </div>

        <p class="page-head__sub">
            <?= View::e($incidentType) ?> ·
            reported <?= View::e(Clock::ago($alert['checkin_time'])) ?>
            (<?= View::e(Clock::display($alert['checkin_time'])) ?>)
        </p>
    </div>
</div>

<div class="alert-layout">
    <div class="alert-layout__main">
        <section class="card" aria-labelledby="location-heading">
    <div class="card__head">
        <h2 id="location-heading">Location</h2>
        <span class="cell-muted">Reporter position and the AED matched at report time</span>
    </div>
    <div class="card__body card__body--map">
        <?= View::mapBox('alert-map', $map) ?>
    </div>
</section>

<section class="card card--primary" aria-labelledby="dispatch-heading">
            <div class="card__head">
                <h2 id="dispatch-heading">Record a dispatch</h2>
                <?php if ($isClosed): ?>
                    <span class="cell-muted">Closed — a new entry reopens it.</span>
                <?php endif; ?>
            </div>

            <div class="card__body">
                <form method="post"
                      action="<?= View::e(View::url('/portal/alerts/' . (int) $alert['alert_id'] . '/dispatch')) ?>"
                      data-confirm-status="CLOSED"
                      data-confirm="Close this alert? The board will mark it resolved.">
                    <?= View::csrfField() ?>

                    <div class="form-grid form-grid--3">
                        <div class="field">
                            <label for="ambulance_unit">Ambulance unit</label>
                            <input type="text" id="ambulance_unit" name="ambulance_unit"
                                   placeholder="e.g. AMB-01" maxlength="40" autocomplete="off" required>
                        </div>

                        <div class="field">
                            <label for="dispatch_status">Status</label>
                            <select id="dispatch_status" name="dispatch_status" required>
                                <option value="DISPATCHED">Dispatched</option>
                                <option value="EN_ROUTE">En route</option>
                                <option value="ARRIVED">Arrived</option>
                                <option value="CLOSED">Closed</option>
                            </select>
                        </div>

                        <div class="field">
                            <label for="arrival_time">Arrival time <span class="field__hint">(optional)</span></label>
                            <input type="datetime-local" id="arrival_time" name="arrival_time">
                            <span class="field__hint">Local time, <?= View::e(Clock::timezone()) ?>.</span>
                        </div>
                    </div>

                    <div class="field">
                        <label for="action_notes">Notes <span class="field__hint">(optional)</span></label>
                        <textarea id="action_notes" name="action_notes" maxlength="1000"
                                  placeholder="e.g. Cardiac protocol initiated, patient conscious…"></textarea>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn btn--primary">Save dispatch</button>
                    </div>
                </form>
            </div>
        </section>

        <section class="card" aria-labelledby="history-heading">
            <div class="card__head">
                <h2 id="history-heading">Dispatch history</h2>
                <?php if ($dispatchCount > 0): ?>
                    <span class="cell-muted">
                        <?= $dispatchCount ?> <?= $dispatchCount === 1 ? 'entry' : 'entries' ?>
                    </span>
                <?php endif; ?>
            </div>

            <div class="table-wrap">
                <?php if ($dispatches === []): ?>
                    <div class="empty">
                        <div class="empty__title">No dispatch recorded yet</div>
                        <div>This alert is still waiting for a unit.</div>
                    </div>
                <?php else: ?>
                    <table class="table--dispatch">
                        <colgroup>
                            <col class="col-d-when">
                            <col class="col-d-unit">
                            <col class="col-d-status">
                            <col class="col-d-arrived">
                            <col class="col-d-staff">
                            <col>
                        </colgroup>
                        <thead>
                        <tr>
                            <th scope="col">When</th>
                            <th scope="col">Unit</th>
                            <th scope="col">Status</th>
                            <th scope="col">Arrived</th>
                            <th scope="col">Handled by</th>
                            <th scope="col">Notes</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($dispatches as $row): ?>
                            <tr>
                                <td>
                                    <div class="numeric"><?= View::e(Clock::short($row['dispatch_time'])) ?></div>
                                    <div class="cell-muted"><?= View::e(Clock::ago($row['dispatch_time'])) ?></div>
                                </td>
                                <td class="cell-strong"><?= View::e($row['ambulance_unit']) ?></td>
                                <td><?= View::statusBadge((string) $row['dispatch_status']) ?></td>
                                <td<?= $row['arrival_time'] !== null
                                    ? ' title="' . View::e(Clock::display($row['arrival_time'])) . '"'
                                    : '' ?>>
                                    <?= View::e(Clock::short($row['arrival_time'])) ?>
                                </td>
                                <td class="cell-muted"><?= View::e($row['staff_name'] ?? 'System') ?></td>
                                <td class="cell-muted" title="<?= View::e($row['action_notes'] ?? '') ?>">
                                    <div class="cell-clamp"><?= View::e($row['action_notes'] ?? '—') ?></div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </section>
    </div>

    <div class="alert-layout__side">
        <section class="card" aria-labelledby="incident-heading">
            <div class="card__head"><h2 id="incident-heading">Incident</h2></div>
            <div class="card__body">
                <dl class="dl dl--stacked">
                    <dt>Coordinates</dt>
                    <dd class="cell-mono cell-coords">
                        <?= View::e(number_format((float) $alert['latitude'], 6)) ?>,
                        <?= View::e(number_format((float) $alert['longitude'], 6)) ?>
                    </dd>

                    <dt>GPS accuracy</dt>
                    <dd><?= $alert['accuracy_m'] !== null ? (int) $alert['accuracy_m'] . ' m' : 'Not reported' ?></dd>

                    <dt>Nearest AED at report</dt>
                    <dd>
                        <?= View::e($alert['nearest_aed_name'] ?? 'None resolved') ?>
                        <?php if (($alert['nearest_aed_floor'] ?? null) !== null): ?>
                            <div class="cell-muted"><?= View::e($alert['nearest_aed_floor']) ?></div>
                        <?php endif; ?>
                    </dd>

                    <?php if ($alert['closed_at'] !== null): ?>
                        <dt>Closed</dt>
                        <dd><?= View::e(Clock::display($alert['closed_at'])) ?></dd>
                    <?php endif; ?>
                </dl>
            </div>
        </section>

        <section class="card" aria-labelledby="reporter-heading">
            <div class="card__head"><h2 id="reporter-heading">Reporter &amp; destination</h2></div>
            <div class="card__body">
                <dl class="dl dl--stacked">
                    <dt>Reporter</dt>
                    <dd>
                        <?= View::e($alert['reporter_name']) ?>
                        <?php if ((int) ($alert['reporter_user_id'] ?? 0) === 0): ?>
                            <span class="pill">guest</span>
                        <?php endif; ?>
                    </dd>

                    <dt>Contact</dt>
                    <dd><?= View::e($alert['reporter_phone'] ?? '—') ?></dd>

                    <dt>Receiving hospital</dt>
                    <dd><?= View::e($alert['hospital_name'] ?? 'Unassigned') ?></dd>
                </dl>
            </div>
        </section>
    </div>
</div>
