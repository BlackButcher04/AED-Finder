<?php
/**
 * UC_06 View_Alert — the board.
 *
 * Two jobs, two shapes: what needs action now (a queue of cards) and
 * what already happened (a compact table). Mixing them in one 9-column
 * table meant a responder opening this at 3am had to scan sideways to
 * find the row that mattered.
 *
 * @var array<string, mixed> $user
 * @var list<array<string, mixed>> $alerts
 * @var array{pending: int, active: int, closed: int, total: int} $counts
 * @var string|null $status
 * @var string $scope
 * @var bool $truncated
 * @var string $asOf
 */

use AEDFinder\Portal\View;
use AEDFinder\Support\Clock;

$isPending = static fn (array $alert): bool => $alert['alert_status'] === 'PENDING';

$queue = array_values(array_filter($alerts, $isPending));
$rest  = array_values(array_filter($alerts, static fn (array $a): bool => !$isPending($a)));

$showQueue = $queue !== [];
// When the queue is showing, the table is "everything else"; when the
// operator filtered, the table *is* the answer and stands on its own.
$tableRows = $showQueue ? $rest : $alerts;
$ref       = static fn (array $alert): string => 'ALT-' . (int) $alert['alert_id'];
?>
<div class="page-head">
    <div>
        <h1>Alert board</h1>
        <p class="page-head__sub">
            <?= View::e($scope) ?> · as of <?= View::e(Clock::display($asOf)) ?>
            <?= View::e(Clock::timezone()) ?>
            · <a href="<?= View::e(View::url('/portal/alerts')) ?>">Refresh</a>
        </p>
    </div>

    <form method="get" action="<?= View::e(View::url('/portal/alerts')) ?>" class="inline-form">
        <label for="status" class="inline-form__label">Show</label>
        <select id="status" name="status">
            <option value="">All statuses</option>
            <?php foreach (['PENDING' => 'Pending', 'ACTIVE' => 'Active', 'CLOSED' => 'Closed'] as $value => $label): ?>
                <option value="<?= View::e($value) ?>" <?= $status === $value ? 'selected' : '' ?>>
                    <?= View::e($label) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn--sm">Apply</button>
    </form>
</div>

<div class="grid grid--4" style="margin-bottom:22px">
    <div class="stat stat--pending">
        <div class="stat__label">Pending</div>
        <div class="stat__value"><?= (int) $counts['pending'] ?></div>
    </div>
    <div class="stat stat--active">
        <div class="stat__label">Active</div>
        <div class="stat__value"><?= (int) $counts['active'] ?></div>
    </div>
    <div class="stat stat--closed">
        <div class="stat__label">Closed</div>
        <div class="stat__value"><?= (int) $counts['closed'] ?></div>
    </div>
    <div class="stat">
        <div class="stat__label">Total</div>
        <div class="stat__value"><?= (int) $counts['total'] ?></div>
    </div>
</div>

<?php if (!empty($map['points'])): ?>
    <section class="card" style="margin-bottom:22px" aria-labelledby="map-heading">
        <div class="card__head">
            <h2 id="map-heading">Map</h2>
            <span class="cell-muted">AED network and open alerts</span>
        </div>
        <div class="card__body card__body--map">
            <?= View::mapBox('board-map', $map) ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($showQueue): ?>
    <section class="queue" aria-labelledby="queue-heading">
        <div class="queue__head">
            <h2 id="queue-heading">Needs a dispatch</h2>
            <span class="queue__count"><?= count($queue) ?></span>
        </div>

        <div class="queue__list">
            <?php foreach ($queue as $alert): ?>
                <article class="queue-card">
                    <div class="queue-card__id"><?= View::e($ref($alert)) ?></div>

                    <div class="queue-card__body">
                        <div class="queue-card__title">
                            <?= View::e(str_replace('_', ' ', (string) $alert['incident_type'])) ?>
                            <span class="queue-card__age">· <?= View::e(Clock::ago($alert['checkin_time'])) ?></span>
                        </div>
                        <div class="queue-card__meta">
                            <?= View::e($alert['nearest_aed_name'] ?? 'No AED resolved') ?>
                            <?php if (($alert['nearest_aed_floor'] ?? null) !== null): ?>
                                · <?= View::e($alert['nearest_aed_floor']) ?>
                            <?php endif; ?>
                            · <?= View::e($alert['reporter_name']) ?>
                            <?php if (($alert['reporter_phone'] ?? null) !== null): ?>
                                · <?= View::e($alert['reporter_phone']) ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <a class="btn btn--danger" href="<?= View::e(View::url('/portal/alerts/' . (int) $alert['alert_id'])) ?>">
                        Dispatch<span class="visually-hidden"> <?= View::e($ref($alert)) ?></span>
                    </a>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($tableRows !== [] || !$showQueue): ?>
    <div class="card">
        <div class="card__head">
            <h2><?= $showQueue ? 'Earlier alerts' : 'Alerts' ?></h2>
            <span class="cell-muted"><?= count($tableRows) ?> shown</span>
        </div>

        <div class="table-wrap">
            <?php if ($tableRows === []): ?>
                <div class="empty">
                    <div class="empty__title">No alerts to show</div>
                    <div>Nothing matches this filter right now.</div>
                </div>
            <?php else: ?>
                <table class="table--alerts">
                    <thead>
                    <tr>
                        <th scope="col">Alert</th>
                        <th scope="col">Incident</th>
                        <th scope="col">Nearest AED</th>
                        <th scope="col">Reporter</th>
                        <th scope="col">Status</th>
                        <th scope="col"><span class="visually-hidden">Action</span></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($tableRows as $alert): ?>
                        <tr class="<?= $isPending($alert) ? 'row--pending' : '' ?>">
                            <td>
                                <div class="cell-mono"><?= View::e($ref($alert)) ?></div>
                                <div class="cell-muted"><?= View::e(Clock::ago($alert['checkin_time'])) ?></div>
                            </td>
                            <td>
                                <div class="cell-strong"><?= View::e(str_replace('_', ' ', (string) $alert['incident_type'])) ?></div>
                                <div class="cell-muted cell-coords">
                                    <?= View::e(number_format((float) $alert['latitude'], 5)) ?>,
                                    <?= View::e(number_format((float) $alert['longitude'], 5)) ?>
                                </div>
                            </td>
                            <td>
                                <div><?= View::e($alert['nearest_aed_name'] ?? 'None resolved') ?></div>
                                <?php if (($alert['nearest_aed_floor'] ?? null) !== null): ?>
                                    <div class="cell-muted"><?= View::e($alert['nearest_aed_floor']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div><?= View::e($alert['reporter_name']) ?></div>
                                <div class="cell-muted"><?= View::e($alert['reporter_phone'] ?? '—') ?></div>
                            </td>
                            <td><?= View::statusBadge((string) $alert['alert_status']) ?></td>
                            <td>
                                <a class="btn btn--sm" href="<?= View::e(View::url('/portal/alerts/' . (int) $alert['alert_id'])) ?>">
                                    Open<span class="visually-hidden"> <?= View::e($ref($alert)) ?></span>
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($truncated): ?>
    <p class="notice notice--info">
        Showing the most recent <?= (int) $counts['total'] > 100 ? 100 : count($alerts) ?> alerts.
        Narrow the filter to see older ones.
    </p>
<?php endif; ?>
