<?php

namespace WfoHq\Platform\Audit;

final class WpRequestContext implements RequestContext
{
    public function actorUserId(): int
    {
        return (int) get_current_user_id();
    }

    /** REMOTE_ADDR only: forwarded headers can be faked unless a trusted proxy is configured (not yet). */
    public function ip(): ?string
    {
        if (PHP_SAPI === 'cli' || wp_doing_cron() || !isset($_SERVER['REMOTE_ADDR'])) {
            return null;
        }
        $ip = filter_var(wp_unslash($_SERVER['REMOTE_ADDR']), FILTER_VALIDATE_IP); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by filter_var.
        return is_string($ip) ? $ip : null;
    }
}
