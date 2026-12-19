<?php

namespace WfoHq\Subscriptions\Application;

use WfoHq\Plans\Application\PlanService;
use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Transaction;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Support\Reason;
use WfoHq\Subscriptions\Domain\BillingCycle;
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
            $this->audit->record('subscription.status_changed', 'subscription', $id, [
                'company_id' => $subscription->companyId, 'from' => $subscription->status->value, 'to' => $target->value, 'reason' => $reason,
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
