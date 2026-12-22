<?php

namespace WfoHq\Provisioning\Infrastructure;

use WfoHq\Platform\Migrations\Migrations;
use WfoHq\Provisioning\Application\AgentApiService;
use WfoHq\Provisioning\Application\ProvisioningSettings;

/** Hourly: claims that ran out move on even when no agent asks (so the review list stays true). */
final class ProvisioningCron
{
    public const HOOK = 'wfohq_provisioning_sweep';

    public function __construct(private readonly AgentApiService $api, private readonly ProvisioningSettings $settings)
    {
    }

    public static function schedule(): void
    {
        if (wp_next_scheduled(self::HOOK) === false) {
            wp_schedule_event(time() + 600, 'hourly', self::HOOK);
        }
    }

    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::HOOK);
    }

    public function run(): void
    {
        if (!Migrations::isCurrent() || !$this->settings->enabled()) {
            return;
        }
        try {
            $this->api->sweepExpired(100);
        } catch (\Throwable $e) {
            error_log('Workforce One HQ: provisioning sweep failed: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }
}
