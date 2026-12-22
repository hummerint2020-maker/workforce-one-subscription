<?php

namespace WfoHq\Billing\Domain;

use WfoHq\Subscriptions\Domain\BillingCycle;

final class Invoice
{
    public function __construct(
        public readonly int $id,
        public readonly string $number,
        public readonly int $companyId,
        public readonly int $subscriptionId,
        public readonly InvoiceKind $kind,
        public readonly int $planVersionId,
        public readonly BillingCycle $cycle,
        public readonly ?\DateTimeImmutable $coversStart,
        public readonly ?\DateTimeImmutable $coversEnd,
        public readonly int $subtotalMinor,
        public readonly int $taxMinor,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly InvoiceStatus $status,
        public readonly \DateTimeImmutable $issuedAt,
        public readonly \DateTimeImmutable $dueAt,
        public readonly ?\DateTimeImmutable $paidAt,
        public readonly string $voidReason,
    ) {
    }
}
