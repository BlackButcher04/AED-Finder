<?php
/**
 * SYSTEM_CONFIG administration — one group at a time.
 *
 * Clicking a group above shows only that group's form. The selection is a
 * URL parameter, not a CSS toggle, so it survives a reload and works with
 * JavaScript disabled; each form still saves independently.
 *
 * Field names are positional (cfg_keys[n] / cfg_fields[n]) because PHP
 * rewrites dots in incoming form names: cfg[aed.source_mode] would arrive
 * as "aed_source_mode" and quietly match nothing.
 *
 * @var array<string, mixed> $user
 * @var array<string, list<array{key: string, value: ?string, type: string, public: bool, description: ?string, updated_at: ?string}>> $catalogue
 * @var string $active
 */

use AEDFinder\Portal\View;

$groupTitles = [
    'APP'        => 'Application',
    'API'        => 'API and rate limiting',
    'AED_SOURCE' => 'AED data source',
    'MAP'        => 'Map',
    'NOTIFY'     => 'Notification',
    'SECURITY'   => 'Security',
    'DEMO'       => 'Demonstration only',
];

$groupBlurbs = [
    'APP'        => 'Identity and display settings shared by the portal and the app.',
    'API'        => 'How the Android client talks to this server. Public rows are served by GET /api/bootstrap.',
    'AED_SOURCE' => 'Who owns the AED registry. MANUAL keeps hospital-entered rows authoritative; HYBRID also pulls from an upstream API and never overwrites a manual row.',
    'MAP'        => 'Tile source for the map. OpenStreetMap needs no key and no billing.',
    'NOTIFY'     => 'Fallback contact and the optional SMS channel, which stays off.',
    'SECURITY'   => 'Session lifetime and login lockout.',
    'DEMO'       => 'Toggles used only while rehearsing. Leave false in anything presented.',
];

$rows = $catalogue[$active] ?? [];
$index = 0;
?>
<div class="page-head">
    <div>
        <h1>System settings</h1>
        <p class="page-head__sub">
            Stored in <code>SYSTEM_CONFIG</code>, not in files. Each save writes a
            <code>CONFIG_UPDATED</code> row to the audit trail.
        </p>
    </div>
</div>

<nav class="tabs" aria-label="Settings groups">
    <?php foreach ($catalogue as $group => $groupRows): ?>
        <?php $isActive = $group === $active; ?>
        <a class="tabs__tab<?= $isActive ? ' tabs__tab--active' : '' ?>"
           href="<?= View::e(View::url('/portal/settings?group=' . rawurlencode($group))) ?>"
           <?= $isActive ? 'aria-current="page"' : '' ?>>
            <?= View::e($groupTitles[$group] ?? $group) ?>
            <span class="tabs__count"><?= count($groupRows) ?></span>
        </a>
    <?php endforeach; ?>
</nav>

<form method="post" action="<?= View::e(View::url('/portal/settings')) ?>"
      class="card" data-save-guard>
    <?= View::csrfField() ?>
    <input type="hidden" name="group" value="<?= View::e($active) ?>">

    <div class="card__head">
        <h2><?= View::e($groupTitles[$active] ?? $active) ?></h2>
        <button type="submit" class="btn btn--sm btn--primary">
            Save <?= View::e($groupTitles[$active] ?? $active) ?>
        </button>
    </div>

    <div class="card__body">
        <?php if (isset($groupBlurbs[$active])): ?>
            <p class="cell-muted" style="margin-top:0"><?= View::e($groupBlurbs[$active]) ?></p>
        <?php endif; ?>

        <div class="settings-fields">
            <?php foreach ($rows as $row): ?>
                <?php
                $fieldId   = 'cfg-' . $index;
                $inputName = 'cfg_fields[' . $index . ']';
                ?>
                <input type="hidden" name="cfg_keys[<?= $index ?>]" value="<?= View::e($row['key']) ?>">

                <div class="field">
                    <label for="<?= View::e($fieldId) ?>">
                        <span class="cell-mono"><?= View::e($row['key']) ?></span>
                        <span class="pill"><?= View::e($row['type']) ?></span>
                        <?php if ($row['public']): ?>
                            <span class="pill">public</span>
                        <?php endif; ?>
                    </label>

                    <?php if ($row['type'] === 'BOOL'): ?>
                        <select id="<?= View::e($fieldId) ?>" name="<?= View::e($inputName) ?>">
                            <option value="true" <?= $row['value'] === 'true' || $row['value'] === '1' ? 'selected' : '' ?>>Enabled</option>
                            <option value="false" <?= $row['value'] !== 'true' && $row['value'] !== '1' ? 'selected' : '' ?>>Disabled</option>
                        </select>
                    <?php elseif ($row['type'] === 'SECRET'): ?>
                        <input type="password" id="<?= View::e($fieldId) ?>" name="<?= View::e($inputName) ?>"
                               value="" autocomplete="new-password"
                               placeholder="<?= $row['value'] === '__SET__' ? 'Stored — leave blank to keep' : 'Not set' ?>">
                        <span class="field__hint">
                            Encrypted at rest. The portal never shows the stored value back.
                        </span>
                    <?php elseif ($row['type'] === 'INT'): ?>
                        <input type="number" id="<?= View::e($fieldId) ?>" name="<?= View::e($inputName) ?>"
                               value="<?= View::e($row['value'] ?? '') ?>" step="1"
                               inputmode="numeric" autocomplete="off">
                    <?php else: ?>
                        <input type="text" id="<?= View::e($fieldId) ?>" name="<?= View::e($inputName) ?>"
                               value="<?= View::e($row['value'] ?? '') ?>"
                               spellcheck="false" autocomplete="off">
                    <?php endif; ?>

                    <?php if ($row['description'] !== null): ?>
                        <span class="field__hint"><?= View::e($row['description']) ?></span>
                    <?php endif; ?>
                </div>

                <?php $index++; ?>
            <?php endforeach; ?>
        </div>
    </div>
</form>
