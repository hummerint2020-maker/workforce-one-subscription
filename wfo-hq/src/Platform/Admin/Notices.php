<?php

namespace WfoHq\Platform\Admin;

use WfoHq\Platform\Migrations\Migrations;
use WfoHq\Platform\Security\Capabilities;

/**
 * Admin notices about HQ's own health: a failed migration, a database newer than the code,
 * and nobody holding the HQ capability (after activation from WP-CLI).
 */
final class Notices
{
    public static function render(): void
    {
        if (current_user_can(Capabilities::MANAGE)) {
            $error = get_option(Migrations::ERROR_OPTION);
            if (is_array($error)) {
                self::notice('error', sprintf(
                    /* translators: 1: migration number, 2: database error */
                    __('Workforce One HQ: database update %1$04d failed and will be retried in a few minutes: %2$s', 'wfo-hq'),
                    (int) ($error['number'] ?? 0),
                    (string) ($error['message'] ?? '')
                ));
            }
            if (Migrations::storedVersion() > Migrations::LATEST) {
                self::notice('error', __('Workforce One HQ: the database is newer than this version of the plugin. Install the newer plugin; nothing was changed.', 'wfo-hq'));
            }
            return;
        }
        if (current_user_can('manage_options') && !Capabilities::anyoneHolds()) {
            self::notice('warning', sprintf(
                /* translators: %s: WP-CLI command */
                __('Workforce One HQ: nobody can open HQ yet. Give access to one account with: %s', 'wfo-hq'),
                'wp user add-cap <user> ' . Capabilities::MANAGE
            ));
        }
    }

    private static function notice(string $type, string $message): void
    {
        printf('<div class="notice notice-%s"><p>%s</p></div>', esc_attr($type), esc_html($message));
    }
}
