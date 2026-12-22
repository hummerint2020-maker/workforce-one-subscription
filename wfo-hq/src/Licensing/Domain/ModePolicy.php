<?php

namespace WfoHq\Licensing\Domain;

use WfoHq\Subscriptions\Domain\Subscription;
use WfoHq\Subscriptions\Domain\BillingDurations;
use WfoHq\Subscriptions\Domain\BillingState;
use WfoHq\Subscriptions\Domain\Standing;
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
        if ($subscription->isBilling()) {
            return $this->fromCoverage($subscription, $now);
        }
        return match ($subscription->status) {
            SubscriptionStatus::PendingSetup => new LicenceState(Mode::Setup, null, null),
            SubscriptionStatus::Trial => self::next(Mode::Full, Mode::Limited, $subscription->trialEndsAt, $now),
            SubscriptionStatus::Active, SubscriptionStatus::PastDue => self::next(Mode::Full, Mode::Limited, self::plusDays($subscription->periodEnd, $this->graceDays), $now),
            SubscriptionStatus::Limited => self::next(Mode::Limited, Mode::Blocked, self::plusDays($subscription->periodEnd, $this->suspendDays), $now),
            SubscriptionStatus::Suspended, SubscriptionStatus::Cancelled => new LicenceState(Mode::Blocked, null, null),
        };
    }

    /**
     * Billing-managed rows (phase 6): the mode follows the coverage itself, so a late cron never leaves a site in the wrong mode.
     */
    private function fromCoverage(Subscription $subscription, \DateTimeImmutable $now): LicenceState
    {
        $durations = new BillingDurations($this->graceDays, $this->suspendDays);
        $standing = Standing::of($subscription, $durations, $now);
        $status = $standing->storedStatus()->value;
        $next = Standing::next($subscription, $durations, $now);
        return match ($standing) {
            BillingState::PendingSetup => new LicenceState(Mode::Setup, null, null, false, $status),
            BillingState::Trial, BillingState::Active, BillingState::PastDue => new LicenceState(Mode::Full, Mode::Limited, self::limitedAt($standing, $subscription, $durations), false, $status),
            BillingState::TrialEnded, BillingState::Limited => new LicenceState(Mode::Limited, Mode::Blocked, $next[1] ?? null, false, $status),
            BillingState::Suspended, BillingState::Cancelled => new LicenceState(Mode::Blocked, null, null, false, $status),
        };
    }

    private static function limitedAt(BillingState $standing, Subscription $s, BillingDurations $d): ?\DateTimeImmutable
    {
        return $standing === BillingState::Trial ? $s->trialEndsAt : Standing::plus($s->periodEnd, $d->graceDays);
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
