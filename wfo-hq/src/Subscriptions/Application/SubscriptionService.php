<?php

namespace WfoHq\Subscriptions\Application;

use WfoHq\Plans\Application\PlanService;
use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Transaction;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Support\Reason;
use WfoHq\Subscriptions\Domain\BillingCycle;
use WfoHq\Subscriptions\Domain\BillingDurations;
use WfoHq\Subscriptions\Domain\BillingState;
use WfoHq\Subscriptions\Domain\Standing;
use WfoHq\Subscriptions\Domain\StatusSource;
use WfoHq\Subscriptions\Domain\Subscription;
use WfoHq\Subscriptions\Domain\SubscriptionStatus;

final class SubscriptionService
{
    public const TRIAL_DAYS = 14;

    public function __construct(
        private readonly SubscriptionRepository $subscriptions,
        private readonly PlanService $plans,
        private readonly Transaction $transaction,
        private readonly Audit $audit,
        private readonly Clock $clock,
        private readonly ?BillingDurations $durations = null,
    ) {
    }

    /**
     * A new company's subscription: pending_setup on the chosen plan version, no period yet (billing starts it later).
     * Runs inside the transaction that creates the company.
     */
    public function openForNewCompany(int $companyId, int $planVersionId, string $cycle): int
    {
        if (!$this->transaction->inTransaction()) {
            throw new \LogicException('openForNewCompany() must run inside the transaction that creates the company.');
        }
        $billingCycle = BillingCycle::tryFrom($cycle);
        if ($billingCycle === null) {
            throw new DomainError('subscription.cycle_invalid', 'Pick monthly or yearly billing.');
        }
        $version = $this->plans->claimForSubscription($planVersionId); // locks the version and freezes it
        $id = $this->subscriptions->insert($companyId, $version->id, SubscriptionStatus::PendingSetup, $billingCycle, $this->clock->now());
        $this->audit->record('subscription.created', 'subscription', $id, [
            'company_id' => $companyId, 'plan_version_id' => $version->id, 'billing_cycle' => $billingCycle->value, 'status' => SubscriptionStatus::PendingSetup->value,
        ]);
        return $id;
    }

    public function changeStatus(int $id, string $to, string $reason, ?\DateTimeImmutable $trialEndsAt = null): void
    {
        $target = SubscriptionStatus::tryFrom($to);
        if ($target === null) {
            throw new DomainError('subscription.status_invalid', 'Pick a subscription status.');
        }
        $reason = Reason::check($reason);
        $this->transaction->run(function () use ($id, $target, $reason, $trialEndsAt): void {
            $subscription = $this->subscriptions->find($id, true);
            if ($subscription === null) {
                throw new DomainError('subscription.not_found', 'That subscription does not exist.');
            }
            $subscription->assertCanMoveTo($target);
            $now = $this->clock->now();
            $trialEnd = null;
            if ($target === SubscriptionStatus::Trial) {
                $trialEnd = $trialEndsAt ?? $now->modify('+' . self::TRIAL_DAYS . ' days');
                if ($trialEnd <= $now) {
                    throw new DomainError('subscription.trial_end_invalid', 'The trial must end in the future.');
                }
            }
            $this->subscriptions->updateStatus($id, $target, $trialEnd, $now);
            // A trial started on a new company stays with billing; any other change by hand takes it out of billing.
            $keepsBilling = $target === SubscriptionStatus::Trial && $subscription->status === SubscriptionStatus::PendingSetup;
            $source = $keepsBilling ? $subscription->source : StatusSource::Manual;
            if ($source !== $subscription->source) {
                $this->subscriptions->setSource($id, $source, $now);
            }
            $this->audit->record('subscription.status_changed', 'subscription', $id, [
                'company_id' => $subscription->companyId, 'from' => $subscription->status->value, 'to' => $target->value, 'reason' => $reason,
                'source' => $source->value,
            ] + ($trialEnd !== null ? ['trial_ends_at' => $trialEnd->format('Y-m-d H:i:s')] : []));
        });
    }

    /**
     * Archiving a company (CompanyService, inside its transaction): a pending_setup subscription is cancelled;
     * any other live subscription blocks the archive.
     */
    public function closeForArchivedCompany(int $companyId, string $reason): void
    {
        if (!$this->transaction->inTransaction()) {
            throw new \LogicException('closeForArchivedCompany() must run inside the archive transaction.');
        }
        $subscription = $this->subscriptions->liveForCompany($companyId, true);
        if ($subscription === null) {
            return;
        }
        if ($subscription->status !== SubscriptionStatus::PendingSetup) {
            throw new DomainError('company.archive_blocked', sprintf('This company has a %s subscription: cancel it first.', $subscription->status->value));
        }
        $this->subscriptions->updateStatus($subscription->id, SubscriptionStatus::Cancelled, null, $this->clock->now());
        $this->audit->record('subscription.status_changed', 'subscription', $subscription->id, [
            'company_id' => $companyId, 'from' => $subscription->status->value, 'to' => SubscriptionStatus::Cancelled->value, 'reason' => 'company archived: ' . $reason,
        ]);
    }

    /* ------------------------------------------------------------------ billing (phase 6) */

    /** The subscription, locked, inside the caller's transaction. */
    public function lockForBilling(int $id): Subscription
    {
        $this->assertInTransaction(__FUNCTION__);
        $subscription = $this->subscriptions->find($id, true);
        if ($subscription === null) {
            throw new DomainError('subscription.not_found', 'That subscription does not exist.');
        }
        return $subscription;
    }

    public function find(int $id): ?Subscription
    {
        return $this->subscriptions->find($id);
    }

    /** The first paid period (or a new one after a suspension): sets the period and makes the subscription active. */
    public function startPeriod(Subscription $s, \DateTimeImmutable $start, \DateTimeImmutable $end, int $anchor, int $planVersionId, BillingCycle $cycle, string $cause): void
    {
        $this->assertInTransaction(__FUNCTION__);
        $now = $this->clock->now();
        $this->subscriptions->setPeriod($s->id, $start, $end, $anchor, $planVersionId, $cycle, SubscriptionStatus::Active, $now);
        $this->audit->record($s->periodStart === null ? 'subscription.activated' : 'subscription.period_restarted', 'subscription', $s->id, [
            'company_id' => $s->companyId, 'from' => $s->status->value, 'to' => SubscriptionStatus::Active->value,
            'period_start' => $start->format('Y-m-d H:i:s'), 'period_end' => $end->format('Y-m-d H:i:s'),
            'plan_version_id' => $planVersionId, 'billing_cycle' => $cycle->value, 'cause' => $cause,
        ]);
    }

    /** A paid renewal: moves period_end forward from where it is now, once. */
    public function extendCoverage(Subscription $s, \DateTimeImmutable $expectedEnd, \DateTimeImmutable $newEnd, int $planVersionId, BillingCycle $cycle, string $cause): void
    {
        $this->assertInTransaction(__FUNCTION__);
        $now = $this->clock->now();
        // The state after the move (still late when even the new end has passed).
        $after = new Subscription($s->id, $s->companyId, $planVersionId, $s->status, $cycle, $expectedEnd, $newEnd, $s->activatedAt, $s->trialEndsAt, $s->cancelAtPeriodEnd, $s->source, $s->anchorDay);
        $status = $s->isBilling() ? Standing::of($after, $this->durations(), $now)->storedStatus() : $s->status;
        if ($this->subscriptions->setCoverageIf($s->id, $expectedEnd, $newEnd, $planVersionId, $cycle, $status, $now) !== 1) {
            throw new DomainError('subscription.coverage_moved', 'The subscription\'s period changed while this was saved; nothing was changed.');
        }
        $this->audit->record('subscription.extended', 'subscription', $s->id, [
            'company_id' => $s->companyId, 'period_end_before' => $expectedEnd->format('Y-m-d H:i:s'), 'period_end' => $newEnd->format('Y-m-d H:i:s'),
            'from' => $s->status->value, 'to' => $status->value, 'plan_version_id' => $planVersionId, 'billing_cycle' => $cycle->value, 'cause' => $cause,
        ]);
    }

    /** A trial becomes active time: the subscription counts as set up (activated_at) without changing its dates. */
    public function markActivated(Subscription $s, string $cause): void
    {
        $this->assertInTransaction(__FUNCTION__);
        if ($s->activatedAt !== null) {
            return;
        }
        $now = $this->clock->now();
        $this->subscriptions->setActivatedAt($s->id, $now, $now);
        $this->audit->record('subscription.activated', 'subscription', $s->id, ['company_id' => $s->companyId, 'status' => $s->status->value, 'cause' => $cause]);
    }

    /**
     * Stores the status a billing row stands at now (the cron). Returns the new state when it changed.
     */
    public function applyStanding(Subscription $s, string $cause): ?BillingState
    {
        $this->assertInTransaction(__FUNCTION__);
        if (!$s->isBilling()) {
            return null;
        }
        $state = Standing::of($s, $this->durations(), $this->clock->now());
        $to = $state->storedStatus();
        if ($to === $s->status || $this->subscriptions->setStanding($s->id, $s->status, $to, $this->clock->now()) !== 1) {
            return null;
        }
        $this->audit->record('subscription.status_changed', 'subscription', $s->id, [
            'company_id' => $s->companyId, 'from' => $s->status->value, 'to' => $to->value, 'by' => 'billing', 'state' => $state->value, 'cause' => $cause,
        ]);
        return $state;
    }

    /** Hands a subscription Ahmed moved by hand back to billing; it needs a period or a trial to stand on. */
    public function returnToBilling(int $id, string $reason): void
    {
        $reason = Reason::check($reason);
        $this->transaction->run(function () use ($id, $reason): void {
            $s = $this->lockForBilling($id);
            if ($s->isBilling()) {
                throw new DomainError('subscription.already_billing', 'This subscription is already managed by billing.');
            }
            if ($s->status === SubscriptionStatus::Cancelled) {
                throw new DomainError('subscription.cancelled', 'A cancelled subscription cannot return to billing.');
            }
            if ($s->periodEnd === null && $s->trialEndsAt === null && $s->status !== SubscriptionStatus::PendingSetup) {
                throw new DomainError('subscription.no_coverage', 'This subscription has neither a period nor a trial, so billing cannot tell where it stands.');
            }
            $now = $this->clock->now();
            $this->subscriptions->setSource($id, StatusSource::Billing, $now);
            $this->audit->record('subscription.returned_to_billing', 'subscription', $id, ['company_id' => $s->companyId, 'reason' => $reason]);
            $after = $this->subscriptions->find($id, true);
            if ($after !== null) {
                $this->applyStanding($after, 'returned to billing');
            }
        });
    }

    /** @return list<int> billing-managed live subscription ids after $afterId */
    public function billingIds(int $afterId, int $limit): array
    {
        return $this->subscriptions->billingIds($afterId, $limit);
    }

    /** Grace and suspension days (the options; 7 and 30 until Ahmed changes them). */
    public function durations(): BillingDurations
    {
        return $this->durations ?? new BillingDurations(7, 30);
    }

    private function assertInTransaction(string $method): void
    {
        if (!$this->transaction->inTransaction()) {
            throw new \LogicException($method . '() must run inside a transaction.');
        }
    }

    public function liveForCompany(int $companyId): ?Subscription
    {
        return $this->subscriptions->liveForCompany($companyId);
    }

    /**
     * @param list<int> $companyIds
     * @return array<int, Subscription>
     */
    public function liveForCompanies(array $companyIds): array
    {
        return $this->subscriptions->liveForCompanies($companyIds);
    }
}
