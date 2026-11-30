<?php
/**
 * Authenticated shell: sidebar + content.
 *
 * @var string $content rendered page body
 * @var string $title
 * @var array<string, mixed>|null $user
 * @var list<array{type: string, message: string}> $flash
 */

use AEDFinder\Portal\View;

$user ??= null;
$flash ??= [];
$currentPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
$isAdmin = ($user['user_role'] ?? null) === 'ADMIN';

$isActive = static function (string $path) use ($currentPath): bool {
    return str_starts_with($currentPath, $path);
};

/**
 * @param string $path
 */
$navClass = static function (string $path) use ($isActive): string {
    return $isActive($path) ? 'nav__link nav__link--active' : 'nav__link';
};

/**
 * aria-current is what tells a screen reader which link is the current
 * page; the colour alone does not.
 *
 * @param string $path
 */
$ariaCurrent = static function (string $path) use ($isActive): string {
    return $isActive($path) ? ' aria-current="page"' : '';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#17365D">
    <title><?= View::e($title) ?> · AEDFinder</title>
    <link rel="stylesheet" href="<?= View::e(View::asset('portal.css')) ?>">
    <?php if ($mapAssets ?? false): ?>
        <link rel="stylesheet" href="<?= View::e(View::asset('vendor/leaflet/leaflet.css')) ?>">
    <?php endif; ?>
</head>
<body class="app">
<a class="skip-link" href="#main">Skip to content</a>

<aside class="sidebar">
    <div class="sidebar__brand">
        <span class="brand__mark" aria-hidden="true">AED</span>
        <span class="brand__text" translate="no">AEDFinder</span>
    </div>

    <nav class="nav" aria-label="Portal sections">
        <div class="nav__group">
            <div class="nav__label" aria-hidden="true">Respond</div>
            <a class="<?= View::e($navClass('/portal/alerts')) ?>"
               href="<?= View::e(View::url('/portal/alerts')) ?>"<?= $ariaCurrent('/portal/alerts') ?>>
                Alert board
            </a>
        </div>

        <div class="nav__group">
            <div class="nav__label" aria-hidden="true">Maintain</div>
            <a class="<?= View::e($navClass('/portal/aed')) ?>"
               href="<?= View::e(View::url('/portal/aed')) ?>"<?= $ariaCurrent('/portal/aed') ?>>
                AED registry
            </a>
            <?php if ($isAdmin): ?>
                <a class="<?= View::e($navClass('/portal/users')) ?>"
                   href="<?= View::e(View::url('/portal/users')) ?>"<?= $ariaCurrent('/portal/users') ?>>
                    Users
                </a>
                <a class="<?= View::e($navClass('/portal/audit')) ?>"
                   href="<?= View::e(View::url('/portal/audit')) ?>"<?= $ariaCurrent('/portal/audit') ?>>
                    Audit trail
                </a>
                <a class="<?= View::e($navClass('/portal/settings')) ?>"
                   href="<?= View::e(View::url('/portal/settings')) ?>"<?= $ariaCurrent('/portal/settings') ?>>
                    Settings
                </a>
            <?php endif; ?>
        </div>
    </nav>

    <?php if ($user !== null): ?>
        <div class="sidebar__user">
            <div class="sidebar__id">
                <div class="sidebar__name"><?= View::e($user['full_name']) ?></div>
                <div class="sidebar__role">
                    <?= View::e($user['user_role']) ?>
                    <?php if (($user['hospital_name'] ?? null) !== null): ?>
                        · <?= View::e($user['hospital_name']) ?>
                    <?php endif; ?>
                </div>
            </div>
            <form method="post" action="<?= View::e(View::url('/portal/logout')) ?>">
                <?= View::csrfField() ?>
                <button type="submit" class="btn btn--ghost btn--sm">Sign out</button>
            </form>
        </div>
    <?php endif; ?>
</aside>

<main class="main" id="main">
    <?php foreach ($flash as $message): ?>
        <div class="flash flash--<?= View::e($message['type']) ?>" role="status">
            <?= View::e($message['message']) ?>
        </div>
    <?php endforeach; ?>

    <?= $content ?>
</main>

<?php if ($mapAssets ?? false): ?>
    <script src="<?= View::e(View::asset('vendor/leaflet/leaflet.js')) ?>" defer></script>
    <script src="<?= View::e(View::asset('portal-map.js')) ?>" defer></script>
<?php endif; ?>
<script src="<?= View::e(View::asset('portal.js')) ?>" defer></script>
</body>
</html>
