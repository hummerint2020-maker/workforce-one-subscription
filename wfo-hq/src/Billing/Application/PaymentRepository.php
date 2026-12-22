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

    /** $forUpdate: a locking read, so rows another transaction committed while this one waited are seen. */
    public function bySourceRef(string $source, string $sourceRef, bool $forUpdate = false): ?Payment;

    /** @return list<Payment> in id order */
    public function forInvoice(int $invoiceId, bool $forUpdate = false): array;

    /**
     * @param list<int> $invoiceIds
     * @return array<int, list<Payment>> invoice id => its payments
     */
    public function forInvoices(array $invoiceIds, bool $forUpdate = false): array;

    /** @return list<Payment> recorded from $since, oldest first */
    public function since(\DateTimeImmutable $since, int $limit): array;
}
