<?php

namespace WfoHq\Platform\Admin;

use WfoHq\Platform\Migrations\Migrations;
use WfoHq\Platform\Security\Capabilities;

/**
 * The HQ menu in wp-admin. Empty for now: it shows the database version so Ahmed can see the plugin is healthy.
 */
final class Menu
{
    public const SLUG = 'wfo-hq';

    public static function register(): void
    {
        add_menu_page(
            __('Workforce One HQ', 'wfo-hq'),
            __('Workforce One HQ', 'wfo-hq'),
            Capabilities::MANAGE,
            self::SLUG,
            [self::class, 'render'],
            'dashicons-building',
            3
        );
    }

    public static function render(): void
    {
        if (!current_user_can(Capabilities::MANAGE)) {
            wp_die(esc_html__('You do not have access to this page.', 'wfo-hq'), '', ['response' => 403]);
        }
        $stored = Migrations::storedVersion();
        echo '<div class="wrap"><h1>' . esc_html__('Workforce One HQ', 'wfo-hq') . '</h1>';
        echo '<p>' . esc_html(sprintf(
            /* translators: 1: database version, 2: version the code expects */
            __('Database version %1$d of %2$d.', 'wfo-hq'),
            $stored,
            Migrations::LATEST
        )) . '</p>';
        echo '<p>' . esc_html(sprintf(
            /* translators: %s: plugin version */
            __('Plugin version %s.', 'wfo-hq'),
            defined('WFOHQ_VERSION') ? WFOHQ_VERSION : '?'
        )) . '</p></div>';
    }
}
