<?php

namespace WfoHq\Plans\Application;

use WfoHq\Plans\Domain\EntitlementSet;
use WfoHq\Plans\Domain\Plan;
use WfoHq\Plans\Domain\PlanCode;
use WfoHq\Plans\Domain\PlanVersion;
use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Transaction;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Support\Reason;

/**
 * The plan catalog: plans, their priced versions and each version's entitlements.
 * A version a subscription has used never changes (see PlanVersion).
 */
final class PlanService
{
    public function __construct(
        private readonly PlanRepository $plans,
        private readonly Transaction $transaction,
        private readonly Audit $audit,
        private readonly Clock $clock,
    ) {
    }

    public function createPlan(string $code, string $nameAr, string $nameEn, bool $isPublic, int $sort): int
    {
        $code = PlanCode::check($code);
        $details = Plan::details($nameAr, $nameEn, $isPublic, $sort);
        return $this->transaction->run(function () use ($code, $details): int {
            if ($this->plans->planCodeExists($code)) {
                throw new DomainError('plan.code_taken', 'Another plan already uses the code ' . $code . '.');
            }
            $id = $this->plans->insertPlan(['code' => $code] + $details, $this->clock->now());
            $this->audit->record('plan.created', 'plan', $id, ['code' => $code] + $details);
            return $id;
        });
    }

    public function updatePlan(int $id, string $nameAr, string $nameEn, bool $isPublic, int $sort): void
    {
        $details = Plan::details($nameAr, $nameEn, $isPublic, $sort);
        $this->transaction->run(function () use ($id, $details): void {
            $plan = $this->requirePlan($id, true);
            $this->plans->updatePlan($id, $details);
            $this->audit->record('plan.updated', 'plan', $id, [
                'before' => ['name_ar' => $plan->nameAr, 'name_en' => $plan->nameEn, 'is_public' => $plan->isPublic, 'sort' => $plan->sort],
                'after'  => $details,
            ]);
        });
    }

    /**
     * @param array<string, string> $entitlements every catalog key
     * @param int|null $copiedFrom the version the form was copied from, for the record
     */
    public function createVersion(int $planId, int $monthlyMinor, int $yearlyMinor, string $currency, \DateTimeImmutable $validFrom, array $entitlements, ?int $copiedFrom = null): int
    {
        $prices = PlanVersion::prices($monthlyMinor, $yearlyMinor, $currency);
        $set = EntitlementSet::complete($entitlements);
        return $this->transaction->run(function () use ($planId, $prices, $validFrom, $set, $copiedFrom): int {
            $this->requirePlan($planId, true); // the plan row lock makes the next version number safe
            $number = $this->plans->nextVersionNumber($planId);
            $id = $this->plans->insertVersion($planId, $number, $prices, $validFrom, $set, $this->clock->now());
            $this->audit->record('plan_version.created', 'plan_version', $id, $prices + [
                'plan_id' => $planId, 'version' => $number, 'valid_from' => $validFrom->format('Y-m-d H:i:s'),
                'copied_from' => $copiedFrom, 'entitlements' => $set->all(),
            ]);
            return $id;
        });
    }

    /** @param array<string, string> $entitlements every catalog key */
    public function updateVersion(int $id, int $monthlyMinor, int $yearlyMinor, string $currency, \DateTimeImmutable $validFrom, array $entitlements): void
    {
        $prices = PlanVersion::prices($monthlyMinor, $yearlyMinor, $currency);
        $set = EntitlementSet::complete($entitlements);
        $this->transaction->run(function () use ($id, $prices, $validFrom, $set): void {
            // The row lock is shared with claimForSubscription(): an edit and a first use of the same version run one after the other.
            $version = $this->requireVersion($id, true);
            $version->assertEditable();
            $this->plans->updateVersion($id, $prices, $validFrom, $set, $this->clock->now());
            $this->audit->record('plan_version.updated', 'plan_version', $id, [
                'before' => [
                    'price_monthly_minor' => $version->priceMonthlyMinor, 'price_yearly_minor' => $version->priceYearlyMinor,
                    'currency' => $version->currency, 'valid_from' => $version->validFrom->format('Y-m-d H:i:s'),
                    'entitlements' => $version->entitlements->all(),
                ],
                'after' => $prices + ['valid_from' => $validFrom->format('Y-m-d H:i:s'), 'entitlements' => $set->all()],
            ]);
        });
    }

    public function retireVersion(int $id, string $reason): void
    {
        $reason = Reason::check($reason);
        $this->transaction->run(function () use ($id, $reason): void {
            $version = $this->requireVersion($id, true);
            $version->assertRetirable();
            $this->plans->markRetired($id, $this->clock->now());
            $this->audit->record('plan_version.retired', 'plan_version', $id, ['reason' => $reason]);
        });
    }

    /**
     * A new subscription takes this version: it must still be selectable, and from now on it never changes.
     * Runs inside the caller's transaction, so a cancelled subscription also cancels the mark.
     */
    public function claimForSubscription(int $versionId): PlanVersion
    {
        if (!$this->transaction->inTransaction()) {
            throw new \LogicException('claimForSubscription() must run inside the transaction that creates the subscription.');
        }
        $version = $this->requireVersion($versionId, true);
        $version->assertSelectable($this->clock->now());
        if (!$version->isUsed()) {
            $this->plans->markUsed($versionId, $this->clock->now());
        }
        return $version;
    }

    /** @return list<Plan> */
    public function plans(): array
    {
        return $this->plans->plans();
    }

    public function plan(int $id): ?Plan
    {
        return $this->plans->findPlan($id);
    }

    /** @return list<PlanVersion> */
    public function versionsOf(int $planId): array
    {
        return $this->plans->versionsOf($planId);
    }

    public function version(int $id): ?PlanVersion
    {
        return $this->plans->findVersion($id);
    }

    /**
     * @param list<int> $ids
     * @return array<int, PlanVersion>
     */
    public function versionsByIds(array $ids): array
    {
        return $this->plans->versionsByIds($ids);
    }

    /**
     * Versions a new subscription may take now, with their plan, for the add-company form.
     * @return list<array{plan: Plan, version: PlanVersion}>
     */
    public function selectableVersions(): array
    {
        $now = $this->clock->now();
        $out = [];
        foreach ($this->plans->plans() as $plan) {
            foreach ($this->plans->versionsOf($plan->id) as $version) {
                if (!$version->isRetired() && $version->validFrom <= $now) {
                    $out[] = ['plan' => $plan, 'version' => $version];
                }
            }
        }
        return $out;
    }

    private function requirePlan(int $id, bool $forUpdate = false): Plan
    {
        $plan = $this->plans->findPlan($id, $forUpdate);
        if ($plan === null) {
            throw new DomainError('plan.not_found', 'That plan does not exist.');
        }
        return $plan;
    }

    private function requireVersion(int $id, bool $forUpdate = false): PlanVersion
    {
        $version = $this->plans->findVersion($id, $forUpdate);
        if ($version === null) {
            throw new DomainError('plan_version.not_found', 'That plan version does not exist.');
        }
        return $version;
    }
}
