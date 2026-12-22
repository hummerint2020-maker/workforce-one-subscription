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
