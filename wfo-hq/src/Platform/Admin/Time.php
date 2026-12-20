<?php

namespace WfoHq\Platform\Admin;

/**
 * Stored times are UTC; screens show and read the site's time (Cairo).
 */
final class Time
{
    public static function show(?string $utc, string $format = 'Y-m-d H:i'): string
    {
        if ($utc === null || $utc === '') {
            return '—';
        }
        $date = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
        return $date->setTimezone(wp_timezone())->format($format);
    }

    /** A form's local date/time ("2027-01-31" or "2027-01-31T10:00") → UTC, or null when empty or invalid. */
    public static function localToUtc(string $local): ?\DateTimeImmutable
    {
        $local = trim($local);
        if ($local === '') {
            return null;
        }
        foreach (['Y-m-d\TH:i', 'Y-m-d H:i', 'Y-m-d'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $local, wp_timezone());
            if ($date !== false) {
                return $date->setTimezone(new \DateTimeZone('UTC'));
            }
        }
        return null;
    }

    /** UTC → the value of an <input type="datetime-local">. */
    public static function forInput(\DateTimeImmutable $utc): string
    {
        return $utc->setTimezone(wp_timezone())->format('Y-m-d\TH:i');
    }
}
