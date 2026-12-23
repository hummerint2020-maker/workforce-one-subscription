<?php

namespace WfoHq\Licensing\Infrastructure;

use WfoHq\Platform\Admin\Menu;
use WfoHq\Platform\Migrations\Migrations;
use WfoHq\Platform\Security\Capabilities;
use WfoHq\Plugin;

final class LicensingModule
{
    public const KEYS_PAGE = 'wfo-hq-signing-keys';

    public static function register(Plugin $plugin): void
    {
        $panel = new LicencePanel($plugin->licences(), $plugin->licenceStates(), $plugin->companies(), $plugin->signer(), $plugin->clock());
        $actions = new LicensingActions($plugin->licences(), $plugin->companies());
        add_action('wfohq_company_panels', [$panel, 'render'], 20);
        add_action('admin_post_wfohq_licence_issue', [$actions, 'issue']);
        add_action('admin_post_wfohq_licence_rotate', [$actions, 'rotate']);
        add_action('admin_post_wfohq_licence_revoke', [$actions, 'revoke']);
        add_action('admin_post_wfohq_licence_reset_site', [$actions, 'resetSite']);

        add_action('rest_api_init', static function () use ($plugin): void {
            (new LicenceCheckController($plugin->licenceCheck(), $plugin->signer(), $plugin->rateLimiter()))->registerRoute();
        });
        add_filter('rest_pre_serve_request', [LicenceCheckController::class, 'serveRaw'], 10, 4);

        add_action('admin_menu', static function () use ($plugin): void {
            $page = new SigningKeysPage($plugin->signingKeys(), $plugin->signer());
            add_submenu_page(Menu::SLUG, __('Signing keys', 'wfo-hq'), __('Signing keys', 'wfo-hq'), Capabilities::MANAGE, self::KEYS_PAGE, [$page, 'render']);
        }, 40);
        add_action('admin_notices', static function () use ($plugin): void {
            self::signingNotice($plugin);
            StagingLicence::notice();
        });

        add_action(PurgeCron::HOOK, static function () use ($plugin): void {
            (new PurgeCron($plugin->licensingPurge()))->run();
        });
        add_action('admin_init', [PurgeCron::class, 'schedule']);

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('wfo-hq signing-key', new SigningKeyCommand($plugin->signingKeys(), $plugin->signer()));
        }
    }

    /** On HQ's own screens: why licences cannot be signed. */
    private static function signingNotice(Plugin $plugin): void
    {
        if (!current_user_can(Capabilities::MANAGE) || !Migrations::isCurrent()) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen === null || !str_contains((string) $screen->id, Menu::SLUG) || str_contains((string) $screen->id, self::KEYS_PAGE)) {
            return;
        }
        $problem = $plugin->signer()->problem();
        if ($problem !== null) {
            printf(
                '<div class="notice notice-warning"><p>%s</p></div>',
                esc_html__('Workforce One HQ cannot sign licences, so company sites get no answer:', 'wfo-hq') . ' ' . esc_html($problem->getMessage())
            );
        }
    }
}
