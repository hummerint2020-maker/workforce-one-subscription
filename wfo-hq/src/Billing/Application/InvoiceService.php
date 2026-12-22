<?php

namespace WfoHq\Billing\Application;

use WfoHq\Billing\Domain\Balance;
use WfoHq\Billing\Domain\Invoice;
use WfoHq\Billing\Domain\InvoiceKind;
use WfoHq\Billing\Domain\InvoiceNumber;
use WfoHq\Billing\Domain\InvoiceStatus;
use WfoHq\Billing\Domain\PaymentKind;
use WfoHq\Billing\Domain\PaymentMethod;
use WfoHq\Companies\Application\CompanyService;
use WfoHq\Plans\Application\PlanService;
use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Audit\RequestContext;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Db\Transaction;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Money\Minor;
use WfoHq\Platform\Support\Reason;
use WfoHq\Subscriptions\Application\SubscriptionService;
use WfoHq\Subscriptions\Domain\BillingCycle;
use WfoHq\Subscriptions\Domain\BillingPeriod;
use WfoHq\Subscriptions\Domain\BillingState;
use WfoHq\Subscriptions\Domain\Standing;
use WfoHq\Subscriptions\Domain\Subscription;
use WfoHq\Subscriptions\Domain\SubscriptionStatus;

/**
 * Issues and voids invoices (docs/tasks/phase-6-invoices.md §3). Lock order: subscription, counter, invoices, payments.
 */
final class InvoiceService
{
    public const PER_PAGE = 30;

    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly PlanService $plans,
        private readonly CompanyService $companies,
        private readonly InvoiceRepository $invoices,
        private readonly PaymentRepository $payments,
        private readonly EffectApplier $effects,
        private readonly ActivationService $activation,
        private readonly EmailOutbox $outbox,
        private readonly TaxPolicy $tax,
        private readonly BillingSettings $settings,
        private readonly Transaction $transaction,
        private readonly Audit $audit,
        private readonly Clock $clock,
        private readonly RequestContext $context,
    ) {
    }

    /**
     * The first invoice of a subscription (a new company, or a trial that should turn paid).
     *
     * @return int the invoice id; 0 when $automatic and the price is 0 (the cron never issues a zero invoice)
     */
    public function issueInitial(int $subscriptionId, string $reason, bool $automatic = false): int
    {
        $reason = $automatic ? $reason : Reason::check($reason);
        return $this->transaction->run(function () use ($subscriptionId, $reason, $automatic): int {
            $s = $this->subscriptions->lockForBilling($subscriptionId);
            if ($s->status === SubscriptionStatus::Cancelled) {
                throw new DomainError('invoice.subscription_cancelled', 'This subscription is cancelled.');
            }
            if ($s->periodEnd !== null) {
                throw new DomainError('invoice.initial_not_needed', 'This subscription already has a paid period: issue a renewal invoice instead.');
            }
            if ($this->invoices->liveInitial($s->id) !== null) {
                throw new DomainError('invoice.initial_exists', 'This subscription already has a first invoice.');
            }
            $subtotal = $this->price($s->planVersionId, $s->cycle);
            if ($automatic && $subtotal === 0) {
                return 0;
            }
            $due = $this->clock->now()->modify('+' . $this->settings->initialDueDays() . ' days');
            return $this->create($s, InvoiceKind::Initial, $s->planVersionId, $s->cycle, null, null, $subtotal, $due, null, $reason);
        });
    }

    /**
     * The invoice for the next period. null when that period already has one (the cron), or, when $automatic,
     * when the price is 0 or the subscription is suspended (it restarts on payment instead).
     */
    public function issueRenewal(int $subscriptionId, bool $automatic, string $reason = ''): ?int
    {
        $reason = $automatic ? 'billing: renewal due' : Reason::check($reason);
        return $this->transaction->run(function () use ($subscriptionId, $automatic, $reason): ?int {
            $s = $this->subscriptions->lockForBilling($subscriptionId);
            $anchor = $s->anchor();
            if ($s->periodEnd === null || $anchor === null) {
                throw new DomainError('invoice.no_period', 'This subscription has no period yet: issue its first invoice instead.');
            }
            if ($s->status === SubscriptionStatus::Cancelled) {
                throw new DomainError('invoice.subscription_cancelled', 'This subscription is cancelled.');
            }
            $state = Standing::of($s, $this->subscriptions->durations(), $this->clock->now());
            if ($automatic && $state === BillingState::Suspended) {
                return null;
            }
            $planVersionId = $s->nextPlanVersionId ?? $s->planVersionId;
            $cycle = $s->nextCycle ?? $s->cycle;
            $start = $s->periodEnd;
            $end = BillingPeriod::next($start, $anchor, $cycle);
            $key = $s->id . ':' . $start->getTimestamp();
            if ($automatic && $this->invoices->renewalKeyUsed($key)) {
                return null;
            }
            $subtotal = $this->price($planVersionId, $cycle);
            if ($automatic && $subtotal === 0) {
                return null;
            }
            return $this->create($s, InvoiceKind::Renewal, $planVersionId, $cycle, $start, $end, $subtotal, $start, $key, $reason);
        });
    }

    public function void(int $invoiceId, string $reason): void
    {
        $reason = Reason::check($reason);
        $peek = $this->invoices->find($invoiceId); // before the transaction: see PaymentService::record()
        if ($peek === null) {
            throw new DomainError('invoice.not_found', 'That invoice does not exist.');
        }
        $this->transaction->run(function () use ($peek, $invoiceId, $reason): void {
            $this->subscriptions->lockForBilling($peek->subscriptionId);
            $invoice = $this->invoices->find($invoiceId, true);
            if ($invoice === null || $invoice->status === InvoiceStatus::Void) {
                throw new DomainError('invoice.already_void', 'This invoice is already void.');
            }
            $payments = $this->payments->forInvoice($invoice->id, true);
            if ($payments !== [] || $invoice->status === InvoiceStatus::Paid) {
                throw new DomainError('invoice.has_money', 'Money was recorded on this invoice, so it cannot be voided. Refund it first if needed.');
            }
            $this->invoices->markVoid($invoice->id, $reason, $this->clock->now());
            $this->audit->record('invoice.voided', 'invoice', $invoice->id, ['number' => $invoice->number, 'amount_minor' => $invoice->amountMinor, 'reason' => $reason]);
        });
    }

    public function get(int $id): ?Invoice
    {
        return $this->invoices->find($id);
    }

    /** @return list<Invoice> */
    public function forSubscription(int $subscriptionId): array
    {
        return $this->invoices->forSubscription($subscriptionId);
    }

    /** @return array{rows: list<Invoice>, total: int} */
    public function page(string $status, string $search, int $page): array
    {
        $search = trim($search);
        $companyIds = [];
        if ($search !== '') {
            foreach ($this->companies->page('', $search, 1)['rows'] as $company) {
                $companyIds[] = $company->id;
            }
        }
        return $this->invoices->page($status, $search, $companyIds, max(1, $page), self::PER_PAGE, $this->clock->now());
    }

    /** Money left on a subscription's invoices beyond what they cost (credit), as a positive number. */
    public function creditOf(int $subscriptionId): int
    {
        $credit = 0;
        $live = $this->invoices->liveForSubscription($subscriptionId);
        $ids = array_map(static fn (Invoice $i): int => $i->id, $live);
        $payments = $this->payments->forInvoices($ids);
        $reviewed = $this->effects->reviewed($ids);
        foreach ($live as $invoice) {
            $balance = Balance::of(in_array($invoice->id, $reviewed, true) ? 0 : $invoice->amountMinor, $payments[$invoice->id] ?? []);
            if ($balance < 0) {
                $credit -= $balance;
            }
        }
        return $credit;
    }

    private function create(Subscription $s, InvoiceKind $kind, int $planVersionId, BillingCycle $cycle, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end, int $subtotal, \DateTimeImmutable $due, ?string $renewalKey, string $reason): int
    {
        if ($planVersionId !== $s->planVersionId) {
            $this->plans->claimForSubscription($planVersionId); // freezes the version the invoice prices
        }
        $now = $this->clock->now();
        $series = InvoiceNumber::series($now);
        $number = InvoiceNumber::format($series, $this->invoices->nextNumber($series));
        $tax = max(0, min($subtotal, $this->tax->taxMinor($subtotal, $planVersionId)));
        $amount = $subtotal + $tax;
        $id = $this->invoices->insert([
            'number' => $number, 'company_id' => $s->companyId, 'subscription_id' => $s->id, 'kind' => $kind->value,
            'plan_version_id' => $planVersionId, 'billing_cycle' => $cycle->value,
            'covers_start' => $start !== null ? Dates::toDb($start) : null, 'covers_end' => $end !== null ? Dates::toDb($end) : null,
            'subtotal_minor' => $subtotal, 'tax_minor' => $tax, 'amount_minor' => $amount, 'currency' => 'EGP', 'status' => InvoiceStatus::Issued->value,
            'issued_at' => Dates::toDb($now), 'due_at' => Dates::toDb($due), 'renewal_key' => $renewalKey,
            'created_by' => max(0, $this->context->actorUserId()), 'created_at' => Dates::toDb($now), 'updated_at' => Dates::toDb($now),
        ]);
        if ($id === null) {
            throw new DomainError('invoice.duplicate', $kind === InvoiceKind::Renewal ? 'That period already has an invoice.' : 'This subscription already has a first invoice.');
        }
        $this->audit->record('invoice.issued', 'invoice', $id, [
            'number' => $number, 'kind' => $kind->value, 'subscription_id' => $s->id, 'company_id' => $s->companyId,
            'period' => $start !== null ? $start->format('Y-m-d') . '/' . ($end?->format('Y-m-d') ?? '') : '', 'amount_minor' => $amount,
            'plan_version_id' => $planVersionId, 'reason' => $reason,
        ]);
        $this->applyCredit($s, $id);
        $invoice = $this->invoices->find($id, true);
        if ($invoice !== null && Balance::of($invoice->amountMinor, $this->payments->forInvoice($id)) <= 0) {
            $this->invoices->markPaid($id, $now);
            $this->audit->record('invoice.paid', 'invoice', $id, ['number' => $number, 'by' => 'credit or zero amount']);
            $paid = $this->invoices->find($id, true);
            if ($paid !== null) {
                $this->effects->applyOnce($paid, $s, $this->activation->ready($s->companyId, $s), max(0, $this->context->actorUserId()));
            }
        }
        $company = $this->companies->get($s->companyId);
        if ($company !== null && $invoice !== null) {
            $this->outbox->queue('invoice_issued', 'issued:' . $id, $company->contactEmail, $this->facts($invoice, $company->name), $s->companyId, $id);
        }
        return $id;
    }

    /** Moves money overpaid on this subscription's older invoices onto the new one (paired credit rows). */
    private function applyCredit(Subscription $s, int $newId): void
    {
        $live = $this->invoices->liveForSubscription($s->id, true);
        $ids = array_map(static fn (Invoice $i): int => $i->id, $live);
        $payments = $this->payments->forInvoices($ids, true);
        $reviewed = $this->effects->reviewed($ids); // their payment changed nothing: all of it is credit
        $target = null;
        foreach ($live as $invoice) {
            if ($invoice->id === $newId) {
                $target = $invoice;
            }
        }
        if ($target === null) {
            return;
        }
        $due = Balance::of($target->amountMinor, $payments[$newId] ?? []);
        $now = Dates::toDb($this->clock->now());
        foreach ($live as $from) {
            if ($due <= 0 || $from->id === $newId) {
                continue;
            }
            $credit = -Balance::of(in_array($from->id, $reviewed, true) ? 0 : $from->amountMinor, $payments[$from->id] ?? []);
            if ($credit <= 0) {
                continue;
            }
            $move = min($credit, $due);
            $common = ['subscription_id' => $s->id, 'company_id' => $s->companyId, 'currency' => 'EGP', 'method' => PaymentMethod::Credit->value,
                'source' => 'credit', 'received_at' => $now, 'recorded_by' => max(0, $this->context->actorUserId()), 'created_at' => $now];
            $out = $this->payments->insert($common + ['invoice_id' => $from->id, 'kind' => PaymentKind::CreditOut->value, 'amount_minor' => -$move, 'source_ref' => 'OUT:' . $from->id . ':' . $newId, 'note' => 'credit to invoice ' . $target->number]);
            $in = $this->payments->insert($common + ['invoice_id' => $newId, 'kind' => PaymentKind::CreditIn->value, 'amount_minor' => $move, 'source_ref' => 'IN:' . $from->id . ':' . $newId, 'note' => 'credit from invoice ' . $from->number]);
            if ($out === null || $in === null) {
                throw new DomainError('invoice.credit_moved', 'That credit was already moved; nothing was saved.');
            }
            $this->audit->record('invoice.credit_applied', 'invoice', $newId, ['from_invoice' => $from->number, 'to_invoice' => $target->number, 'amount_minor' => $move]);
            $due -= $move;
        }
    }

    private function price(int $planVersionId, BillingCycle $cycle): int
    {
        $version = $this->plans->version($planVersionId);
        if ($version === null) {
            throw new DomainError('invoice.plan_missing', 'The subscription\'s plan version was not found.');
        }
        return $cycle === BillingCycle::Yearly ? $version->priceYearlyMinor : $version->priceMonthlyMinor;
    }

    /** @return array<string, string> */
    public function facts(Invoice $invoice, string $companyName): array
    {
        return [
            'company' => $companyName, 'number' => $invoice->number, 'amount' => Minor::format($invoice->amountMinor), 'currency' => $invoice->currency,
            'due' => $invoice->dueAt->setTimezone(new \DateTimeZone(BillingPeriod::ZONE))->format('Y-m-d'),
            'period' => $invoice->coversStart !== null && $invoice->coversEnd !== null
                ? $invoice->coversStart->setTimezone(new \DateTimeZone(BillingPeriod::ZONE))->format('Y-m-d') . ' – ' . $invoice->coversEnd->modify('-1 second')->setTimezone(new \DateTimeZone(BillingPeriod::ZONE))->format('Y-m-d')
                : '',
            'instructions' => $this->settings->paymentInstructions(),
        ];
    }
}
