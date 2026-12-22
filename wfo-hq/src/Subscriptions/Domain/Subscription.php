<?php

namespace WfoHq\Subscriptions\Domain;

use WfoHq\Platform\Errors\DomainError;

final class Subscription
{
    public function __construct(
        public readonly int $id,
        public readonly int $companyId,
        public readonly int $planVersionId,
        public readonly SubscriptionStatus $status,
        public readonly BillingCycle $cycle,
        public readonly ?\DateTimeImmutable $periodStart,
        public readonly ?\DateTimeImmutable $periodEnd,
        public readonly ?\DateTimeImmutable $activatedAt,
        public readonly ?\DateTimeImmutable $trialEndsAt,
        public readonly bool $cancelAtPeriodEnd,
        public readonly StatusSource $source = StatusSource::Manual,
        public readonly ?int $anchorDay = null,
        public readonly ?int $nextPlanVersionId = null,
        public readonly ?BillingCycle $nextCycle = null,
    ) {
    }

    public function isBilling(): bool
    {
        return $this->source === StatusSource::Billing;
    }

    /** The anchor day of its periods: stored, or else the Cairo day of the period start. */
    public function anchor(): ?int
    {
        if ($this->anchorDay !== null || $this->periodStart === null) {
            return $this->anchorDay;
        }
        return (int) $this->periodStart->setTimezone(new \DateTimeZone(BillingPeriod::ZONE))->format('j');
    }

    /** Checks a manual status change; activation itself (the first period) belongs to billing (phase 6). */
    public function assertCanMoveTo(SubscriptionStatus $to): void
    {
        if (!$this->status->canMoveTo($to)) {
            throw new DomainError('subscription.transition_not_allowed', sprintf('A subscription cannot move from %s to %s by hand.', $this->status->value, $to->value));
        }
        if ($to === SubscriptionStatus::Active && $this->periodStart === null) {
            throw new DomainError('subscription.needs_activation', 'This subscription has never been activated: its first period starts with billing, not by hand.');
        }
    }
}
