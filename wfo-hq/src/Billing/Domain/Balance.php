<?php

namespace WfoHq\Billing\Domain;

/** What is still owed on an invoice: its amount minus the signed payments. Below zero is credit. */
final class Balance
{
    /** @param list<Payment> $payments */
    public static function of(int $amountMinor, array $payments): int
    {
        $paid = 0;
        foreach ($payments as $payment) {
            $paid += $payment->amountMinor;
        }
        return $amountMinor - $paid;
    }

    /**
     * How much of one payment can still be refunded: what is left of it after its refunds, and never more than the
     * money still on the invoice (credit moved to another invoice has been used there).
     *
     * @param list<Payment> $payments every row of the payment's invoice
     */
    public static function refundable(Payment $payment, array $payments): int
    {
        $onInvoice = 0;
        foreach ($payments as $row) {
            if ($row->kind !== PaymentKind::CreditIn) {
                $onInvoice += $row->amountMinor;
            }
        }
        return max(0, min($payment->amountMinor - self::refundedFrom($payment->id, $payments), $onInvoice));
    }

    /**
     * Money refunded so far against one payment (a positive number).
     *
     * @param list<Payment> $payments
     */
    public static function refundedFrom(int $paymentId, array $payments): int
    {
        $refunded = 0;
        foreach ($payments as $payment) {
            if ($payment->kind === PaymentKind::Refund && $payment->refundOf === $paymentId) {
                $refunded -= $payment->amountMinor;
            }
        }
        return $refunded;
    }
}
