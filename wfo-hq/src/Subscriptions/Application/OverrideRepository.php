<?php

namespace WfoHq\Subscriptions\Application;

use WfoHq\Subscriptions\Domain\Override;

interface OverrideRepository
{
    public function insert(int $companyId, string $key, string $value, string $reason, \DateTimeImmutable $expiresAt, int $createdBy, \DateTimeImmutable $now): int;

    public function find(int $id, bool $forUpdate = false): ?Override;

    /**
     * Not ended and not expired at $now.
     * @return list<Override>
     */
    public function activeFor(int $companyId, \DateTimeImmutable $now): array;

    /**
     * Newest first, ended and expired ones included.
     * @return list<Override>
     */
    public function recentFor(int $companyId, int $limit): array;

    /**
     * Ends it if it is not ended yet.
     *
     * @return int 1 when this call ended it, 0 when it was already ended
     */
    public function markEnded(int $id, int $endedBy, \DateTimeImmutable $now): int;
}
