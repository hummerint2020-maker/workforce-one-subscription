<?php

namespace WfoHq\Billing\Application;

use WfoHq\Billing\Domain\Payment;

interface PaymentRepository
{
    /**
     * @param array<string, scalar|null> $row
     * @return int|null the id, or null when (source, source_ref) already exists
     */
    public function insert(array $row): ?int;

    public function find(int $id, bool $forUpdate = false): ?Payment;

    public function bySourceRef(string $source, string $sourceRef): ?Payment;

    /** @return list<Payment> in id order */
    public function forInvoice(int $invoiceId): array;

    /**
     * @param list<int> $invoiceIds
     * @return array<int, list<Payment>> invoice id => its payments
     */
    public function forInvoices(array $invoiceIds): array;

    /** @return list<Payment> recorded from $since, oldest first */
    public function since(\DateTimeImmutable $since, int $limit): array;
}
