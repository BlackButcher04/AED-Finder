<?php
/**
 * UC_09 Manage_User — the directory (HAS_09_02).
 *
 * Queries SYSTEM_USER joined with all three subtypes and shows role and
 * account-status badges next to every account.
 *
 * @var array<string, mixed> $user
 * @var list<array<string, mixed>> $users
 * @var string|null $term
 */

use AEDFinder\Portal\View;

$roleLabel = static fn (string $role): string => match ($role) {
    'ADMIN'  => 'Administrator',
    'STAFF'  => 'Hospital staff',
    default  => 'Public user',
};
?>
<div class="page-head">
    <div>
        <h1>Users</h1>
        <p class="page-head__sub">
            <?= count($users) ?> account<?= count($users) === 1 ? '' : 's' ?>.
            Suspending revokes access immediately and keeps every historical alert and dispatch intact.
        </p>
    </div>

    <div class="page-head__tools">
        <form method="get" action="<?= View::e(View::url('/portal/users')) ?>" class="inline-form">
            <label class="visually-hidden" for="q">Search users</label>
            <input type="search" id="q" name="q" value="<?= View::e($term ?? '') ?>"
                   placeholder="Name, email, phone or role" class="input--search">
            <button type="submit" class="btn btn--sm">Search</button>
        </form>

        <a class="btn btn--primary" href="<?= View::e(View::url('/portal/users/new')) ?>">Add user</a>
    </div>
</div>

<div class="card">
    <div class="table-wrap">
        <?php if ($users === []): ?>
            <div class="empty">
                <div class="empty__title">No accounts match</div>
                <div>Clear the search to see every user.</div>
            </div>
        <?php else: ?>
            <table class="table--users">
                <thead>
                <tr>
                    <th scope="col">Name</th>
                    <th scope="col">Role</th>
                    <th scope="col">Contact</th>
                    <th scope="col">Details</th>
                    <th scope="col">Status</th>
                    <th scope="col">Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($users as $row): ?>
                    <?php
                    $userId = (int) $row['user_id'];
                    $active = ((string) $row['account_status']) === 'ACTIVE';
                    ?>
                    <tr>
                        <td class="cell-strong">
                            <?= View::e($row['full_name']) ?>
                            <?php if ($userId === (int) $user['user_id']): ?>
                                <span class="pill">you</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="pill pill--<?= $row['user_role'] === 'ADMIN' ? 'navy' : ($row['user_role'] === 'STAFF' ? 'info' : 'muted') ?>">
                                <?= View::e($roleLabel((string) $row['user_role'])) ?>
                            </span>
                        </td>
                        <td>
                            <div><?= View::e($row['email'] ?? '—') ?></div>
                            <div class="cell-muted"><?= View::e($row['phone_number']) ?></div>
                        </td>
                        <td class="cell-muted">
                            <?php if ($row['user_role'] === 'STAFF'): ?>
                                <?= View::e($row['hospital_name'] ?? 'No hospital') ?>
                                <?php if (($row['staff_badge_no'] ?? null) !== null): ?>
                                    <div class="cell-mono"><?= View::e($row['staff_badge_no']) ?></div>
                                <?php endif; ?>
                            <?php elseif ($row['user_role'] === 'ADMIN'): ?>
                                <?= View::e($row['admin_level'] ?? 'STANDARD') ?>
                            <?php else: ?>
                                <span class="cell-muted">App user</span>
                            <?php endif; ?>
                        </td>
                        <td><?= View::accountBadge((string) $row['account_status']) ?></td>
                        <td>
                            <div class="row-actions">
                                <a class="btn btn--sm btn--quiet"
                                   href="<?= View::e(View::url('/portal/users/' . $userId . '/edit')) ?>">
                                    Edit<span class="visually-hidden"> <?= View::e($row['full_name']) ?></span>
                                </a>

                                <form method="post" class="inline-form"
                                      action="<?= View::e(View::url('/portal/users/' . $userId . '/status')) ?>">
                                    <?= View::csrfField() ?>
                                    <input type="hidden" name="account_status" value="<?= $active ? 'SUSPENDED' : 'ACTIVE' ?>">
                                    <button type="submit" class="btn btn--sm <?= $active ? 'btn--danger' : '' ?>">
                                        <?= $active ? 'Suspend' : 'Reactivate' ?>
                                        <span class="visually-hidden"> <?= View::e($row['full_name']) ?></span>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>
