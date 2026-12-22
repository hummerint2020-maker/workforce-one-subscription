<?php

namespace WfoHq\Billing\Application;

use WfoHq\Billing\Domain\Invoice;

interface InvoiceRepository
{
    /**
     * Inserts an invoice unless a live one already holds its renewal or initial slot.
     *
     * @param array<string, scalar|null> $row
     * @return int|null the id, or null when the database refused a duplicate
     */
    public function insert(array $row): ?int;

    public function find(int $id, bool $forUpdate = false): ?Invoice;

    /** Any invoice (void ones too) with this renewal key: the cron never issues a period twice. */
    public function renewalKeyUsed(string $renewalKey): bool;

    /** The live initial invoice of a subscription. */
    public function liveInitial(int $subscriptionId, bool $forUpdate = false): ?Invoice;

    /** @return list<Invoice> newest first */
    public function forSubscription(int $subscriptionId, int $limit = 50): array;

    /**
     * Not void, in id order: for credit and reminders.
     * @return list<Invoice>
     */
    public function liveForSubscription(int $subscriptionId, bool $forUpdate = false): array;

    /**
     * Issued (not paid, not void) invoices of every subscription, for reminders.
     * @return list<Invoice>
     */
    public function issued(int $limit): array;

    /**
     * @param list<int> $companyIds companies whose name matched the search
     * @return array{rows: list<Invoice>, total: int}
     */
    public function page(string $status, string $search, array $companyIds, int $page, int $perPage, \DateTimeImmutable $now): array;

    public function markPaid(int $id, \DateTimeImmutable $at): void;

    public function markVoid(int $id, string $reason, \DateTimeImmutable $at): void;

    public function setCovers(int $id, \DateTimeImmutable $start, \DateTimeImmutable $end, \DateTimeImmutable $now): void;

    /** The next number of a series, under a row lock on its counter (inside the issue transaction). */
    public function nextNumber(string $series): int;
}
