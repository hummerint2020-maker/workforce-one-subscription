<?php

namespace WfoHq\Plans\Domain;

use WfoHq\Platform\Errors\DomainError;

/**
 * A plan version's complete entitlements: every catalog key with a valid value.
 */
final class EntitlementSet
{
    /** @param array<string, string> $values */
    private function __construct(private readonly array $values)
    {
    }

    /**
     * For a new or edited version: every catalog key is required and nothing else is allowed.
     * @param array<string, string> $values
     */
    public static function complete(array $values): self
    {
        $clean = [];
        foreach ($values as $key => $value) {
            $clean[(string) $key] = EntitlementCatalog::normalize((string) $key, (string) $value);
        }
        $missing = array_diff(EntitlementCatalog::keys(), array_keys($clean));
        if ($missing !== []) {
            throw new DomainError('entitlement.incomplete', 'Missing entitlements: ' . implode(', ', $missing));
        }
        return new self(self::ordered($clean));
    }

    /**
     * For a stored version read back: keys the catalog no longer knows are dropped and missing ones are left out
     * (an old version may predate a feature).
     *
     * @param array<string, string> $values
     */
    public static function stored(array $values): self
    {
        $clean = [];
        foreach ($values as $key => $value) {
            if (EntitlementCatalog::isKnown((string) $key)) {
                try {
                    $clean[(string) $key] = EntitlementCatalog::normalize((string) $key, (string) $value);
                } catch (DomainError) {
                    // A value edited by hand in the database: leave the key uncontrolled rather than guess.
                }
            }
        }
        return new self(self::ordered($clean));
    }

    public function get(string $key): ?string
    {
        return $this->values[$key] ?? null;
    }

    /** @return array<string, string> */
    public function all(): array
    {
        return $this->values;
    }

    /**
     * @param array<string, string> $values
     * @return array<string, string>
     */
    private static function ordered(array $values): array
    {
        $out = [];
        foreach (EntitlementCatalog::keys() as $key) {
            if (isset($values[$key])) {
                $out[$key] = $values[$key];
            }
        }
        return $out;
    }
}
