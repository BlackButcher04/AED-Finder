<?php
/**
 * Unauthenticated shell, for the login page only.
 *
 * @var string $content
 * @var string $title
 * @var list<array{type: string, message: string}> $flash
 */

use AEDFinder\Portal\View;

$flash ??= [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= View::e($title) ?> · AEDFinder</title>
    <link rel="stylesheet" href="<?= View::e(View::asset('portal.css')) ?>">
</head>
<body class="auth">
<main class="auth__card">
    <div class="auth__brand">
        <span class="brand__mark" aria-hidden="true">AED</span>
        <span class="brand__text">AEDFinder</span>
    </div>

    <?php foreach ($flash as $message): ?>
        <div class="flash flash--<?= View::e($message['type']) ?>" role="status">
            <?= View::e($message['message']) ?>
        </div>
    <?php endforeach; ?>

    <?= $content ?>
</main>
</body>
</html>
