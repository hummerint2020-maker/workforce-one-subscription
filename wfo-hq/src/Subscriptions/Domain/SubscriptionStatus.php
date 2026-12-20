<?php

namespace WfoHq\Subscriptions\Domain;

enum SubscriptionStatus: string
{
    case PendingSetup = 'pending_setup';
    case Trial = 'trial';
    case Active = 'active';
    case PastDue = 'past_due';
    case Limited = 'limited';
    case Suspended = 'suspended';
    case Cancelled = 'cancelled';

    /**
     * Statuses Ahmed may move to by hand in this phase (billing moves them automatically from phase 6).
     * @return list<self>
     */
    public function manualTargets(): array
    {
        return match ($this) {
            self::PendingSetup => [self::Trial, self::Cancelled],
            self::Trial => [self::Limited, self::Suspended, self::Cancelled],
            self::Active => [self::PastDue, self::Limited, self::Suspended, self::Cancelled],
            self::PastDue => [self::Active, self::Limited, self::Suspended, self::Cancelled],
            self::Limited => [self::Active, self::PastDue, self::Suspended, self::Cancelled],
            self::Suspended => [self::Active, self::PastDue, self::Limited, self::Cancelled],
            self::Cancelled => [],
        };
    }

    public function canMoveTo(self $to): bool
    {
        return in_array($to, $this->manualTargets(), true);
    }

    /** Every status but cancelled counts as the company's one live subscription. */
    public function isLive(): bool
    {
        return $this !== self::Cancelled;
    }
}
