<?php

declare(strict_types=1);

namespace AEDFinder\Portal;

/**
 * Template rendering with escaping that is not optional.
 *
 * Every dynamic value in a view goes through e(). The one deliberately
 * raw output is the CSRF hidden field, which View builds itself.
 */
final class View
{
    private static string $base = '';

    /**
     * Application base path, so links work both at a domain root and in a
     * subdirectory: /aedfinder/portal/alerts and /portal/alerts both
     * resolve without hardcoding either.
     */
    public static function setBase(string $base): void
    {
        self::$base = rtrim($base, '/');
    }

    public static function url(string $path): string
    {
        $path = '/' . ltrim($path, '/');

        return self::$base . $path;
    }

    public static function asset(string $path): string
    {
        return self::$base . '/assets/' . ltrim($path, '/');
    }

    public static function e(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Render a page inside the shared layout.
     *
     * The data is extracted for the layout as well as the page: the
     * layout needs $user and $flash to draw the sidebar and messages, and
     * a layout that silently receives neither renders a signed-in page
     * with no navigation.
     *
     * @param array<string, mixed> $data
     */
    public static function page(string $template, array $data, string $title): void
    {
        $content = self::capture($template, $data);

        extract($data + ['title' => $title, 'content' => $content], EXTR_SKIP);

        require __DIR__ . '/views/layout.php';
    }

    /**
     * Render a page with no chrome, for login.
     *
     * @param array<string, mixed> $data
     */
    public static function bare(string $template, array $data, string $title): void
    {
        $content = self::capture($template, $data);

        extract($data + ['title' => $title, 'content' => $content], EXTR_SKIP);

        require __DIR__ . '/views/layout-bare.php';
    }

    /** @param array<string, mixed> $data */
    private static function capture(string $template, array $data): string
    {
        $path = __DIR__ . '/views/' . $template . '.php';

        if (!is_file($path)) {
            throw new \RuntimeException("View not found: {$template}");
        }

        extract($data, EXTR_SKIP);

        ob_start();
        require $path;

        return (string) ob_get_clean();
    }

    public static function csrfField(): string
    {
        return '<input type="hidden" name="_csrf" value="' . self::e(Session::csrfToken()) . '">';
    }

    /** Status badge: colour is never the only signal — the label is there too. */
    public static function statusBadge(string $status): string
    {
        $map = [
            'PENDING'   => ['pending', 'Pending'],
            'ACTIVE'    => ['active', 'Active'],
            'CLOSED'    => ['closed', 'Closed'],
            'AVAILABLE' => ['available', 'Available'],
            'IN_USE'    => ['in-use', 'In use'],
            'MAINT'     => ['maint', 'Maintenance'],
            // Dispatch-log states. Without these the badge fell back to the
            // raw enum, so rows read "ARRIVED" next to "Closed".
            'DISPATCHED' => ['active', 'Dispatched'],
            'EN_ROUTE'   => ['active', 'En route'],
            'ARRIVED'    => ['available', 'Arrived'],
        ];

        [$class, $label] = $map[$status] ?? ['closed', $status];

        return '<span class="badge badge--' . self::e($class) . '">' . self::e($label) . '</span>';
    }

    /**
     * Render a map container plus its data payload.
     *
     * The payload is embedded as an escaped attribute rather than inline
     * JavaScript: portal-map.js reads it, so the page needs no inline
     * script and the data cannot break out into markup.
     *
     * @param array<string, mixed> $payload
     */
    public static function mapBox(string $id, array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);

        if ($json === false) {
            return '';
        }

        $json = htmlspecialchars($json, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        ob_start();
        require __DIR__ . '/views/partials/map.php';

        return (string) ob_get_clean();
    }

    /** Account state, with the text label always present. */
    public static function accountBadge(string $status): string
    {
        $active = $status === 'ACTIVE';

        return '<span class="badge badge--' . ($active ? 'available' : 'maint') . '">'
            . self::e($active ? 'Active' : 'Suspended')
            . '</span>';
    }

    /**
     * Audit action badge, tinted by category.
     *
     * A log page is scanned, not read: grouping the 13 action types into
     * six visual families lets the eye find "denied" and "failed" without
     * reading every row. The label is still the action name, so the tint
     * is an aid and not the signal.
     */
    public static function actionBadge(string $action): string
    {
        $tone = match (true) {
            $action === 'AUTH_FAILED', $action === 'ACCESS_DENIED' => 'danger',
            $action === 'AUTH_SUCCESS'                            => 'success',
            str_starts_with($action, 'ALERT_'),
            str_starts_with($action, 'LOCATION_')                 => 'info',
            str_starts_with($action, 'DISPATCH_')                 => 'warn',
            str_starts_with($action, 'CONFIG_')                   => 'navy',
            default                                               => 'muted',
        };

        return '<span class="pill pill--' . $tone . '">' . self::e($action) . '</span>';
    }
}
