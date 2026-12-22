<?php

namespace WfoHq\Billing\Infrastructure;

use WfoHq\Platform\Admin\Menu;
use WfoHq\Platform\Security\Capabilities;
use WfoHq\Plugin;

final class BillingModule
{
    public static function register(Plugin $plugin): void
    {
        add_action('wfohq_company_panels', static function (int $companyId) use ($plugin): void {
            (new BillingPanel($plugin->invoices(), $plugin->payments(), $plugin->activation(), $plugin->subscriptions(), $plugin->companies(), $plugin->clock()))->render($companyId);
        }, 15);

        $cron = static fn (): BillingCron => new BillingCron($plugin->billingTick(), $plugin->billingOutbox(), $plugin->invoices(), new WpdbPaymentRepository($plugin->db()), new WpdbEffectRepository($plugin->db()), new BillingSettingsReader(), $plugin->db(), $plugin->clock());
        $actions = static fn (): BillingActions => new BillingActions($plugin->invoices(), $plugin->payments(), $plugin->activation(), $plugin->companies(), $cron(), $plugin->billingOutbox());
        foreach ([
            'wfohq_payment_record' => 'recordPayment',
            'wfohq_payment_refund' => 'refund',
            'wfohq_invoice_void' => 'void',
            'wfohq_invoice_initial' => 'issueInitial',
            'wfohq_invoice_renewal' => 'issueRenewal',
            'wfohq_company_admin_confirm' => 'confirmAdmin',
            'wfohq_billing_activate' => 'activate',
            'wfohq_billing_run' => 'runNow',
            'wfohq_billing_email_retry' => 'retryEmail',
            'wfohq_billing_settings' => 'saveSettings',
        ] as $action => $method) {
            add_action('admin_post_' . $action, static function () use ($actions, $method): void {
                $actions()->{$method}();
            });
        }

        add_action('admin_menu', static function () use ($plugin): void {
            $invoices = new InvoicesPage($plugin->invoices(), $plugin->payments(), new WpdbEffectRepository($plugin->db()), $plugin->companies(), $plugin->plans(), $plugin->clock());
            add_submenu_page(Menu::SLUG, __('Invoices', 'wfo-hq'), __('Invoices', 'wfo-hq'), Capabilities::MANAGE, InvoicesPage::SLUG, [$invoices, 'render']);
            $settings = new BillingSettingsPage(new BillingSettingsReader(), $plugin->billingOutbox());
            add_submenu_page(Menu::SLUG, __('Billing settings', 'wfo-hq'), __('Billing settings', 'wfo-hq'), Capabilities::MANAGE, BillingSettingsPage::SLUG, [$settings, 'render']);
        }, 30);

        // A site's licence check can be the last missing step before the first period starts.
        add_action('wfohq_licence_checked', static function (int $companyId) use ($plugin): void {
            try {
                $plugin->activation()->tryActivate($companyId);
            } catch (\Throwable $e) {
                error_log('Workforce One HQ: activation after a licence check failed: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            }
        });

        // A provisioning result (the invitation sent, phase 7.3) can be the last missing step too.
        add_action('wfohq_provisioning_finished', static function (int $jobId, int $companyId) use ($plugin): void {
            try {
                $plugin->activation()->tryActivate($companyId);
            } catch (\Throwable $e) {
                error_log('Workforce One HQ: activation after a provisioning result failed: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            }
        }, 10, 2);

        add_action(BillingCron::TICK, static function () use ($cron): void {
            $cron()->run();
        });
        add_action(BillingCron::SUMMARY, static function () use ($cron): void {
            $cron()->summary();
        });
        add_action('admin_init', [BillingCron::class, 'schedule']);
    }
}
