<?php

namespace WfoHq\Provisioning\Application;

use WfoHq\Provisioning\Domain\AgentToken;

interface AgentTokenRepository
{
    /** @param array<string, scalar|null> $row */
    public function insert(array $row): int;

    public function findByHash(string $hash): ?AgentToken;

    public function find(int $id, bool $forUpdate = false): ?AgentToken;

    /** @return list<AgentToken> newest first */
    public function all(): array;

    public function revoke(int $id, int $by, string $reason, \DateTimeImmutable $at): void;

    /** Records the last use, at most once a minute. */
    public function touch(int $id, string $ip, string $version, \DateTimeImmutable $at): void;
}
