<?php

namespace WfoHq\Licensing\Domain;

use WfoHq\Subscriptions\Domain\Subscription;
use WfoHq\Subscriptions\Domain\SubscriptionStatus;

/**
 * Subscription status → licence mode (docs/tasks/phase-3-licences.md, section F). The one place this is decided.
 */
final class ModePolicy
{
    public function __construct(private readonly int $graceDays, private readonly int $suspendDays)
    {
        if ($graceDays < 0 || $suspendDays < 0) {
            throw new \InvalidArgumentException('Grace and suspension days cannot be negative.');
        }
    }

    public function decide(bool $companyArchived, ?Subscription $subscription, \DateTimeImmutable $now): LicenceState
    {
        if ($companyArchived || $subscription === null) {
            return new LicenceState(Mode::Blocked, null, null);
        }
        return match ($subscription->status) {
            SubscriptionStatus::PendingSetup => new LicenceState(Mode::Setup, null, null),
            SubscriptionStatus::Trial => self::next(Mode::Full, Mode::Limited, $subscription->trialEndsAt, $now),
            SubscriptionStatus::Active, SubscriptionStatus::PastDue => self::next(Mode::Full, Mode::Limited, self::plusDays($subscription->periodEnd, $this->graceDays), $now),
            SubscriptionStatus::Limited => self::next(Mode::Limited, Mode::Blocked, self::plusDays($subscription->periodEnd, $this->suspendDays), $now),
            SubscriptionStatus::Suspended, SubscriptionStatus::Cancelled => new LicenceState(Mode::Blocked, null, null),
        };
    }

    private static function next(Mode $mode, Mode $nextMode, ?\DateTimeImmutable $at, \DateTimeImmutable $now): LicenceState
    {
        if ($at === null || $at <= $now) {
            return new LicenceState($mode, null, null, true);
        }
        return new LicenceState($mode, $nextMode, $at);
    }

    private static function plusDays(?\DateTimeImmutable $date, int $days): ?\DateTimeImmutable
    {
        return $date?->modify('+' . $days . ' days');
    }
}
