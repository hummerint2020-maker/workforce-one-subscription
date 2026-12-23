<?php

namespace WfoHq\Licensing\Domain;

/**
 * How long a signed licence lasts (PLAN.md 9.3; owner's choice, Dec 23 2026).
 *
 * Always 7 days, except on a staging HQ that asks for short licences, so that an HQ outage can be tested in minutes
 * instead of a week. Short licences need both: WFOHQ_STAGING_LICENCE_MINUTES set to a whole number from 5 to 1440,
 * and WordPress's environment type set to "staging" (WP_ENVIRONMENT_TYPE). On a production HQ the constant is ignored.
 */
final class LicenceLifetime
{
    public const DEFAULT_SECONDS = 7 * 86400;
    public const MIN_MINUTES = 5;
    public const MAX_MINUTES = 1440;

    /**
     * @param mixed $minutes the constant's value, or null when it is not defined
     * @return int seconds
     */
    public static function seconds(mixed $minutes, string $environmentType): int
    {
        $short = self::shortMinutes($minutes, $environmentType);
        return $short === null ? self::DEFAULT_SECONDS : $short * 60;
    }

    /** The short lifetime in minutes when it applies, else null. */
    public static function shortMinutes(mixed $minutes, string $environmentType): ?int
    {
        if ($environmentType !== 'staging' || !is_int($minutes)) {
            return null;
        }
        return $minutes >= self::MIN_MINUTES && $minutes <= self::MAX_MINUTES ? $minutes : null;
    }
}
