<?php

namespace WfoHq\Licensing\Infrastructure;

use WfoHq\Licensing\Application\LicensingSettings;

/**
 * Grace and suspension days from options (placeholders until Ahmed decides; PLAN.md open questions).
 */
final class SettingsReader implements LicensingSettings
{
    public function graceDays(): int
    {
        return self::days('wfohq_grace_days', 7);
    }

    public function suspendDays(): int
    {
        return self::days('wfohq_suspend_days', 30);
    }

    private static function days(string $option, int $default): int
    {
        $value = get_option($option, $default);
        return is_numeric($value) ? max(0, min(365, (int) $value)) : $default;
    }
}
