<?php

namespace WfoHq\Plans\Infrastructure;

use WfoHq\Plans\Application\PlanRepository;
use WfoHq\Plans\Domain\EntitlementSet;
use WfoHq\Plans\Domain\Plan;
use WfoHq\Plans\Domain\PlanVersion;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Db\Db;

final class WpdbPlanRepository implements PlanRepository
{
    public function __construct(private readonly Db $db)
    {
    }

    public function insertPlan(array $plan, \DateTimeImmutable $now): int
    {
        return $this->db->insert($this->db->table('plans'), [
            'code' => $plan['code'], 'name_ar' => $plan['name_ar'], 'name_en' => $plan['name_en'],
            'is_public' => $plan['is_public'] ? 1 : 0, 'sort' => $plan['sort'], 'created_at' => Dates::toDb($now),
        ], ['%s', '%s', '%s', '%d', '%d', '%s']);
    }

    public function updatePlan(int $id, array $details): void
    {
        $this->db->exec(
            'UPDATE %i SET name_ar = %s, name_en = %s, is_public = %d, sort = %d WHERE id = %d',
            $this->db->table('plans'),
            $details['name_ar'],
            $details['name_en'],
            $details['is_public'] ? 1 : 0,
            $details['sort'],
            $id
        );
    }

    public function findPlan(int $id, bool $forUpdate = false): ?Plan
    {
        $row = $this->db->row('SELECT * FROM %i WHERE id = %d' . ($forUpdate ? ' FOR UPDATE' : ''), $this->db->table('plans'), $id);
        return $row === null ? null : self::plan($row);
    }

    public function planCodeExists(string $code): bool
    {
        return $this->db->var('SELECT id FROM %i WHERE code = %s', $this->db->table('plans'), $code) !== null;
    }

    public function plans(): array
    {
        return array_map([self::class, 'plan'], $this->db->rows('SELECT * FROM %i ORDER BY sort, id', $this->db->table('plans')));
    }

    public function nextVersionNumber(int $planId): int
    {
        return (int) $this->db->var('SELECT COALESCE(MAX(version), 0) + 1 FROM %i WHERE plan_id = %d', $this->db->table('plan_versions'), $planId);
    }

    public function insertVersion(int $planId, int $version, array $prices, \DateTimeImmutable $validFrom, EntitlementSet $entitlements, \DateTimeImmutable $now): int
    {
        $id = $this->db->insert($this->db->table('plan_versions'), [
            'plan_id' => $planId, 'version' => $version,
            'price_monthly_minor' => $prices['price_monthly_minor'], 'price_yearly_minor' => $prices['price_yearly_minor'],
            'currency' => $prices['currency'], 'valid_from' => Dates::toDb($validFrom),
            'created_at' => Dates::toDb($now), 'updated_at' => Dates::toDb($now),
        ], ['%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s']);
        $this->writeEntitlements($id, $entitlements);
        return $id;
    }

    public function updateVersion(int $id, array $prices, \DateTimeImmutable $validFrom, EntitlementSet $entitlements, \DateTimeImmutable $now): void
    {
        $this->db->exec(
            'UPDATE %i SET price_monthly_minor = %d, price_yearly_minor = %d, currency = %s, valid_from = %s, updated_at = %s WHERE id = %d',
            $this->db->table('plan_versions'),
            $prices['price_monthly_minor'],
            $prices['price_yearly_minor'],
            $prices['currency'],
            Dates::toDb($validFrom),
            Dates::toDb($now),
            $id
        );
        $this->db->exec('DELETE FROM %i WHERE plan_version_id = %d', $this->db->table('plan_entitlements'), $id);
        $this->writeEntitlements($id, $entitlements);
    }

    public function findVersion(int $id, bool $forUpdate = false): ?PlanVersion
    {
        $row = $this->db->row('SELECT * FROM %i WHERE id = %d' . ($forUpdate ? ' FOR UPDATE' : ''), $this->db->table('plan_versions'), $id);
        if ($row === null) {
            return null;
        }
        return self::version($row, $this->entitlementsOf([$id])[$id] ?? []);
    }

    public function versionsOf(int $planId): array
    {
        $rows = $this->db->rows('SELECT * FROM %i WHERE plan_id = %d ORDER BY version DESC', $this->db->table('plan_versions'), $planId);
        return $this->hydrate($rows);
    }

    public function versionsByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $this->db->rows("SELECT * FROM %i WHERE id IN ({$placeholders})", $this->db->table('plan_versions'), ...$ids);
        $out = [];
        foreach ($this->hydrate($rows) as $version) {
            $out[$version->id] = $version;
        }
        return $out;
    }

    public function markRetired(int $id, \DateTimeImmutable $now): void
    {
        $this->db->exec('UPDATE %i SET retired_at = %s, updated_at = %s WHERE id = %d', $this->db->table('plan_versions'), Dates::toDb($now), Dates::toDb($now), $id);
    }

    public function markUsed(int $id, \DateTimeImmutable $now): void
    {
        $this->db->exec('UPDATE %i SET first_used_at = %s WHERE id = %d AND first_used_at IS NULL', $this->db->table('plan_versions'), Dates::toDb($now), $id);
    }

    private function writeEntitlements(int $versionId, EntitlementSet $entitlements): void
    {
        foreach ($entitlements->all() as $key => $value) {
            $this->db->insert($this->db->table('plan_entitlements'), [
                'plan_version_id' => $versionId, 'ent_key' => $key, 'ent_value' => $value,
            ], ['%d', '%s', '%s']);
        }
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, string>>
     */
    private function entitlementsOf(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $this->db->rows("SELECT plan_version_id, ent_key, ent_value FROM %i WHERE plan_version_id IN ({$placeholders})", $this->db->table('plan_entitlements'), ...$ids);
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['plan_version_id']][(string) $row['ent_key']] = (string) $row['ent_value'];
        }
        return $out;
    }

    /**
     * @param list<array<string, string|null>> $rows
     * @return list<PlanVersion>
     */
    private function hydrate(array $rows): array
    {
        $entitlements = $this->entitlementsOf(array_map(static fn (array $r): int => (int) $r['id'], $rows));
        $out = [];
        foreach ($rows as $row) {
            $out[] = self::version($row, $entitlements[(int) $row['id']] ?? []);
        }
        return $out;
    }

    /** @param array<string, string|null> $row */
    private static function plan(array $row): Plan
    {
        return new Plan((int) $row['id'], (string) $row['code'], (string) $row['name_ar'], (string) $row['name_en'], (bool) (int) $row['is_public'], (int) $row['sort']);
    }

    /**
     * @param array<string, string|null> $row
     * @param array<string, string> $entitlements
     */
    private static function version(array $row, array $entitlements): PlanVersion
    {
        return new PlanVersion(
            (int) $row['id'],
            (int) $row['plan_id'],
            (int) $row['version'],
            (int) $row['price_monthly_minor'],
            (int) $row['price_yearly_minor'],
            (string) $row['currency'],
            Dates::required($row['valid_from']),
            Dates::fromDb($row['retired_at']),
            Dates::fromDb($row['first_used_at']),
            EntitlementSet::stored($entitlements)
        );
    }
}
