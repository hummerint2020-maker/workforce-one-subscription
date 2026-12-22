<?php

namespace WfoHq\Billing\Application;

use WfoHq\Billing\Domain\InvoiceStatus;
use WfoHq\Companies\Application\CompanyService;
use WfoHq\Companies\Domain\CompanyStatus;
use WfoHq\Licensing\Application\LicenceService;
use WfoHq\Platform\Db\Transaction;
use WfoHq\Subscriptions\Application\SubscriptionService;
use WfoHq\Subscriptions\Domain\Subscription;
use WfoHq\Subscriptions\Domain\SubscriptionStatus;

/**
 * The first paid period starts when the site has checked in once, the company admin has access, and the first
 * invoice is paid (or a trial runs) (phase 6.3, docs/tasks/phase-6-invoices.md §2).
 */
final class ActivationService
{
    public function __construct(
        private readonly CompanyService $companies,
        private readonly LicenceService $licences,
        private readonly SubscriptionService $subscriptions,
        private readonly InvoiceRepository $invoices,
        private readonly EffectApplier $effects,
        private readonly Transaction $transaction,
    ) {
    }

    /** @return array{first_check: bool, admin_access: bool, paid_or_trial: bool, archived: bool} */
    public function conditions(int $companyId, ?Subscription $s = null): array
    {
        $company = $this->companies->get($companyId);
        $s ??= $this->subscriptions->liveForCompany($companyId);
        $initial = $s !== null ? $this->invoices->liveInitial($s->id) : null;
        return [
            'first_check' => $this->licences->forCompany($companyId)?->lastCheckAt !== null,
            'admin_access' => $company !== null && CompanyService::hasAdminAccess($company),
            'paid_or_trial' => $s !== null && ($s->status === SubscriptionStatus::Trial || $initial?->status === InvoiceStatus::Paid),
            'archived' => $company === null || $company->status === CompanyStatus::Archived,
        ];
    }

    /** Ready when the site checked in, the admin has access and the company is not archived (payment is the invoice's own part). */
    public function ready(int $companyId, ?Subscription $s = null): bool
    {
        $c = $this->conditions($companyId, $s);
        return $c['first_check'] && $c['admin_access'] && !$c['archived'];
    }

    /**
     * Starts the first period when everything is in place. Safe to call any number of times, from the licence check,
     * the cron and Ahmed's button.
     *
     * @return string activated | waiting | not_billing | done
     */
    public function tryActivate(int $companyId, int $actor = 0): string
    {
        return $this->transaction->run(function () use ($companyId, $actor): string {
            $live = $this->subscriptions->liveForCompany($companyId);
            if ($live === null || !$live->isBilling()) {
                return 'not_billing';
            }
            $s = $this->subscriptions->lockForBilling($live->id);
            if ($s->periodEnd !== null) {
                return 'done';
            }
            if ($s->activatedAt !== null) {
                // A trial already set up: a first invoice paid before the trial started still has to count.
                return $this->applyPaidInitial($s, $actor) ? 'activated' : 'done';
            }
            if (!$this->ready($companyId, $s)) {
                return 'waiting';
            }
            if ($s->status === SubscriptionStatus::Trial) {
                $this->subscriptions->markActivated($s, 'setup complete');
                $this->applyPaidInitial($this->subscriptions->lockForBilling($s->id), $actor);
                return 'activated';
            }
            if ($s->status !== SubscriptionStatus::PendingSetup) {
                return 'waiting';
            }
            $initial = $this->invoices->liveInitial($s->id, true);
            if ($initial === null || $initial->status !== InvoiceStatus::Paid) {
                return 'waiting';
            }
            return $this->effects->applyOnce($initial, $s, true, $actor) === 'activated' ? 'activated' : 'waiting';
        });
    }

    /** Applies a paid first invoice whose effect waited (paid before setup, then a trial was started by hand). */
    private function applyPaidInitial(Subscription $s, int $actor): bool
    {
        if ($s->status !== SubscriptionStatus::Trial) {
            return false;
        }
        $initial = $this->invoices->liveInitial($s->id, true);
        if ($initial === null || $initial->status !== InvoiceStatus::Paid) {
            return false;
        }
        return $this->effects->applyOnce($initial, $s, true, $actor) !== '';
    }
}
