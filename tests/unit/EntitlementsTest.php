<?php

namespace WfoHq\Tests;

use PHPUnit\Framework\TestCase;
use WfoHq\Plans\Domain\EntitlementCatalog;
use WfoHq\Plans\Domain\EntitlementSet;
use WfoHq\Plans\Domain\PlanVersion;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Subscriptions\Domain\EffectiveEntitlements;
use WfoHq\Subscriptions\Domain\Override;

final class EntitlementsTest extends TestCase
{
    /** @return array<string, string> */
    private static function full(int $employees = 25, int $daily = 10): array
    {
        $values = ['max_employees' => (string) $employees, 'max_daily_workers' => (string) $daily];
        foreach (EntitlementCatalog::FEATURES as $feature) {
            $values['feature.' . $feature] = '1';
        }
        return $values;
    }

    private static function override(int $id, string $key, string $value, string $expires, ?string $ended = null, string $created = '2027-01-01 00:00:00'): Override
    {
        $utc = new \DateTimeZone('UTC');
        return new Override($id, 1, $key, $value, 'r', new \DateTimeImmutable($expires, $utc), $ended === null ? null : new \DateTimeImmutable($ended, $utc), new \DateTimeImmutable($created, $utc));
    }

    private static function now(string $at = '2027-01-10 12:00:00'): \DateTimeImmutable
    {
        return new \DateTimeImmutable($at, new \DateTimeZone('UTC'));
    }

    public function testCatalogHas35FeaturesAndMapsOptionNames(): void
    {
        $this->assertCount(35, EntitlementCatalog::FEATURES);
        $this->assertCount(37, EntitlementCatalog::keys());
        $this->assertSame('ews_feature_face_signin', EntitlementCatalog::optionName('feature.face_signin'));
        $this->assertTrue(EntitlementCatalog::isKnown('max_employees'));
        $this->assertFalse(EntitlementCatalog::isKnown('feature.teleport'));
        $this->assertSame('100', EntitlementCatalog::normalize('max_employees', ' 0100 '));
        foreach ([['max_employees', '-1'], ['max_employees', '1000001'], ['max_employees', '2.5'], ['feature.breaks', 'yes'], ['nope', '1']] as [$key, $value]) {
            try {
                EntitlementCatalog::normalize($key, $value);
                $this->fail("{$key}={$value} should be refused");
            } catch (DomainError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAVersionNeedsTheCompleteSet(): void
    {
        $this->assertCount(37, EntitlementSet::complete(self::full())->all());
        $missing = self::full();
        unset($missing['feature.breaks']);
        try {
            EntitlementSet::complete($missing);
            $this->fail('expected incomplete');
        } catch (DomainError $e) {
            $this->assertSame('entitlement.incomplete', $e->errorCode);
        }
        try {
            EntitlementSet::complete(self::full() + ['feature.teleport' => '1']);
            $this->fail('expected unknown key');
        } catch (DomainError $e) {
            $this->assertSame('entitlement.unknown_key', $e->errorCode);
        }
    }

    public function testStoredSetsDropUnknownKeysAndKeepGaps(): void
    {
        $stored = EntitlementSet::stored(['max_employees' => '25', 'feature.retired_thing' => '1', 'feature.breaks' => 'garbage']);
        $this->assertSame(['max_employees' => '25'], $stored->all());
    }

    public function testNoOverrideMeansThePlan(): void
    {
        $e = EffectiveEntitlements::resolve(EntitlementSet::complete(self::full()), [], self::now());
        $this->assertSame(25, $e->limit('max_employees'));
        $this->assertSame(10, $e->limit('max_daily_workers'));
        $this->assertTrue($e->feature('breaks'));
        $this->assertNull($e->overrideFor('max_employees'));
    }

    public function testAnActiveOverrideReplacesThePlanValueEitherWay(): void
    {
        $base = EntitlementSet::complete(self::full());
        $e = EffectiveEntitlements::resolve($base, [
            self::override(7, 'max_employees', '35', '2027-02-01'),
            self::override(8, 'max_daily_workers', '5', '2027-02-01'),
            self::override(9, 'feature.whatsapp', '0', '2027-02-01'),
        ], self::now());
        $this->assertSame(35, $e->limit('max_employees'));
        $this->assertSame(5, $e->limit('max_daily_workers'));
        $this->assertFalse($e->feature('whatsapp'));
        $this->assertSame(7, $e->overrideFor('max_employees'));
    }

    public function testExpiredAndEndedOverridesDoNothing(): void
    {
        $base = EntitlementSet::complete(self::full());
        $e = EffectiveEntitlements::resolve($base, [
            self::override(1, 'max_employees', '99', '2027-01-09'),
            self::override(2, 'max_employees', '98', '2027-02-01', '2027-01-05'),
            self::override(3, 'max_employees', '97', '2027-01-10 12:00:00'), // its expiry moment is now: already expired
        ], self::now());
        $this->assertSame(25, $e->limit('max_employees'));
    }

    public function testTheNewestActiveOverrideWins(): void
    {
        $e = EffectiveEntitlements::resolve(EntitlementSet::complete(self::full()), [
            self::override(2, 'max_employees', '50', '2027-02-01', null, '2027-01-05'),
            self::override(1, 'max_employees', '40', '2027-02-01', null, '2027-01-01'),
        ], self::now());
        $this->assertSame(50, $e->limit('max_employees'));
    }

    public function testAFeatureMissingFromAnOldVersionIsNotControlled(): void
    {
        $e = EffectiveEntitlements::resolve(EntitlementSet::stored(['max_employees' => '25', 'max_daily_workers' => '10']), [
            self::override(1, 'feature.unknown_now', '1', '2027-02-01'),
        ], self::now());
        $this->assertNull($e->feature('breaks'));
        $this->assertArrayNotHasKey('feature.unknown_now', $e->all());
    }

    public function testPlanVersionRules(): void
    {
        $set = EntitlementSet::complete(self::full());
        $utc = new \DateTimeZone('UTC');
        $fresh = new PlanVersion(1, 1, 1, 0, 0, 'EGP', new \DateTimeImmutable('2027-01-01', $utc), null, null, $set);
        $fresh->assertEditable();
        $fresh->assertSelectable(self::now());
        $used = new PlanVersion(1, 1, 1, 0, 0, 'EGP', new \DateTimeImmutable('2027-01-01', $utc), null, self::now(), $set);
        $retired = new PlanVersion(1, 1, 1, 0, 0, 'EGP', new \DateTimeImmutable('2027-01-01', $utc), self::now(), null, $set);
        $later = new PlanVersion(1, 1, 1, 0, 0, 'EGP', new \DateTimeImmutable('2027-03-01', $utc), null, null, $set);
        $checks = [
            ['plan_version.in_use', fn () => $used->assertEditable()],
            ['plan_version.retired', fn () => $retired->assertSelectable(self::now())],
            ['plan_version.not_yet_valid', fn () => $later->assertSelectable(self::now())],
            ['plan_version.already_retired', fn () => $retired->assertRetirable()],
            ['plan_version.price_invalid', fn () => PlanVersion::prices(-1, 0, 'EGP')],
            ['plan_version.currency_invalid', fn () => PlanVersion::prices(0, 0, 'USD')],
        ];
        foreach ($checks as [$code, $check]) {
            try {
                $check();
                $this->fail('expected ' . $code);
            } catch (DomainError $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
    }
}
