<?php

namespace WfoHq\Licensing\Infrastructure;

use WfoHq\Licensing\Application\CheckinsPurgeService;

/**
 * The daily purge of old checkins and rate-limit windows.
 */
final class PurgeCron
{
    public const HOOK = 'wfohq_licensing_purge';

    public function __construct(private readonly CheckinsPurgeService $purge)
    {
    }

    public static function schedule(): void
    {
        if (wp_next_scheduled(self::HOOK) === false) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::HOOK);
        }
    }

    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::HOOK);
    }

    public function run(): void
    {
        try {
            $this->purge->purge();
        } catch (\Throwable $e) {
            error_log('Workforce One HQ: licence purge failed: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }
}
