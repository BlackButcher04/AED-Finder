<?php

declare(strict_types=1);

namespace AEDFinder\Support;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Timestamp rendering for the portal.
 *
 * Every DATETIME and TIMESTAMP is written in UTC (Database::connect sets
 * the session to +00:00), so the only place a zone is applied is here.
 * The zone itself comes from SYSTEM_CONFIG `app.timezone`, which means
 * an operator can move the display zone without a code change.
 */
final class Clock
{
    private static string $timezone = 'UTC';

    public static function setTimezone(string $timezone): void
    {
        // An invalid zone must not break every page; fall back to UTC.
        try {
            new DateTimeZone($timezone);
            self::$timezone = $timezone;
        } catch (Throwable) {
            self::$timezone = 'UTC';
        }
    }

    public static function timezone(): string
    {
        return self::$timezone;
    }

    /** "30 Nov 2026, 17:42" in the configured zone. */
    public static function display(?string $utc): string
    {
        $date = self::parse($utc);

        return $date === null ? '—' : $date->format('d M Y, H:i');
    }

    /** Short form for dense table cells: "30 Nov 17:42". */
    public static function short(?string $utc): string
    {
        $date = self::parse($utc);

        return $date === null ? '—' : $date->format('d M, H:i');
    }

    /**
     * "8 min ago" — the board is about elapsed time, so a relative
     * figure is more useful than a wall clock.
     */
    public static function ago(?string $utc): string
    {
        $date = self::parse($utc);

        if ($date === null) {
            return '—';
        }

        $seconds = time() - $date->getTimestamp();

        if ($seconds < 0) {
            return 'just now';
        }

        if ($seconds < 60) {
            return $seconds . 's ago';
        }

        $minutes = intdiv($seconds, 60);

        if ($minutes < 60) {
            return $minutes . ' min ago';
        }

        $hours = intdiv($minutes, 60);

        if ($hours < 24) {
            return $hours . 'h ' . ($minutes % 60) . 'm ago';
        }

        return intdiv($hours, 24) . 'd ago';
    }

    /** Day heading for grouped lists: "30 Nov 2026". */
    public static function day(?string $utc): string
    {
        $date = self::parse($utc);

        return $date === null ? '—' : $date->format('d M Y');
    }

    /** Time of day only: "18:24", for lists already grouped by day. */
    public static function time(?string $utc): string
    {
        $date = self::parse($utc);

        return $date === null ? '—' : $date->format('H:i');
    }

    /**
     * Convert a browser `<input type="datetime-local">` value to UTC.
     *
     * The control posts a wall-clock string with no zone ("2026-11-30T14:00").
     * Passing that straight to strtotime() interprets it in PHP's default
     * zone — UTC here — so a 14:00 arrival was stored as 14:00 UTC and then
     * rendered back as 22:00 in Asia/Kuala_Lumpur: an eight-hour error in a
     * clinical record. The value means "14:00 where the staff are", so it is
     * parsed in the configured display zone and normalised to UTC.
     */
    public static function toUtc(?string $localInput): ?string
    {
        if ($localInput === null || trim($localInput) === '') {
            return null;
        }

        try {
            $local = new DateTimeImmutable($localInput, new DateTimeZone(self::$timezone));

            return $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    private static function parse(?string $utc): ?DateTimeImmutable
    {
        if ($utc === null || trim($utc) === '') {
            return null;
        }

        try {
            return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone(self::$timezone));
        } catch (Throwable) {
            return null;
        }
    }
}
