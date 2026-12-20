<?php

namespace WfoHq\Plans\Domain;

use WfoHq\Platform\Errors\DomainError;

/**
 * One priced version of a plan with its entitlements. Once a subscription has used it (first_used_at),
 * it never changes: a change is a new version, so an existing customer never changes without knowing.
 */
final class PlanVersion
{
    public const CURRENCIES = ['EGP'];

    public function __construct(
        public readonly int $id,
        public readonly int $planId,
        public readonly int $version,
        public readonly int $priceMonthlyMinor,
        public readonly int $priceYearlyMinor,
        public readonly string $currency,
        public readonly \DateTimeImmutable $validFrom,
        public readonly ?\DateTimeImmutable $retiredAt,
        public readonly ?\DateTimeImmutable $firstUsedAt,
        public readonly EntitlementSet $entitlements,
    ) {
    }

    public function isUsed(): bool
    {
        return $this->firstUsedAt !== null;
    }

    public function isRetired(): bool
    {
        return $this->retiredAt !== null;
    }

    public function assertEditable(): void
    {
        if ($this->isUsed()) {
            throw new DomainError('plan_version.in_use', 'This version is used by a subscription and can no longer change. Make a new version instead.');
        }
        if ($this->isRetired()) {
            throw new DomainError('plan_version.retired', 'This version is retired.');
        }
    }

    /** Can a new subscription take this version now? */
    public function assertSelectable(\DateTimeImmutable $now): void
    {
        if ($this->isRetired()) {
            throw new DomainError('plan_version.retired', 'This plan version is retired; pick another.');
        }
        if ($this->validFrom > $now) {
            throw new DomainError('plan_version.not_yet_valid', 'This plan version starts later; pick another.');
        }
    }

    public function assertRetirable(): void
    {
        if ($this->isRetired()) {
            throw new DomainError('plan_version.already_retired', 'This version is already retired.');
        }
    }

    /** @return array{price_monthly_minor: int, price_yearly_minor: int, currency: string} validated prices */
    public static function prices(int $monthlyMinor, int $yearlyMinor, string $currency): array
    {
        if ($monthlyMinor < 0 || $yearlyMinor < 0) {
            throw new DomainError('plan_version.price_invalid', 'Prices cannot be negative.');
        }
        if (!in_array($currency, self::CURRENCIES, true)) {
            throw new DomainError('plan_version.currency_invalid', 'The currency must be one of: ' . implode(', ', self::CURRENCIES) . '.');
        }
        return ['price_monthly_minor' => $monthlyMinor, 'price_yearly_minor' => $yearlyMinor, 'currency' => $currency];
    }
}
