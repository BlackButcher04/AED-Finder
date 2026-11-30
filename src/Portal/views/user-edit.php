<?php
/**
 * UC_09 Manage_User — create or edit an account (HAS_09_03).
 *
 * One form serves both modes. Role-specific fields live in their own
 * fieldset and are revealed by the role selector; without JavaScript all
 * three are visible and the server simply ignores the blocks that do not
 * belong to the submitted role.
 *
 * @var array<string, mixed> $user
 * @var array<string, mixed>|null $account
 * @var list<array<string, mixed>> $hospitals
 */

use AEDFinder\Portal\View;

$isEdit = $account !== null;
$action = $isEdit
    ? View::url('/portal/users/' . (int) $account['user_id'])
    : View::url('/portal/users');

$value   = static fn (string $key, string $default = ''): string
    => (string) ($account[$key] ?? $default);

$role    = (string) ($account['user_role'] ?? 'STAFF');
$status  = (string) ($account['account_status'] ?? 'ACTIVE');
?>
<div class="page-head">
    <div>
        <p class="page-head__sub">
            <a href="<?= View::e(View::url('/portal/users')) ?>">← Back to users</a>
        </p>
        <h1><?= $isEdit ? 'Edit ' . View::e($account['full_name']) : 'Add a user' ?></h1>
        <p class="page-head__sub">
            <?php if ($isEdit): ?>
                Account #<?= (int) $account['user_id'] ?> · <?= View::accountBadge($status) ?>
            <?php else: ?>
                Creates the account and its role record together, in one transaction.
            <?php endif; ?>
        </p>
    </div>
</div>

<div class="card">
    <div class="card__body">
        <form method="post" action="<?= View::e($action) ?>" data-save-guard>
            <?= View::csrfField() ?>

            <div class="form-grid form-grid--2">
                <div class="field">
                    <label for="full_name">Full name</label>
                    <input type="text" id="full_name" name="full_name" value="<?= View::e($value('full_name')) ?>"
                           maxlength="100" autocomplete="off" required>
                </div>

                <div class="field">
                    <label for="email">Email</label>
                    <input type="email" id="email" name="email" value="<?= View::e($value('email')) ?>"
                           maxlength="100" spellcheck="false" autocapitalize="none" autocomplete="off" required>
                </div>

                <div class="field">
                    <label for="phone_number">Phone number</label>
                    <input type="tel" id="phone_number" name="phone_number" value="<?= View::e($value('phone_number')) ?>"
                           maxlength="20" autocomplete="off" required>
                </div>

                <?php if (!$isEdit): ?>
                    <div class="field">
                        <label for="password">Initial password</label>
                        <input type="password" id="password" name="password" autocomplete="new-password" required minlength="8">
                        <span class="field__hint">At least 8 characters. Hashed with bcrypt.</span>
                    </div>
                <?php endif; ?>

                <div class="field">
                    <label for="user_role">Role</label>
                    <select id="user_role" name="user_role" data-role-select>
                        <?php foreach (['PUBLIC' => 'Public user', 'STAFF' => 'Hospital staff', 'ADMIN' => 'Administrator'] as $key => $label): ?>
                            <option value="<?= View::e($key) ?>" <?= $role === $key ? 'selected' : '' ?>>
                                <?= View::e($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <span class="field__hint">Changing the role moves the account between role records.</span>
                </div>

                <div class="field">
                    <label for="account_status">Account status</label>
                    <select id="account_status" name="account_status">
                        <?php foreach (['ACTIVE' => 'Active', 'SUSPENDED' => 'Suspended'] as $key => $label): ?>
                            <option value="<?= View::e($key) ?>" <?= $status === $key ? 'selected' : '' ?>>
                                <?= View::e($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <span class="field__hint">Suspended accounts keep their history but cannot sign in.</span>
                </div>
            </div>

            <fieldset class="role-fields" data-role-group="STAFF">
                <legend>Hospital staff details</legend>
                <div class="form-grid form-grid--2">
                    <div class="field">
                        <label for="hospital_id">Hospital</label>
                        <select id="hospital_id" name="hospital_id">
                            <option value="">Choose a hospital</option>
                            <?php foreach ($hospitals as $hospital): ?>
                                <option value="<?= (int) $hospital['hospital_id'] ?>"
                                    <?= (int) ($account['hospital_id'] ?? 0) === (int) $hospital['hospital_id'] ? 'selected' : '' ?>>
                                    <?= View::e($hospital['hospital_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field">
                        <label for="staff_badge_no">Staff badge number</label>
                        <input type="text" id="staff_badge_no" name="staff_badge_no"
                               value="<?= View::e($value('staff_badge_no')) ?>" maxlength="30" autocomplete="off">
                    </div>

                    <div class="field">
                        <label for="department">Department</label>
                        <input type="text" id="department" name="department"
                               value="<?= View::e($value('department')) ?>" maxlength="60" autocomplete="off">
                    </div>

                    <div class="field">
                        <label for="shift_status">Shift status</label>
                        <select id="shift_status" name="shift_status">
                            <?php foreach (['ON' => 'On shift', 'OFF' => 'Off shift'] as $key => $label): ?>
                                <option value="<?= View::e($key) ?>" <?= $value('shift_status', 'ON') === $key ? 'selected' : '' ?>>
                                    <?= View::e($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </fieldset>

            <fieldset class="role-fields" data-role-group="ADMIN">
                <legend>Administrator details</legend>
                <div class="form-grid form-grid--2">
                    <div class="field">
                        <label for="admin_level">Admin level</label>
                        <input type="text" id="admin_level" name="admin_level"
                               value="<?= View::e($value('admin_level', 'STANDARD')) ?>" maxlength="30" autocomplete="off">
                    </div>

                    <div class="field">
                        <label for="access_scope">Access scope</label>
                        <input type="text" id="access_scope" name="access_scope"
                               value="<?= View::e($value('access_scope')) ?>" maxlength="60" autocomplete="off">
                    </div>
                </div>
            </fieldset>

            <fieldset class="role-fields" data-role-group="PUBLIC">
                <legend>Public user details</legend>
                <div class="form-grid form-grid--2">
                    <div class="field">
                        <label for="emergency_contact">Emergency contact</label>
                        <input type="text" id="emergency_contact" name="emergency_contact"
                               value="<?= View::e($value('emergency_contact')) ?>" maxlength="20" autocomplete="off">
                    </div>

                    <div class="field">
                        <label for="blood_type">Blood type</label>
                        <input type="text" id="blood_type" name="blood_type"
                               value="<?= View::e($value('blood_type')) ?>" maxlength="5" autocomplete="off">
                    </div>

                    <div class="field">
                        <label for="medical_notes">Medical notes</label>
                        <textarea id="medical_notes" name="medical_notes" maxlength="1000"><?= View::e($value('medical_notes')) ?></textarea>
                    </div>
                </div>
            </fieldset>

            <div class="form-actions">
                <button type="submit" class="btn btn--primary"><?= $isEdit ? 'Save changes' : 'Create user' ?></button>
                <a class="btn btn--quiet" href="<?= View::e(View::url('/portal/users')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php if ($isEdit): ?>
    <div class="card">
        <div class="card__head">
            <h2>Reset password</h2>
        </div>
        <div class="card__body">
            <form method="post" action="<?= View::e(View::url('/portal/users/' . (int) $account['user_id'] . '/password')) ?>">
                <?= View::csrfField() ?>
                <div class="form-grid form-grid--2">
                    <div class="field">
                        <label for="new_password">New password</label>
                        <input type="password" id="new_password" name="new_password" autocomplete="new-password"
                               minlength="8" required>
                        <span class="field__hint">
                            For a locked-out account (A2). Resetting also revokes existing sessions and tokens.
                        </span>
                    </div>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn--quiet">Reset password</button>
                </div>
            </form>

            <form method="post" action="<?= View::e(View::url('/portal/users/' . (int) $account['user_id'] . '/status')) ?>"
                  class="danger-zone">
                <?= View::csrfField() ?>
                <input type="hidden" name="account_status" value="<?= $status === 'ACTIVE' ? 'SUSPENDED' : 'ACTIVE' ?>">
                <button type="submit" class="btn btn--sm <?= $status === 'ACTIVE' ? 'btn--danger' : '' ?>">
                    <?= $status === 'ACTIVE' ? 'Suspend this account' : 'Reactivate this account' ?>
                </button>
            </form>
        </div>
    </div>
<?php endif; ?>
