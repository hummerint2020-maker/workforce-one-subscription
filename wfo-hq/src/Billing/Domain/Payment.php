<?php

namespace WfoHq\Billing\Domain;

final class Payment
{
    public function __construct(
        public readonly int $id,
        public readonly int $invoiceId,
        public readonly int $subscriptionId,
        public readonly int $companyId,
        public readonly PaymentKind $kind,
        public readonly int $amountMinor,
        public readonly string $method,
        public readonly string $source,
        public readonly string $sourceRef,
        public readonly ?int $refundOf,
        public readonly \DateTimeImmutable $receivedAt,
        public readonly string $note,
        public readonly int $recordedBy,
    ) {
    }
}
