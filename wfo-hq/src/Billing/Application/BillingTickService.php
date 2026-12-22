<?php

namespace WfoHq\Billing\Application;

use WfoHq\Billing\Domain\Balance;
use WfoHq\Billing\Domain\InvoiceKind;
use WfoHq\Billing\Domain\InvoiceStatus;
use WfoHq\Companies\Application\CompanyService;
use WfoHq\Plans\Application\PlanService;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Transaction;
use WfoHq\Platform\Money\Minor;
use WfoHq\Subscriptions\Application\SubscriptionService;
use WfoHq\Subscriptions\Domain\BillingCycle;
use WfoHq\Subscriptions\Domain\BillingState;
use WfoHq\Subscriptions\Domain\Standing;
use WfoHq\Subscriptions\Domain\Subscription;
use WfoHq\Subscriptions\Domain\SubscriptionStatus;

/**
 * The hourly billing run (6.4). Each company in its own transaction, re-read under lock. With $apply false (automation
 * off, the default) it writes nothing and returns what it would have done.
 */
final class BillingTickService
{
    private const BATCH = 200;

    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly PlanService $plans,
        private readonly CompanyService $companies,
        private readonly InvoiceService $invoices,
        private readonly InvoiceRepository $invoiceRepo,
        private readonly PaymentRepository $payments,
        private readonly ActivationService $activation,
        private readonly EmailOutbox $outbox,
        private readonly BillingSettings $settings,
        private readonly Transaction $transaction,
        private readonly Clock $clock,
    ) {
    }

    /** @return array{apply: bool, at: string, looked_at: int, actions: list<string>, errors: list<string>} */
    public function tick(bool $apply): array
    {
        $now = $this->clock->now();
        $report = ['apply' => $apply, 'at' => $now->format('Y-m-d H:i:s'), 'looked_at' => 0, 'actions' => [], 'errors' => []];
        $after = 0;
        do {
            $ids = $this->subscriptions->billingIds($after, self::BATCH);
            foreach ($ids as $id) {
                $after = $id;
                $report['looked_at']++;
                try {
                    foreach ($this->company($id, $apply, $now) as $action) {
                        $report['actions'][] = $action;
                    }
                } catch (\Throwable $e) {
                    $report['errors'][] = sprintf('subscription %d: %s', $id, $e->getMessage());
                }
            }
        } while (count($ids) === self::BATCH);
        foreach ($this->reminders($apply, $now) as $action) {
            $report['actions'][] = $action;
        }
        return $report;
    }

    /** @return list<string> */
    private function company(int $id, bool $apply, \DateTimeImmutable $now): array
    {
        $s = $this->subscriptions->find($id);
        if ($s === null || !$s->isBilling() || $s->status === SubscriptionStatus::Cancelled) {
            return [];
        }
        $company = $this->companies->get($s->companyId);
        $name = $company !== null ? $company->name : ('#' . $s->companyId);
        $actions = [];
        $durations = $this->subscriptions->durations();
        $state = Standing::of($s, $durations, $now);

        // Activation: setup finished and the first invoice paid (or a trial).
        if ($s->activatedAt === null && $s->periodEnd === null && in_array($state, [BillingState::PendingSetup, BillingState::Trial], true)
            && $this->activation->ready($s->companyId, $s)) {
            if ($apply) {
                $result = $this->activation->tryActivate($s->companyId);
                if ($result === 'activated') {
                    $actions[] = sprintf('%s: first period started', $name);
                }
            } elseif ($s->status === SubscriptionStatus::Trial || $this->initialPaid($s)) {
                $actions[] = sprintf('%s: would start its first period', $name);
            }
        }

        // The first invoice of a trial, some days before it ends.
        if ($state === BillingState::Trial && $this->settings->trialInvoiceOn() && $s->trialEndsAt !== null
            && $s->trialEndsAt->modify('-' . $this->settings->renewalLeadDays() . ' days') <= $now && $this->invoiceRepo->liveInitial($s->id) === null) {
            if ($this->price($s->planVersionId, $s->cycle) === 0) {
                $actions[] = sprintf('%s: first invoice skipped, the price is 0', $name);
            } elseif ($apply) {
                $invoiceId = $this->invoices->issueInitial($s->id, 'billing: trial ends soon', true);
                if ($invoiceId > 0) {
                    $actions[] = sprintf('%s: first invoice issued', $name);
                }
            } else {
                $actions[] = sprintf('%s: would issue its first invoice (the trial ends soon)', $name);
            }
        }

        // The renewal invoice, some days before the period ends.
        $anchor = $s->anchor();
        if ($s->periodEnd !== null && $anchor !== null && in_array($state, [BillingState::Active, BillingState::PastDue, BillingState::Limited], true)
            && $s->periodEnd->modify('-' . $this->settings->renewalLeadDays() . ' days') <= $now
            && !$this->invoiceRepo->renewalKeyUsed($s->id . ':' . $s->periodEnd->getTimestamp())) {
            if ($this->price($s->nextPlanVersionId ?? $s->planVersionId, $s->nextCycle ?? $s->cycle) === 0) {
                $actions[] = sprintf('%s: renewal invoice skipped, the price is 0', $name);
            } elseif ($apply) {
                if ($this->invoices->issueRenewal($s->id, true) !== null) {
                    $actions[] = sprintf('%s: renewal invoice issued', $name);
                }
            } else {
                $actions[] = sprintf('%s: would issue the renewal invoice', $name);
            }
        }

        // The stored status catches up with the coverage.
        $current = $this->subscriptions->find($id) ?? $s;
        $standing = Standing::of($current, $durations, $now);
        if ($standing->storedStatus() !== $current->status) {
            if ($apply) {
                $changed = $this->transaction->run(function () use ($id, $company): ?BillingState {
                    $locked = $this->subscriptions->lockForBilling($id);
                    $changed = $this->subscriptions->applyStanding($locked, 'billing tick');
                    if ($changed !== null && $company !== null && in_array($changed, [BillingState::Limited, BillingState::TrialEnded, BillingState::Suspended], true)) {
                        $this->outbox->queue('status_' . $changed->storedStatus()->value, 'status:' . $id . ':' . $changed->value . ':' . ($locked->periodEnd?->getTimestamp() ?? 0),
                            $company->contactEmail, ['company' => $company->name, 'instructions' => $this->settings->paymentInstructions()], $company->id, null);
                    }
                    return $changed;
                });
                if ($changed !== null) {
                    $actions[] = sprintf('%s: now %s', $name, $changed->value);
                }
            } else {
                $actions[] = sprintf('%s: would move from %s to %s', $name, $current->status->value, $standing->value);
            }
        }
        return $actions;
    }

    /**
     * Reminders for issued invoices with money still owed: on the due day, the day after, and 2 days before the grace ends.
     *
     * @return list<string>
     */
    private function reminders(bool $apply, \DateTimeImmutable $now): array
    {
        $actions = [];
        $issued = $this->invoiceRepo->issued(500);
        if ($issued === []) {
            return [];
        }
        $payments = $this->payments->forInvoices(array_map(static fn ($i): int => $i->id, $issued));
        $grace = $this->subscriptions->durations()->graceDays;
        foreach ($issued as $invoice) {
            $s = $this->subscriptions->find($invoice->subscriptionId);
            if ($s === null || !$s->isBilling()) {
                continue;
            }
            $balance = Balance::of($invoice->amountMinor, $payments[$invoice->id] ?? []);
            if ($balance <= 0) {
                continue;
            }
            $kinds = [];
            if ($now >= $invoice->dueAt) {
                $kinds[] = 'reminder_due';
            }
            if ($now >= $invoice->dueAt->modify('+1 day')) {
                $kinds[] = 'reminder_overdue';
            }
            if ($invoice->kind === InvoiceKind::Renewal && $invoice->coversStart !== null && $grace >= 2 && $now >= $invoice->coversStart->modify('+' . ($grace - 2) . ' days')) {
                $kinds[] = 'reminder_grace_ending';
            }
            if ($kinds === []) {
                continue;
            }
            $company = $this->companies->get($invoice->companyId);
            if ($company === null) {
                continue;
            }
            foreach ($kinds as $kind) {
                if (!$apply) {
                    continue; // dry run: reminders are not listed one by one
                }
                $facts = $this->invoices->facts($invoice, $company->name) + ['balance' => Minor::format($balance)];
                if ($this->outbox->queue($kind, 'reminder:' . $invoice->id . ':' . $kind, $company->contactEmail, $facts, $company->id, $invoice->id)) {
                    $actions[] = sprintf('%s: %s for %s', $company->name, str_replace('_', ' ', $kind), $invoice->number);
                }
            }
        }
        return $actions;
    }

    private function initialPaid(Subscription $s): bool
    {
        $initial = $this->invoiceRepo->liveInitial($s->id);
        return $initial !== null && $initial->status === InvoiceStatus::Paid;
    }

    private function price(int $planVersionId, BillingCycle $cycle): int
    {
        $version = $this->plans->version($planVersionId);
        if ($version === null) {
            return 0;
        }
        return $cycle === BillingCycle::Yearly ? $version->priceYearlyMinor : $version->priceMonthlyMinor;
    }
}
