<?php

namespace WfoHq\Provisioning\Application;

interface ProvisioningSettings
{
    /** Off by default: agents get "provisioning off" and nothing is queued. */
    public function enabled(): bool;

    public function claimMinutes(): int;

    /** Claims that may run out unused before the job goes to review. */
    public function maxAttempts(): int;

    /** Phase 7.3: send the admin's invitation by itself after the first check (off by default). */
    public function autoInvite(): bool;
}
