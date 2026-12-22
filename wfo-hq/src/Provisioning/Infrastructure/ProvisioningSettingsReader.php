<?php

namespace WfoHq\Provisioning\Infrastructure;

use WfoHq\Provisioning\Application\ProvisioningSettings;

final class ProvisioningSettingsReader implements ProvisioningSettings
{
    public const ENABLED = 'wfohq_provisioning_enabled';
    public const AUTO_INVITE = 'wfohq_provisioning_auto_invite';
    public const CLAIM_MINUTES = 'wfohq_provisioning_claim_minutes';
    public const MAX_ATTEMPTS = 'wfohq_provisioning_max_attempts';

    public function enabled(): bool
    {
        return get_option(self::ENABLED, '0') === '1';
    }

    public function claimMinutes(): int
    {
        $value = get_option(self::CLAIM_MINUTES, 30);
        return is_numeric($value) ? max(10, min(120, (int) $value)) : 30;
    }

    public function maxAttempts(): int
    {
        $value = get_option(self::MAX_ATTEMPTS, 5);
        return is_numeric($value) ? max(1, min(20, (int) $value)) : 5;
    }

    public function autoInvite(): bool
    {
        return get_option(self::AUTO_INVITE, '0') === '1';
    }
}
