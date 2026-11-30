<?php
/**
 * An error page that still looks like the product.
 *
 * @var int $status
 * @var string $message
 * @var array<string, mixed>|null $user
 */

use AEDFinder\Portal\View;
?>
<div class="page-head">
    <div>
        <h1>
            <?php
            echo match ($status) {
                403 => 'Not permitted',
                404 => 'Not found',
                405 => 'Method not allowed',
                default => 'Something went wrong',
            };
            ?>
        </h1>
        <p class="page-head__sub">Error <?= (int) $status ?></p>
    </div>
</div>

<div class="card">
    <div class="card__body">
        <p style="margin-top:0"><?= View::e($message) ?></p>

        <div class="form-actions">
            <?php if ($user !== null): ?>
                <a class="btn btn--primary" href="<?= View::e(View::url('/portal/alerts')) ?>">Back to the board</a>
            <?php else: ?>
                <a class="btn btn--primary" href="<?= View::e(View::url('/portal/login')) ?>">Sign in</a>
            <?php endif; ?>
        </div>
    </div>
</div>
