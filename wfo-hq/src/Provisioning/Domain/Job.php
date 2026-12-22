<?php

namespace WfoHq\Provisioning\Domain;

final class Job
{
    /** @param array<string, string> $payload */
    public function __construct(
        public readonly int $id,
        public readonly int $companyId,
        public readonly JobType $type,
        public readonly JobStatus $status,
        public readonly string $serverCode,
        public readonly array $payload,
        public readonly ?int $agentId,
        public readonly string $claimTokenHash,
        public readonly string $claimRequestId,
        public readonly string $traceId,
        public readonly ?\DateTimeImmutable $claimedAt,
        public readonly ?\DateTimeImmutable $claimExpiresAt,
        public readonly ?\DateTimeImmutable $startedAt,
        public readonly string $stage,
        public readonly string $licencePrefix,
        public readonly int $attempts,
        public readonly string $resultCode,
        public readonly string $failedStep,
        public readonly string $siteUrl,
        public readonly string $resultHash,
        public readonly ?\DateTimeImmutable $finishedAt,
        public readonly string $reviewReason,
        public readonly ?\DateTimeImmutable $reviewedAt,
        public readonly ?int $retryOf,
        public readonly \DateTimeImmutable $createdAt,
        public readonly \DateTimeImmutable $updatedAt,
    ) {
    }

    public function started(): bool
    {
        return $this->startedAt !== null;
    }

    /** A late result or renew from the claim that ran out while running, before Ahmed looked at it. */
    public function lateClaimStillAccepted(): bool
    {
        return $this->status === JobStatus::NeedsReview && $this->reviewReason === 'claim_expired' && $this->reviewedAt === null;
    }
}
