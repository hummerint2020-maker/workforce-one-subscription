<?php

namespace WfoHq\Billing\Application;

use WfoHq\Billing\Domain\Balance;
use WfoHq\Billing\Domain\InvoiceStatus;
use WfoHq\Billing\Domain\Payment;
use WfoHq\Billing\Domain\PaymentKind;
use WfoHq\Billing\Domain\PaymentMethod;
use WfoHq\Billing\Domain\SourceRef;
use WfoHq\Companies\Application\CompanyService;
use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Audit\RequestContext;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Db\Transaction;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Money\Minor;
use WfoHq\Platform\Support\Reason;
use WfoHq\Subscriptions\Application\SubscriptionService;
use WfoHq\Subscriptions\Domain\BillingPeriod;

/**
 * Records a payment Ahmed received by hand, and refunds (docs/tasks/phase-6-invoices.md §3).
 * One transaction: subscription lock, then invoice lock, then the payment row (unique source + reference),
 * then the paid status and the effect, which runs once whatever repeats.
 */
final class PaymentService
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly CompanyService $companies,
        private readonly InvoiceRepository $invoices,
        private readonly PaymentRepository $payments,
        private readonly EffectApplier $effects,
        private readonly ActivationService $activation,
        private readonly EmailOutbox $outbox,
        private readonly Transaction $transaction,
        private readonly Audit $audit,
        private readonly Clock $clock,
        private readonly RequestContext $context,
    ) {
    }

    /**
     * @param string $amount as typed ("1500" or "1500.50")
     * @param string $receivedOn a Cairo date, Y-m-d
     * @return array{payment_id: int, balance_minor: int, effect: string, replayed: bool}
     */
    public function record(int $invoiceId, string $amount, string $method, string $sourceRef, string $receivedOn, string $note = ''): array
    {
        $amountMinor = Minor::parse($amount);
        if ($amountMinor <= 0) {
            throw new DomainError('payment.amount_invalid', 'The amount must be more than zero.');
        }
        $methodValue = PaymentMethod::tryFrom($method);
        if ($methodValue === null || !in_array($methodValue, PaymentMethod::manual(), true)) {
            throw new DomainError('payment.method_invalid', 'Pick how the money was paid.');
        }
        $ref = SourceRef::normalise($sourceRef);
        $received = $this->receivedAt($receivedOn);
        $note = mb_substr(trim($note), 0, 255);
        // Read which subscription to lock before the transaction starts: inside it, a plain read would fix the snapshot
        // before the lock wait, and rows committed meanwhile would stay invisible. After the lock, payments are read
        // with locking reads.
        $peek = $this->invoices->find($invoiceId);
        if ($peek === null) {
            throw new DomainError('invoice.not_found', 'That invoice does not exist.');
        }
        return $this->transaction->run(function () use ($peek, $invoiceId, $amountMinor, $methodValue, $ref, $received, $note): array {
            $s = $this->subscriptions->lockForBilling($peek->subscriptionId);
            $invoice = $this->invoices->find($invoiceId, true);
            if ($invoice === null || $invoice->status === InvoiceStatus::Void) {
                throw new DomainError('payment.invoice_void', 'This invoice is void; record the payment on a live invoice.');
            }
            $existing = $this->payments->bySourceRef('manual', $ref, true);
            if ($existing !== null) {
                if ($existing->invoiceId === $invoice->id && $existing->amountMinor === $amountMinor) {
                    $balance = Balance::of($invoice->amountMinor, $this->payments->forInvoice($invoice->id, true));
                    return ['payment_id' => $existing->id, 'balance_minor' => $balance, 'effect' => '', 'replayed' => true];
                }
                throw new DomainError('payment.ref_used', 'A payment with this reference is already recorded (on another invoice or with another amount).');
            }
            $actor = max(0, $this->context->actorUserId());
            $now = $this->clock->now();
            $id = $this->payments->insert([
                'invoice_id' => $invoice->id, 'subscription_id' => $s->id, 'company_id' => $s->companyId, 'kind' => PaymentKind::Payment->value,
                'amount_minor' => $amountMinor, 'currency' => 'EGP', 'method' => $methodValue->value, 'source' => 'manual', 'source_ref' => $ref,
                'received_at' => Dates::toDb($received), 'note' => $note, 'recorded_by' => $actor, 'created_at' => Dates::toDb($now),
            ]);
            if ($id === null) {
                throw new DomainError('payment.ref_used', 'A payment with this reference is already recorded.');
            }
            $balance = Balance::of($invoice->amountMinor, $this->payments->forInvoice($invoice->id, true));
            $this->audit->record('payment.recorded', 'payment', $id, [
                'invoice_id' => $invoice->id, 'number' => $invoice->number, 'amount_minor' => $amountMinor, 'method' => $methodValue->value,
                'source' => 'manual', 'source_ref' => $ref, 'balance_after_minor' => $balance,
            ]);
            $effect = '';
            if ($balance <= 0 && $invoice->status === InvoiceStatus::Issued) {
                $this->invoices->markPaid($invoice->id, $now);
                $this->audit->record('invoice.paid', 'invoice', $invoice->id, ['number' => $invoice->number]);
            }
            $paid = $this->invoices->find($invoice->id, true);
            if ($paid !== null && $paid->status === InvoiceStatus::Paid) {
                $effect = $this->effects->applyOnce($paid, $s, $this->activation->ready($s->companyId, $s), $actor);
            }
            $company = $this->companies->get($s->companyId);
            if ($company !== null) {
                $this->outbox->queue('payment_received', 'payment:' . $id, $company->contactEmail, [
                    'company' => $company->name, 'number' => $invoice->number, 'amount' => Minor::format($amountMinor), 'currency' => 'EGP',
                    'balance' => Minor::format(max(0, $balance)),
                ], $s->companyId, $invoice->id);
            }
            return ['payment_id' => $id, 'balance_minor' => $balance, 'effect' => $effect, 'replayed' => false];
        });
    }

    /** A refund never changes coverage; Ahmed changes the status by hand if needed. */
    public function refund(int $paymentId, string $amount, string $sourceRef, string $reason): int
    {
        $amountMinor = Minor::parse($amount);
        if ($amountMinor <= 0) {
            throw new DomainError('payment.amount_invalid', 'The amount must be more than zero.');
        }
        $ref = SourceRef::normalise($sourceRef);
        $reason = Reason::check($reason);
        $peek = $this->payments->find($paymentId);
        if ($peek === null) {
            throw new DomainError('payment.not_found', 'That payment does not exist.');
        }
        return $this->transaction->run(function () use ($peek, $paymentId, $amountMinor, $ref, $reason): int {
            $s = $this->subscriptions->lockForBilling($peek->subscriptionId);
            $invoice = $this->invoices->find($peek->invoiceId, true);
            $payment = $this->payments->find($paymentId, true);
            if ($invoice === null || $payment === null || $payment->kind !== PaymentKind::Payment) {
                throw new DomainError('payment.not_refundable', 'Only a payment received can be refunded.');
            }
            $left = Balance::refundable($payment, $this->payments->forInvoice($invoice->id, true));
            if ($amountMinor > $left) {
                throw new DomainError('payment.refund_too_large', sprintf('At most %s can still be refunded from this payment.', Minor::format($left)));
            }
            $now = $this->clock->now();
            $id = $this->payments->insert([
                'invoice_id' => $invoice->id, 'subscription_id' => $s->id, 'company_id' => $s->companyId, 'kind' => PaymentKind::Refund->value,
                'amount_minor' => -$amountMinor, 'currency' => 'EGP', 'method' => $payment->method, 'source' => 'manual', 'source_ref' => $ref,
                'refund_of_payment_id' => $payment->id, 'received_at' => Dates::toDb($now), 'note' => $reason,
                'recorded_by' => max(0, $this->context->actorUserId()), 'created_at' => Dates::toDb($now),
            ]);
            if ($id === null) {
                throw new DomainError('payment.ref_used', 'A payment with this reference is already recorded.');
            }
            $this->audit->record('payment.refunded', 'payment', $id, [
                'invoice_id' => $invoice->id, 'number' => $invoice->number, 'refund_of' => $payment->id, 'amount_minor' => $amountMinor, 'source_ref' => $ref, 'reason' => $reason,
            ]);
            return $id;
        });
    }

    /** @return list<Payment> */
    public function forInvoice(int $invoiceId): array
    {
        return $this->payments->forInvoice($invoiceId);
    }

    private function receivedAt(string $day): \DateTimeImmutable
    {
        $zone = new \DateTimeZone(BillingPeriod::ZONE);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($day), $zone);
        if ($date === false) {
            throw new DomainError('payment.date_invalid', 'Pick the day the money arrived.');
        }
        $today = $this->clock->now()->setTimezone($zone)->setTime(0, 0);
        if ($date > $today || $date < $today->modify('-366 days')) {
            throw new DomainError('payment.date_invalid', 'The day the money arrived cannot be in the future or more than a year ago.');
        }
        return $date->setTimezone(new \DateTimeZone('UTC'));
    }
}
