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
     * Queued emails, failed ones with tries left, and sends claimed before $staleBefore that never finished; oldest first.
     *
     * @return list<array<string, string|null>>
     */
    public function due(int $limit, int $maxAttempts, \DateTimeImmutable $staleBefore): array;

    /** Takes a row for sending; false when another run took it first. */
    public function claim(int $id, \DateTimeImmutable $at): bool;

    /** Keeps a queued email unsent (emails to companies were switched off). */
    public function suppress(int $id): void;

    public function markSent(int $id, \DateTimeImmutable $at): void;

    public function markFailed(int $id, string $error): void;

    /** Puts a failed email back in the queue. */
    public function retry(int $id): bool;

    /** @return list<array<string, string|null>> newest first */
    public function recent(int $limit): array;

    public function failedCount(): int;

    /** Deletes emails created before $before that are finished (sent or suppressed); returns how many. */
    public function purge(\DateTimeImmutable $before): int;
}
