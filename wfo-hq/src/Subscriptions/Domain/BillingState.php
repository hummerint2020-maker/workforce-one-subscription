<?php

namespace WfoHq\Subscriptions\Domain;

/** Where a billing-managed subscription stands, worked out from its coverage (Standing). */
enum BillingState: string
{
    case PendingSetup = 'pending_setup';
    case Trial = 'trial';
    case TrialEnded = 'trial_ended';
    case Active = 'active';
    case PastDue = 'past_due';
    case Limited = 'limited';
    case Suspended = 'suspended';
    case Cancelled = 'cancelled';

    /** The status word stored on the subscription (and sent in the licence): a trial that ended is "limited". */
    public function storedStatus(): SubscriptionStatus
    {
        return match ($this) {
            self::PendingSetup => SubscriptionStatus::PendingSetup,
            self::Trial => SubscriptionStatus::Trial,
            self::TrialEnded, self::Limited => SubscriptionStatus::Limited,
            self::Active => SubscriptionStatus::Active,
            self::PastDue => SubscriptionStatus::PastDue,
            self::Suspended => SubscriptionStatus::Suspended,
            self::Cancelled => SubscriptionStatus::Cancelled,
        };
    }
}
