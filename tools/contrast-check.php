<?php

declare(strict_types=1);

/**
 * WCAG contrast audit for the portal palette.
 *
 *   php tools/contrast-check.php
 *
 * BUILD_PLAN Appendix A flags the pending-alert banner — #DC2626 on
 * #FEF2F2 — as "around 4.5:1, verify it", and a status colour that fails
 * AA is the one accessibility claim in the report that can be checked in
 * ten seconds by anyone with the file open. This script computes the real
 * ratios from the tokens in public/assets/portal.css.
 *
 * Thresholds: 4.5:1 for normal text, 3:1 for large text and UI borders
 * (WCAG 2.1 AA, 1.4.3 and 1.4.11).
 */

const AA_TEXT  = 4.5;
const AA_LARGE = 3.0;

/**
 * Pair label => [foreground, background, threshold].
 *
 * @var array<string, array{0: string, 1: string, 2: float}>
 */
$pairs = [
    'body text on card'                => ['#1E293B', '#FFFFFF', AA_TEXT],
    'muted text on card'               => ['#475569', '#FFFFFF', AA_TEXT],
    'muted text on canvas'             => ['#475569', '#F8FAFC', AA_TEXT],
    'muted text on table header'       => ['#475569', '#F1F5F9', AA_TEXT],
    'heading on card'                  => ['#1E293B', '#FFFFFF', AA_TEXT],
    'sidebar link on navy'             => ['#FFFFFF', '#17365D', AA_TEXT],
    'sidebar role (alpha .72) on navy' => ['#B9C3D2', '#17365D', AA_TEXT],
    'button text on action blue'       => ['#FFFFFF', '#2563EB', AA_TEXT],
    'button text on brand navy'        => ['#FFFFFF', '#17365D', AA_TEXT],
    'pending badge on tint'            => ['#B91C1C', '#FEF2F2', AA_TEXT],
    'active badge text on tint'        => ['#92400E', '#FFFBEB', AA_TEXT],
    'available badge on tint'          => ['#047857', '#ECFDF5', AA_TEXT],
    'closed badge on grey'             => ['#475569', '#F1F5F9', AA_TEXT],
    'banner body on pending tint'      => ['#7F1D1D', '#FEF2F2', AA_TEXT],
    'white on emergency red (flagged)' => ['#FFFFFF', '#DC2626', AA_TEXT],
    'white on emergency strong'        => ['#FFFFFF', '#B91C1C', AA_TEXT],
    'link blue on card'                => ['#2563EB', '#FFFFFF', AA_TEXT],
    'notice text on info tint'         => ['#1E40AF', '#EFF6FF', AA_TEXT],
    'log pill (info) on tint'          => ['#1D4ED8', '#EFF6FF', AA_TEXT],
    'log pill (navy) on grey'          => ['#17365D', '#EEF2F7', AA_TEXT],
    'queue meta text on card'          => ['#475569', '#FFFFFF', AA_TEXT],
    'queue id red on card'             => ['#B91C1C', '#FFFFFF', AA_TEXT],
    'input border vs surface (UI)'     => ['#64748B', '#FFFFFF', AA_LARGE],
    'input border vs canvas (UI)'      => ['#64748B', '#F8FAFC', AA_LARGE],
];

function channel(float $c): float
{
    return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
}

function luminance(string $hex): float
{
    $hex = ltrim($hex, '#');

    if (strlen($hex) !== 6) {
        throw new RuntimeException('Expected a 6-digit hex colour, got ' . $hex);
    }

    $r = hexdec(substr($hex, 0, 2)) / 255;
    $g = hexdec(substr($hex, 2, 2)) / 255;
    $b = hexdec(substr($hex, 4, 2)) / 255;

    return 0.2126 * channel($r) + 0.7152 * channel($g) + 0.0722 * channel($b);
}

function contrast(string $fg, string $bg): float
{
    $a = luminance($fg);
    $b = luminance($bg);

    $lighter = max($a, $b);
    $darker  = min($a, $b);

    return ($lighter + 0.05) / ($darker + 0.05);
}

$failures = 0;

printf("%-34s %-9s %-9s %6s  %s\n", 'pair', 'foreground', 'background', 'ratio', 'verdict');
echo str_repeat('-', 78), "\n";

foreach ($pairs as $label => [$fg, $bg, $threshold]) {
    $ratio = contrast($fg, $bg);
    $ok    = $ratio >= $threshold;

    if (!$ok) {
        $failures++;
    }

    printf(
        "%-34s %-9s %-9s %6.2f  %s\n",
        $label,
        $fg,
        $bg,
        $ratio,
        $ok ? 'PASS' : 'FAIL (needs ' . $threshold . ')'
    );
}

echo "\n";

if ($failures > 0) {
    printf("%d pair(s) below the WCAG AA threshold.\n", $failures);
    exit(1);
}

echo "Every pair meets WCAG AA.\n";
exit(0);
