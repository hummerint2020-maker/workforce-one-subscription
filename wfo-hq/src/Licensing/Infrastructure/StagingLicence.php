<?php

namespace WfoHq\Licensing\Infrastructure;

use WfoHq\Licensing\Domain\LicenceLifetime;
use WfoHq\Platform\Security\Capabilities;

/**
 * Reads the staging-only short licence setting from wp-config.php (LicenceLifetime has the rule), and says on every HQ
 * screen while it is on, so it is never left on by mistake.
 */
final class StagingLicence
{
    public const CONSTANT = 'WFOHQ_STAGING_LICENCE_MINUTES';

    public static function seconds(): int
    {
        return LicenceLifetime::seconds(self::value(), wp_get_environment_type());
    }

    public static function minutes(): ?int
    {
        return LicenceLifetime::shortMinutes(self::value(), wp_get_environment_type());
    }

    public static function notice(): void
    {
        if (!current_user_can(Capabilities::MANAGE)) {
            return;
        }
        $minutes = self::minutes();
        if ($minutes !== null) {
            printf(
                '<div class="notice notice-warning"><p>%s</p></div>',
                esc_html(sprintf(
                    /* translators: %d: minutes */
                    __('Staging test: licences signed now last %d minutes instead of 7 days. Remove WFOHQ_STAGING_LICENCE_MINUTES from wp-config.php when the test is over.', 'wfo-hq'),
                    $minutes
                ))
            );
        } elseif (defined(self::CONSTANT)) {
            printf(
                '<div class="notice notice-info"><p>%s</p></div>',
                esc_html__('WFOHQ_STAGING_LICENCE_MINUTES is in wp-config.php but ignored: it works only on a staging site (WP_ENVIRONMENT_TYPE "staging") with a whole number from 5 to 1440. Licences last 7 days.', 'wfo-hq')
            );
        }
    }

    private static function value(): mixed
    {
        return defined(self::CONSTANT) ? constant(self::CONSTANT) : null;
    }
}
