<?php

namespace WfoHq\Provisioning\Domain;

final class AgentToken
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $prefix,
        public readonly string $serverCode,
        public readonly string $allowedIp,
        public readonly string $baseDomain,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $lastUsedAt,
        public readonly string $lastIp,
        public readonly string $lastAgentVersion,
        public readonly ?\DateTimeImmutable $revokedAt,
    ) {
    }

    public function isActive(): bool
    {
        return $this->revokedAt === null;
    }

    /** Jobs this agent may take: its own server's, or jobs with no server set. */
    public function serves(string $serverCode): bool
    {
        return $serverCode === '' || $this->serverCode === '' || hash_equals($this->serverCode, $serverCode);
    }
}
