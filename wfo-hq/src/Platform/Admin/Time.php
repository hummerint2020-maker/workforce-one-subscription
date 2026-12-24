<?php

namespace WfoHq\Platform\Admin;

/**
 * Stored times are UTC; screens show and read the site's time (Cairo).
 */
final class Time
{
    /** The same zone as Subscriptions\Domain\BillingPeriod::ZONE (Platform does not depend on a module). */
    public const BILLING_ZONE = 'Africa/Cairo';

    public static function show(?string $utc, string $format = 'Y-m-d H:i'): string
    {
        if ($utc === null || $utc === '') {
            return '—';
        }
        $date = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
        return $date->setTimezone(wp_timezone())->format($format);
    }

    /**
     * The day of a billing boundary or due date. Billing days are Cairo days (Subscriptions\Domain\BillingPeriod::ZONE)
     * whatever time zone this WordPress shows, so a period that starts at 00:00 Cairo never shows as the day before.
     */
    public static function day(?string $utc): string
    {
        if ($utc === null || $utc === '') {
            return '—';
        }
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(self::BILLING_ZONE))->format('Y-m-d');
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
