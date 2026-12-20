<?php

namespace WfoHq\Subscriptions\Domain;

/**
 * A temporary exception to a company's plan, e.g. 110 employees until the end of the month.
 * It replaces the plan's value while it is active.
 */
final class Override
{
    public function __construct(
        public readonly int $id,
        public readonly int $companyId,
        public readonly string $key,
        public readonly string $value,
        public readonly string $reason,
        public readonly \DateTimeImmutable $expiresAt,
        public readonly ?\DateTimeImmutable $endedAt,
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }

    /** Active until it is ended by hand or its expiry moment arrives (the expiry moment itself is already expired). */
    public function isActiveAt(\DateTimeImmutable $now): bool
    {
        return $this->endedAt === null && $now < $this->expiresAt;
    }
}
