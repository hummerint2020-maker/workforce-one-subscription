<?php

namespace WfoHq\Subscriptions\Domain;

/**
 * The state of a billing-managed subscription, from its coverage and the clock (docs/tasks/phase-6-invoices.md §2).
 * Paid coverage: active until the period ends, past due during the grace days, limited until the suspend day,
 * then suspended. A trial with no paid period: trial until it ends, then limited at once (no grace), then suspended.
 * A moment equal to a boundary already belongs to the later state.
 */
final class Standing
{
    public static function of(Subscription $s, BillingDurations $d, \DateTimeImmutable $now): BillingState
    {
        if ($s->status === SubscriptionStatus::Cancelled) {
            return BillingState::Cancelled;
        }
        if ($s->periodEnd !== null) {
            return match (true) {
                $now < $s->periodEnd => BillingState::Active,
                $now < self::plus($s->periodEnd, $d->graceDays) => BillingState::PastDue,
                $now < self::plus($s->periodEnd, $d->suspendDays) => BillingState::Limited,
                default => BillingState::Suspended,
            };
        }
        if ($s->status === SubscriptionStatus::PendingSetup) {
            return BillingState::PendingSetup;
        }
        if ($s->trialEndsAt !== null) {
            return match (true) {
                $now < $s->trialEndsAt => BillingState::Trial,
                $now < self::plus($s->trialEndsAt, $d->suspendDays) => BillingState::TrialEnded,
                default => BillingState::Suspended,
            };
        }
        // Billing-managed with neither a period nor a trial (cannot be reached through the services): treat as not set up.
        return BillingState::PendingSetup;
    }

    /**
     * The next state and when it starts, or null when nothing changes by itself.
     *
     * @return array{0: BillingState, 1: \DateTimeImmutable}|null
     */
    public static function next(Subscription $s, BillingDurations $d, \DateTimeImmutable $now): ?array
    {
        $state = self::of($s, $d, $now);
        return match ($state) {
            BillingState::Trial => [BillingState::TrialEnded, $s->trialEndsAt],
            BillingState::TrialEnded => [BillingState::Suspended, self::plus($s->trialEndsAt, $d->suspendDays)],
            BillingState::Active => [BillingState::PastDue, $s->periodEnd],
            BillingState::PastDue => [BillingState::Limited, self::plus($s->periodEnd, $d->graceDays)],
            BillingState::Limited => [BillingState::Suspended, self::plus($s->periodEnd, $d->suspendDays)],
            default => null,
        };
    }

    public static function plus(?\DateTimeImmutable $date, int $days): \DateTimeImmutable
    {
        if ($date === null) {
            throw new \LogicException('No date to add days to.');
        }
        // Whole days on the Cairo calendar, so a boundary at 00:00 Cairo stays at 00:00 Cairo across summer time.
        $cairo = $date->setTimezone(new \DateTimeZone(BillingPeriod::ZONE));
        return $cairo->modify('+' . $days . ' days')->setTimezone(new \DateTimeZone('UTC'));
    }
}
