<?php

namespace WfoHq\Subscriptions\Domain;

use WfoHq\Plans\Domain\EntitlementCatalog;
use WfoHq\Plans\Domain\EntitlementSet;

/**
 * What a company may use right now: its plan version's entitlements, each replaced by an active override.
 * The one place this is worked out; the signed licence (phase 3) carries the result.
 */
final class EffectiveEntitlements
{
    /**
     * @param array<string, string> $values
     * @param array<string, int> $overrideIds key => the override that set it
     */
    private function __construct(private readonly array $values, private readonly array $overrideIds)
    {
    }

    /** @param list<Override> $overrides */
    public static function resolve(EntitlementSet $base, array $overrides, \DateTimeImmutable $now): self
    {
        $values = $base->all();
        $sources = [];
        usort($overrides, static fn (Override $a, Override $b): int => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id]);
        foreach ($overrides as $override) {
            if (!$override->isActiveAt($now) || !EntitlementCatalog::isKnown($override->key)) {
                continue;
            }
            $values[$override->key] = $override->value; // the newest active override for a key wins
            $sources[$override->key] = $override->id;
        }
        $ordered = [];
        foreach (EntitlementCatalog::keys() as $key) {
            if (isset($values[$key])) {
                $ordered[$key] = $values[$key];
            }
        }
        return new self($ordered, $sources);
    }

    public function limit(string $key): ?int
    {
        return isset($this->values[$key]) && EntitlementCatalog::isLimit($key) ? (int) $this->values[$key] : null;
    }

    /** true: the company admin may turn it on; false: kept off; null: HQ does not control it (a version older than the feature). */
    public function feature(string $name): ?bool
    {
        $value = $this->values['feature.' . $name] ?? null;
        return $value === null ? null : $value === '1';
    }

    /** The override id that set this key, or null when it comes from the plan. */
    public function overrideFor(string $key): ?int
    {
        return $this->overrideIds[$key] ?? null;
    }

    /** @return array<string, string> */
    public function all(): array
    {
        return $this->values;
    }
}
