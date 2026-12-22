<?php

namespace WfoHq\Billing\Application;

interface EffectRepository
{
    /** Whether the invoice's effect was applied; locks the row (or the gap) inside the transaction. */
    public function lockExists(int $invoiceId): bool;

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public function insert(int $invoiceId, int $subscriptionId, string $effect, array $before, array $after, int $appliedBy, \DateTimeImmutable $at): void;

    /** @return array{effect: string, before: array<string, mixed>, after: array<string, mixed>, applied_at: string}|null */
    public function find(int $invoiceId): ?array;
}
