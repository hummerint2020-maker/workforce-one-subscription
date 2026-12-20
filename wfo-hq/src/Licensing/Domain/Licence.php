<?php

namespace WfoHq\Licensing\Domain;

final class Licence
{
    public function __construct(
        public readonly int $id,
        public readonly int $companyId,
        public readonly string $keyPrefix,
        public readonly string $siteHost,
        public readonly LicenceStatus $status,
        public readonly \DateTimeImmutable $issuedAt,
        public readonly ?\DateTimeImmutable $rotatedAt,
        public readonly ?\DateTimeImmutable $revokedAt,
        public readonly ?\DateTimeImmutable $lastCheckAt,
        public readonly string $lastIp,
        public readonly string $lastPluginVersion,
        public readonly ?int $lastEmployees,
        public readonly ?int $lastDailyWorkers,
        public readonly string $lastModeApplied,
        public readonly ?\DateTimeImmutable $lastModeAppliedAt,
        public readonly string $lastModeSent,
        public readonly string $refusedHost,
        public readonly ?\DateTimeImmutable $refusedAt,
    ) {
    }

    public function isActive(): bool
    {
        return $this->status === LicenceStatus::Active;
    }
}
