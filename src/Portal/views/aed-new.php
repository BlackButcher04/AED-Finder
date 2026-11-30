<?php
/**
 * Create an AED — its own page, reached from the registry.
 *
 * @var array<string, mixed> $user
 * @var list<array<string, mixed>> $hospitals
 */

use AEDFinder\Portal\View;

?>
<div class="page-head">
    <div>
        <p class="page-head__sub">
            <a href="<?= View::e(View::url('/portal/aed')) ?>">← Back to the registry</a>
        </p>
        <h1>Add an AED</h1>
        <p class="page-head__sub">
            Coordinates place the unit for proximity matching. Use decimal degrees, WGS 84.
        </p>
    </div>
</div>

<div class="card">
    <div class="card__body">
        <form method="post" action="<?= View::e(View::url('/portal/aed/create')) ?>" data-save-guard>
            <?= View::csrfField() ?>

            <div class="form-grid form-grid--2">
                <div class="field">
                    <label for="location_name">Location name</label>
                    <input type="text" id="location_name" name="location_name"
                           placeholder="e.g. Main Library" maxlength="120" autocomplete="off" required>
                    <span class="field__hint">The name a responder will read on the board.</span>
                </div>

                <div class="field">
                    <label for="hospital_id">Hospital</label>
                    <select id="hospital_id" name="hospital_id">
                        <option value="">Shared / unassigned</option>
                        <?php foreach ($hospitals as $hospital): ?>
                            <option value="<?= (int) $hospital['hospital_id'] ?>">
                                <?= View::e($hospital['hospital_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label for="building_name">Building</label>
                    <input type="text" id="building_name" name="building_name"
                           placeholder="e.g. Sultanah Bahiyah Library" maxlength="120" autocomplete="off">
                </div>

                <div class="field">
                    <label for="building_floor">Floor / landmark</label>
                    <input type="text" id="building_floor" name="building_floor"
                           placeholder="e.g. Ground floor · Main entrance" maxlength="60" autocomplete="off">
                </div>

                <div class="field">
                    <label for="latitude">Latitude</label>
                    <input type="number" id="latitude" name="latitude" step="0.00000001"
                           min="-90" max="90" placeholder="6.46310000" inputmode="decimal"
                           autocomplete="off" required>
                </div>

                <div class="field">
                    <label for="longitude">Longitude</label>
                    <input type="number" id="longitude" name="longitude" step="0.00000001"
                           min="-180" max="180" placeholder="100.50640000" inputmode="decimal"
                           autocomplete="off" required>
                </div>

                <div class="field">
                    <label for="operational_status">Initial status</label>
                    <select id="operational_status" name="operational_status">
                        <option value="AVAILABLE">Available</option>
                        <option value="IN_USE">In use</option>
                        <option value="MAINT">Maintenance</option>
                    </select>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn btn--primary">Add AED</button>
                <a class="btn btn--quiet" href="<?= View::e(View::url('/portal/aed')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
