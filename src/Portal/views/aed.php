<?php
/**
 * UC_08 Manage_Location — the AED registry (list).
 *
 * Creating a unit lives at /portal/aed/new. A ten-field form stacked
 * under the table made both the list and the form harder to use.
 *
 * @var array<string, mixed> $user
 * @var list<array<string, mixed>> $aeds
 * @var bool $isAdmin
 */

use AEDFinder\Portal\View;
use AEDFinder\Support\Clock;

?>
<div class="page-head">
    <div>
        <h1>AED registry</h1>
        <p class="page-head__sub">
            Every available unit is eligible for automatic matching on an SOS. Maintenance units are excluded.
        </p>
    </div>

    <?php if ($isAdmin): ?>
        <a class="btn btn--primary" href="<?= View::e(View::url('/portal/aed/new')) ?>">Add AED</a>
    <?php endif; ?>
</div>

<div class="card">
    <div class="card__head">
        <h2><?= count($aeds) ?> unit<?= count($aeds) === 1 ? '' : 's' ?></h2>
    </div>

    <div class="table-wrap">
        <?php if ($aeds === []): ?>
            <div class="empty">
                <div class="empty__title">No AEDs registered</div>
                <div>
                    <?php if ($isAdmin): ?>
                        <a href="<?= View::e(View::url('/portal/aed/new')) ?>">Add the first unit</a>.
                    <?php else: ?>
                        An administrator can add units.
                    <?php endif; ?>
                </div>
            </div>
        <?php else: ?>
            <table class="table--aed">
                <thead>
                <tr>
                    <th scope="col">Location</th>
                    <th scope="col">Building / floor</th>
                    <th scope="col">Coordinates</th>
                    <th scope="col">Hospital</th>
                    <th scope="col">Source</th>
                    <th scope="col">Updated</th>
                    <th scope="col">Status</th>
                    <?php if ($isAdmin): ?>
                        <th scope="col">Change status</th>
                        <th scope="col">Actions</th>
                    <?php endif; ?>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($aeds as $aed): ?>
                    <tr>
                        <td class="cell-strong">
                            <?= View::e($aed['location_name']) ?>
                            <?php if ((int) ($aed['is_active'] ?? 1) !== 1): ?>
                                <span class="badge badge--closed">Retired</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div><?= View::e($aed['building_name'] ?? '—') ?></div>
                            <?php if (($aed['building_floor'] ?? null) !== null): ?>
                                <div class="cell-muted"><?= View::e($aed['building_floor']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="cell-mono cell-coords">
                            <?= View::e(number_format((float) $aed['latitude'], 5)) ?>,
                            <?= View::e(number_format((float) $aed['longitude'], 5)) ?>
                        </td>
                        <td class="cell-muted"><?= View::e($aed['hospital_name'] ?? 'Shared') ?></td>
                        <td><span class="pill"><?= View::e($aed['source']) ?></span></td>
                        <td class="cell-muted"><?= View::e(Clock::short($aed['updated_at'])) ?></td>
                        <td><?= View::statusBadge((string) $aed['operational_status']) ?></td>

                        <?php if ($isAdmin): ?>
                            <td>
                                <?php // data-status-guard: portal.js holds Save disabled until this row's value changes. ?>
                                <form method="post" class="inline-form"
                                      action="<?= View::e(View::url('/portal/aed/' . (int) $aed['aed_id'] . '/status')) ?>"
                                      data-status-guard
                                      data-confirm-status="MAINT"
                                      data-confirm="Take this AED out of service? It will stop matching new SOS alerts.">
                                    <?= View::csrfField() ?>
                                    <label class="visually-hidden" for="status-<?= (int) $aed['aed_id'] ?>">
                                        Status for <?= View::e($aed['location_name']) ?>
                                    </label>
                                    <select id="status-<?= (int) $aed['aed_id'] ?>" name="operational_status">
                                        <?php foreach (['AVAILABLE' => 'Available', 'IN_USE' => 'In use', 'MAINT' => 'Maintenance'] as $value => $label): ?>
                                            <option value="<?= View::e($value) ?>"
                                                <?= $aed['operational_status'] === $value ? 'selected' : '' ?>>
                                                <?= View::e($label) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="btn btn--sm">Save</button>
                                </form>
                            </td>

                            <td>
                                <div class="row-actions">
                                    <a class="btn btn--sm btn--quiet"
                                       href="<?= View::e(View::url('/portal/aed/' . (int) $aed['aed_id'] . '/edit')) ?>">
                                        Edit<span class="visually-hidden"> <?= View::e($aed['location_name']) ?></span>
                                    </a>

                                    <?php $isActive = (int) ($aed['is_active'] ?? 1) === 1; ?>
                                    <form method="post" class="inline-form"
                                          action="<?= View::e(View::url('/portal/aed/' . (int) $aed['aed_id'] . ($isActive ? '/retire' : '/restore'))) ?>">
                                        <?= View::csrfField() ?>
                                        <button type="submit" class="btn btn--sm <?= $isActive ? 'btn--danger' : '' ?>">
                                            <?= $isActive ? 'Retire' : 'Restore' ?>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>
