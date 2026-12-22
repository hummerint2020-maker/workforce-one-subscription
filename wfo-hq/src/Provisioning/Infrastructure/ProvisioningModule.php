<?php

namespace WfoHq\Provisioning\Infrastructure;

use WfoHq\Platform\Admin\Input;
use WfoHq\Platform\Admin\Menu;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Security\Capabilities;
use WfoHq\Plugin;

final class ProvisioningModule
{
    public static function register(Plugin $plugin): void
    {
        add_action('rest_api_init', static function () use ($plugin): void {
            (new AgentController($plugin->agentApi(), $plugin->agentTokens(), new ProvisioningSettingsReader(), $plugin->rateLimiter()))->registerRoutes();
        });

        add_action('wfohq_company_panels', static function (int $companyId) use ($plugin): void {
            (new ProvisioningPanel($plugin->provisioning(), $plugin->companies()))->render($companyId);
        }, 12);

        $actions = static fn (): ProvisioningActions => new ProvisioningActions($plugin->provisioning(), $plugin->agentTokens());
        foreach ([
            'wfohq_agent_create' => 'createAgent',
            'wfohq_agent_revoke' => 'revokeAgent',
            'wfohq_provisioning_create' => 'queueCreate',
            'wfohq_provisioning_invite' => 'queueInvite',
            'wfohq_provisioning_cancel' => 'cancel',
            'wfohq_provisioning_retry' => 'retry',
            'wfohq_provisioning_ok' => 'markOk',
            'wfohq_provisioning_close' => 'close',
            'wfohq_provisioning_settings' => 'saveSettings',
        ] as $action => $method) {
            add_action('admin_post_' . $action, static function () use ($actions, $method): void {
                $actions()->{$method}();
            });
        }

        add_action('admin_menu', static function () use ($plugin): void {
            $page = new ProvisioningPage($plugin->provisioning(), $plugin->agentTokens(), $plugin->companies(), new ProvisioningSettingsReader(), $plugin->clock());
            add_submenu_page(Menu::SLUG, __('Provisioning', 'wfo-hq'), __('Provisioning', 'wfo-hq'), Capabilities::MANAGE, ProvisioningPage::SLUG, [$page, 'render']);
        }, 35);

        // The add-company form: "Create the site now", shown only while provisioning is on.
        add_action('wfohq_company_add_fields', static function (array $old): void {
            if (!(new ProvisioningSettingsReader())->enabled()) {
                return;
            }
            $checked = !isset($old['slug']) || ($old['create_site'] ?? '') === '1';
            printf(
                '<tr><th>%s</th><td><label><input type="checkbox" name="create_site" value="1"%s> %s</label><p class="description">%s</p></td></tr>',
                esc_html__('Site', 'wfo-hq'),
                checked($checked, true, false),
                esc_html__('Create the site now', 'wfo-hq'),
                esc_html__('The agent on the customers\' server picks it up within a minute.', 'wfo-hq')
            );
        });
        add_filter('wfohq_company_added', static function ($lines, $companyId, $in) use ($plugin) {
            if (!is_array($lines) || !$in instanceof Input || !$in->bool('create_site') || !(new ProvisioningSettingsReader())->enabled()) {
                return $lines;
            }
            try {
                $plugin->provisioning()->queueCreate((int) $companyId, 'new company');
                $lines[] = __('Its site is queued for the agent.', 'wfo-hq');
            } catch (DomainError $e) {
                $lines[] = __('The site was not queued:', 'wfo-hq') . ' ' . $e->getMessage();
            } catch (\Throwable $e) {
                // The company is saved already: never let this read as "nothing was saved".
                error_log('Workforce One HQ: queueing the site after adding a company failed: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                $lines[] = __('The site was not queued (a database problem). Use Create site on the company page.', 'wfo-hq');
            }
            return $lines;
        }, 10, 3);

        // 7.3: the first invitation goes out by itself (auto-invite on) once the site is live and has checked in.
        $autoInvite = static function (int $companyId) use ($plugin): void {
            try {
                $plugin->provisioning()->autoInviteIfDue($companyId);
            } catch (\Throwable $e) {
                error_log('Workforce One HQ: the automatic invitation was not queued: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            }
        };
        add_action('wfohq_licence_checked', $autoInvite, 20);
        add_action('wfohq_provisioning_finished', static function (int $jobId, int $companyId) use ($autoInvite): void {
            $autoInvite($companyId);
        }, 20, 2);

        add_action(ProvisioningCron::HOOK, static function () use ($plugin): void {
            (new ProvisioningCron($plugin->agentApi(), new ProvisioningSettingsReader()))->run();
        });
        add_action('admin_init', [ProvisioningCron::class, 'schedule']);
    }
}
