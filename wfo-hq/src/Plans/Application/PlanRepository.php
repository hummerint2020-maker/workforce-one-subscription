<?php

namespace WfoHq\Plans\Application;

use WfoHq\Plans\Domain\EntitlementSet;
use WfoHq\Plans\Domain\Plan;
use WfoHq\Plans\Domain\PlanVersion;

interface PlanRepository
{
    /** @param array{code: string, name_ar: string, name_en: string, is_public: bool, sort: int} $plan */
    public function insertPlan(array $plan, \DateTimeImmutable $now): int;

    /** @param array{name_ar: string, name_en: string, is_public: bool, sort: int} $details */
    public function updatePlan(int $id, array $details): void;

    public function findPlan(int $id, bool $forUpdate = false): ?Plan;

    public function planCodeExists(string $code): bool;

    /** @return list<Plan> by sort */
    public function plans(): array;

    public function nextVersionNumber(int $planId): int;

    /** @param array{price_monthly_minor: int, price_yearly_minor: int, currency: string} $prices */
    public function insertVersion(int $planId, int $version, array $prices, \DateTimeImmutable $validFrom, EntitlementSet $entitlements, \DateTimeImmutable $now): int;

    /** @param array{price_monthly_minor: int, price_yearly_minor: int, currency: string} $prices */
    public function updateVersion(int $id, array $prices, \DateTimeImmutable $validFrom, EntitlementSet $entitlements, \DateTimeImmutable $now): void;

    public function findVersion(int $id, bool $forUpdate = false): ?PlanVersion;

    /** @return list<PlanVersion> newest first */
    public function versionsOf(int $planId): array;

    /**
     * @param list<int> $ids
     * @return array<int, PlanVersion>
     */
    public function versionsByIds(array $ids): array;

    public function markRetired(int $id, \DateTimeImmutable $now): void;

    public function markUsed(int $id, \DateTimeImmutable $now): void;
}
