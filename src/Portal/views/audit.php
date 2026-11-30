<?php
/**
 * UC_10 View_Audit_Trail.
 *
 * Seven columns: the trail is scanned column-wise (who, what, where from),
 * so each fact keeps its own column rather than being folded into a
 * sentence. What makes it readable is that the widths are fixed â€” the id
 * and address columns stay narrow so Detail gets the room â€” and that rows
 * are grouped by day so the date is not repeated on every line.
 *
 * @var array<string, mixed> $user
 * @var list<array<string, mixed>> $entries
 * @var list<string> $actionTypes
 * @var array<string, string> $filters
 * @var string|null $range
 * @var bool $capped
 */

use AEDFinder\Portal\View;
use AEDFinder\Support\Clock;

$denied = count(array_filter($entries, static fn (array $e): bool => $e['action_type'] === 'ACCESS_DENIED'));
$failed = count(array_filter($entries, static fn (array $e): bool => $e['action_type'] === 'AUTH_FAILED'));

$rangeLabel = match ($range) {
    '24h'   => 'last 24 hours',
    '7d'    => 'last 7 days',
    default => 'all time',
};

$lastDay = null;
?>
<div class="page-head">
    <div>
        <h1>Audit trail</h1>
        <p class="page-head__sub">
            Append-only: no UPDATE or DELETE privilege for the application account,
            and triggers reject both even for a database administrator.
        </p>
    </div>

    <ul class="summary" aria-label="Summary of the entries shown">
        <li class="summary__item">
            <span class="summary__value"><?= count($entries) ?></span>
            <span class="summary__label">entries Â· <?= View::e($rangeLabel) ?></span>
        </li>
        <li class="summary__item summary__item--danger">
            <span class="summary__value"><?= $denied ?></span>
            <span class="summary__label">denied</span>
        </li>
        <li class="summary__item summary__item--danger">
            <span class="summary__value"><?= $failed ?></span>
            <span class="summary__label">failed logins</span>
        </li>
    </ul>
</div>

<div class="card">
    <div class="card__head">
        <h2>Entries</h2>

        <form method="get" action="<?= View::e(View::url('/portal/audit')) ?>" class="inline-form">
            <label class="visually-hidden" for="action">Action</label>
            <select id="action" name="action">
                <option value="">All actions</option>
                <?php foreach ($actionTypes as $type): ?>
                    <option value="<?= View::e($type) ?>" <?= ($filters['action'] ?? '') === $type ? 'selected' : '' ?>>
                        <?= View::e($type) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <label class="visually-hidden" for="range">Period</label>
            <select id="range" name="range">
                <option value="">Any time</option>
                <option value="24h" <?= $range === '24h' ? 'selected' : '' ?>>Last 24 hours</option>
                <option value="7d" <?= $range === '7d' ? 'selected' : '' ?>>Last 7 days</option>
            </select>

            <button type="submit" class="btn btn--sm">Apply</button>
        </form>
    </div>

    <div class="table-wrap">
        <?php if ($entries === []): ?>
            <div class="empty">
                <div class="empty__title">No entries</div>
                <div>Nothing matches this filter.</div>
            </div>
        <?php else: ?>
            <table class="table--audit">
                <colgroup>
                    <col class="col-id">
                    <col class="col-when">
                    <col class="col-action">
                    <col class="col-actor">
                    <col class="col-target">
                    <col class="col-detail">
                    <col class="col-ip">
                </colgroup>
                <thead>
                <tr>
                    <th scope="col">#</th>
                    <th scope="col">When</th>
                    <th scope="col">Action</th>
                    <th scope="col">Actor</th>
                    <th scope="col">Target</th>
                    <th scope="col">Detail</th>
                    <th scope="col">IP</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($entries as $entry): ?>
                    <?php
                    $day = Clock::day($entry['logged_at']);
                    if ($day !== $lastDay):
                        $lastDay = $day;
                        ?>
                        <tr class="day-divider">
                            <th colspan="7" scope="colgroup"><?= View::e($day) ?></th>
                        </tr>
                    <?php endif; ?>

                    <tr>
                        <td class="cell-mono cell-muted"><?= (int) $entry['audit_id'] ?></td>

                        <td>
                            <div class="numeric cell-nowrap"><?= View::e(Clock::short($entry['logged_at'])) ?></div>
                            <div class="cell-ago"><?= View::e(Clock::ago($entry['logged_at'])) ?></div>
                        </td>

                        <td><?= View::actionBadge((string) $entry['action_type']) ?></td>

                        <td>
                            <?php if (($entry['actor_name'] ?? null) !== null): ?>
                                <div><?= View::e($entry['actor_name']) ?></div>
                                <div class="cell-muted">user #<?= (int) $entry['actor_user_id'] ?></div>
                            <?php else: ?>
                                <span class="cell-muted"><?= View::e($entry['actor_label'] ?? 'anonymous') ?></span>
                            <?php endif; ?>
                        </td>

                        <td class="cell-muted cell-nowrap">
                            <?= View::e($entry['target_table'] ?? 'â€”') ?><?php if ($entry['target_record_id'] !== null): ?>
                                <span class="cell-mono">#<?= (int) $entry['target_record_id'] ?></span>
                            <?php endif; ?>
                        </td>

                        <td class="cell-muted cell-nowrap" title="<?= View::e($entry['action_details'] ?? '') ?>">
                            <?= View::e($entry['action_details'] ?? 'â€”') ?>
                        </td>

                        <td class="cell-mono cell-muted cell-nowrap"><?= View::e($entry['ip_address'] ?? 'â€”') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

<?php if ($capped): ?>
    <p class="notice notice--info">
        Showing the most recent <?= count($entries) ?> entries. Narrow the filter to see older ones.
    </p>
<?php endif; ?>
