<?php

namespace WfoHq\Billing\Application;

interface EmailOutboxRepository
{
    /**
     * @param array<string, scalar|null> $row
     * @return bool false when the dedupe key was already queued
     */
    public function insert(array $row): bool;

    /**
     * Queued (or failed with tries left) emails, oldest first.
     * @return list<array<string, string|null>>
     */
    public function due(int $limit, int $maxAttempts): array;

    /** Takes a row for sending; false when another run took it first. */
    public function claim(int $id): bool;

    public function markSent(int $id, \DateTimeImmutable $at): void;

    public function markFailed(int $id, string $error): void;

    /** Puts a failed email back in the queue. */
    public function retry(int $id): bool;

    /** @return list<array<string, string|null>> newest first */
    public function recent(int $limit): array;

    public function failedCount(): int;
}
