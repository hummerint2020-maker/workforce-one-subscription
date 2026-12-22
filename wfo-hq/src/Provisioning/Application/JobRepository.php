<?php

namespace WfoHq\Provisioning\Application;

use WfoHq\Provisioning\Domain\Job;

interface JobRepository
{
    /**
     * @param array<string, scalar|null> $row
     * @return int|null the id, or null when the company already has an open job of that type
     */
    public function insert(array $row): ?int;

    public function find(int $id, bool $forUpdate = false): ?Job;

    /** @param array<string, scalar|null> $fields columns to change (updated_at is set too) */
    public function update(int $id, array $fields, \DateTimeImmutable $now): void;

    /**
     * The oldest queued job of these types that the agent may take.
     *
     * @param list<string> $types
     */
    public function oldestQueued(array $types, string $serverCode): ?Job;

    /** @return list<int> claimed or running jobs whose claim ran out before $now */
    public function expiredClaims(\DateTimeImmutable $now, int $limit): array;

    /** @return list<Job> newest first */
    public function forCompany(int $companyId, int $limit = 20): array;

    /** @return array{rows: list<Job>, total: int} */
    public function page(string $status, int $page, int $perPage): array;

    /**
     * Jobs that need Ahmed: unreviewed needs_review and failed jobs, and jobs queued since before $queuedBefore.
     *
     * @return list<Job>
     */
    public function review(\DateTimeImmutable $queuedBefore, int $limit = 100): array;

    /** Whether the company ever had a job of this type with this status. */
    public function exists(int $companyId, string $type, string $status): bool;
}
