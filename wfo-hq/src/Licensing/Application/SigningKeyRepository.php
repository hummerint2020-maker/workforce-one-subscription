<?php

namespace WfoHq\Licensing\Application;

use WfoHq\Licensing\Domain\SigningKey;

interface SigningKeyRepository
{
    public function find(string $kid): ?SigningKey;

    /** @return list<SigningKey> oldest first */
    public function all(): array;

    /** Throws DomainError signing_key.exists when the kid or the public key is already registered. */
    public function insert(string $kid, string $publicKey, \DateTimeImmutable $now): void;

    public function retire(string $kid, \DateTimeImmutable $now): void;
}
