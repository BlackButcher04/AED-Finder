<?php
/**
 * UC_08 HAS_08_03 — edit an existing AED station.
 *
 * The list offers a status-only quick change; this page is the full edit:
 * name, floor, coordinates, hospital and status together, which is what
 * the use case specifies.
 *
 * @var array<string, mixed> $user
 * @var array<string, mixed> $aed
 * @var list<array<string, mixed>> $hospitals
 */

use AEDFinder\Portal\View;
use AEDFinder\Support\Clock;

$aedId = (int) $aed['aed_id'];
?>
<div class="page-head">
    <div>
        <p class="page-head__sub">
            <a href="<?= View::e(View::url('/portal/aed')) ?>">← Back to the registry</a>
        </p>
        <h1>Edit <?= View::e($aed['location_name']) ?></h1>
        <p class="page-head__sub">
            AED #<?= $aedId ?> · last updated <?= View::e(Clock::short($aed['updated_at'] ?? null)) ?>
            <?php if ((int) ($aed['is_active'] ?? 1) !== 1): ?>
                · <span class="badge badge--closed">Retired</span>
            <?php endif; ?>
        </p>
    </div>
</div>

<div class="card">
    <div class="card__body">
        <form method="post" action="<?= View::e(View::url('/portal/aed/' . $aedId)) ?>" data-save-guard>
            <?= View::csrfField() ?>

            <div class="form-grid form-grid--2">
                <div class="field">
                    <label for="location_name">Location name</label>
                    <input type="text" id="location_name" name="location_name"
                           value="<?= View::e($aed['location_name']) ?>"
                           maxlength="120" autocomplete="off" required>
                </div>

                <div class="field">
                    <label for="hospital_id">Hospital</label>
                    <select id="hospital_id" name="hospital_id">
                        <option value="">Shared / unassigned</option>
                        <?php foreach ($hospitals as $hospital): ?>
                            <option value="<?= (int) $hospital['hospital_id'] ?>"
                                <?= (int) ($aed['hospital_id'] ?? 0) === (int) $hospital['hospital_id'] ? 'selected' : '' ?>>
                                <?= View::e($hospital['hospital_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label for="building_name">Building</label>
                    <input type="text" id="building_name" name="building_name"
                           value="<?= View::e($aed['building_name'] ?? '') ?>"
                           maxlength="120" autocomplete="off">
                </div>

                <div class="field">
                    <label for="building_floor">Floor / landmark</label>
                    <input type="text" id="building_floor" name="building_floor"
                           value="<?= View::e($aed['building_floor'] ?? '') ?>"
                           maxlength="60" autocomplete="off">
                </div>

                <div class="field">
                    <label for="latitude">Latitude</label>
                    <input type="number" id="latitude" name="latitude"
                           value="<?= View::e(number_format((float) $aed['latitude'], 8, '.', '')) ?>"
                           step="0.00000001" min="-90" max="90" inputmode="decimal"
                           autocomplete="off" required>
                    <span class="field__hint">Decimal degrees, WGS 84. Range -90 to 90.</span>
                </div>

                <div class="field">
                    <label for="longitude">Longitude</label>
                    <input type="number" id="longitude" name="longitude"
                           value="<?= View::e(number_format((float) $aed['longitude'], 8, '.', '')) ?>"
                           step="0.00000001" min="-180" max="180" inputmode="decimal"
                           autocomplete="off" required>
                    <span class="field__hint">Range -180 to 180.</span>
                </div>

                <div class="field">
                    <label for="operational_status">Operational status</label>
                    <select id="operational_status" name="operational_status">
                        <?php foreach (['AVAILABLE' => 'Available', 'IN_USE' => 'In use', 'MAINT' => 'Maintenance'] as $value => $label): ?>
                            <option value="<?= View::e($value) ?>"
                                <?= $aed['operational_status'] === $value ? 'selected' : '' ?>>
                                <?= View::e($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <span class="field__hint">Maintenance units are excluded from SOS matching.</span>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn btn--primary">Save changes</button>
                <a class="btn btn--quiet" href="<?= View::e(View::url('/portal/aed')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
