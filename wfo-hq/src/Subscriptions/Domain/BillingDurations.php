<?php

namespace WfoHq\Subscriptions\Domain;

/** Days after a period (or a trial) ends before the site turns limited (grace) and blocked (suspend). */
final class BillingDurations
{
    public function __construct(public readonly int $graceDays, public readonly int $suspendDays)
    {
        if ($graceDays < 0 || $suspendDays < 0 || $graceDays > 365 || $suspendDays > 365) {
            throw new \InvalidArgumentException('Grace and suspension days must be 0 to 365.');
        }
    }
}
