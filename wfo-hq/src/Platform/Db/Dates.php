<?php

namespace WfoHq\Platform\Db;

/**
 * DATETIME columns hold UTC.
 */
final class Dates
{
    public static function toDb(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public static function fromDb(?string $value): ?\DateTimeImmutable
    {
        if ($value === null || $value === '' || $value === '0000-00-00 00:00:00') {
            return null;
        }
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }

    public static function required(?string $value): \DateTimeImmutable
    {
        return self::fromDb($value) ?? new \DateTimeImmutable('@0');
    }
}
