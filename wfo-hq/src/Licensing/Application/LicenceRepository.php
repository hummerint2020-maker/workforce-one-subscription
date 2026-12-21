<?php

namespace WfoHq\Licensing\Application;

use WfoHq\Licensing\Domain\Checkin;
use WfoHq\Licensing\Domain\Licence;

interface LicenceRepository
{
    public function forCompany(int $companyId, bool $forUpdate = false): ?Licence;

    /** The active licence whose key has this SHA-256, or null. */
    public function activeByHash(string $hash): ?Licence;

    /** Locks the licence row; false when it no longer has this key or is no longer active. */
    public function lockActive(int $id, string $hash): bool;

    /** @return int the new id; throws DomainError licence.exists when the company already has one */
    public function insert(int $companyId, string $hash, string $prefix, \DateTimeImmutable $now): int;

    /** A new key in place of the old one (rotate, or issue again after a revoke): the licence becomes active. */
    public function replaceKey(int $id, string $hash, string $prefix, \DateTimeImmutable $now): void;

    public function revoke(int $id, \DateTimeImmutable $now): void;

    /** Binds an unbound licence to $host; false when it was already bound (by another request). */
    public function bindSite(int $id, string $host, \DateTimeImmutable $now): bool;

    /** Clears the binding and the last refused host. */
    public function resetSite(int $id, \DateTimeImmutable $now): void;

    public function noteRefusedSite(int $id, string $host, \DateTimeImmutable $now): void;

    /** One check: a checkins row and the licence's last_* columns. */
    public function recordCheck(int $id, Checkin $checkin): void;

    /** @return list<Checkin> newest first */
    public function recentCheckins(int $id, int $limit): array;

    /** Deletes up to $limit checkins older than $before; returns how many. */
    public function purgeCheckins(\DateTimeImmutable $before, int $limit): int;
}
