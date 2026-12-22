<?php

namespace WfoHq\Platform\Migrations;

/**
 * The schema version the code expects. LATEST equals the highest file in wfo-hq/migrations/
 * (tests/check_boundaries.py and a unit test check that).
 */
final class Migrations
{
    public const LATEST = 17;

    public const VERSION_OPTION = 'wfohq_db_version';

    public const ERROR_OPTION = 'wfohq_migration_error';

    public static function storedVersion(): int
    {
        return (int) get_option(self::VERSION_OPTION, 0);
    }

    public static function isCurrent(): bool
    {
        return self::storedVersion() === self::LATEST;
    }

    public static function dir(): string
    {
        return dirname(__DIR__, 3) . '/migrations';
    }
}
