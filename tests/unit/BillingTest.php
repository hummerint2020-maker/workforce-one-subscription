<?php

namespace WfoHq\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WfoHq\Billing\Domain\Balance;
use WfoHq\Billing\Domain\Effect;
use WfoHq\Billing\Domain\EffectRule;
use WfoHq\Billing\Domain\Invoice;
use WfoHq\Billing\Domain\InvoiceKind;
use WfoHq\Billing\Domain\InvoiceNumber;
use WfoHq\Billing\Domain\InvoiceStatus;
use WfoHq\Billing\Domain\Payment;
use WfoHq\Billing\Domain\PaymentKind;
use WfoHq\Billing\Domain\SourceRef;
use WfoHq\Licensing\Domain\Mode;
use WfoHq\Licensing\Domain\ModePolicy;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Subscriptions\Domain\BillingCycle;
use WfoHq\Subscriptions\Domain\BillingDurations;
use WfoHq\Subscriptions\Domain\BillingPeriod;
use WfoHq\Subscriptions\Domain\BillingState;
use WfoHq\Subscriptions\Domain\Standing;
use WfoHq\Subscriptions\Domain\StatusSource;
use WfoHq\Subscriptions\Domain\Subscription;
use WfoHq\Subscriptions\Domain\SubscriptionStatus;

final class BillingTest extends TestCase
{
    private static function utc(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }

    private static function cairo(string $time): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($time, new \DateTimeZone('Africa/Cairo')))->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function sub(SubscriptionStatus $status, ?string $periodEnd = null, ?string $trialEnds = null, ?string $activated = null): Subscription
    {
        return new Subscription(
            1,
            1,
            1,
            $status,
            BillingCycle::Monthly,
            $periodEnd !== null ? self::utc($periodEnd)->modify('-1 month') : null,
            $periodEnd !== null ? self::utc($periodEnd) : null,
            $activated !== null ? self::utc($activated) : null,
            $trialEnds !== null ? self::utc($trialEnds) : null,
            false,
            StatusSource::Billing
        );
    }

    private static function invoice(InvoiceKind $kind, ?string $start = null, ?string $end = null): Invoice
    {
        return new Invoice(
            1,
            'INV-2027-00001',
            1,
            1,
            $kind,
            1,
            BillingCycle::Monthly,
            $start !== null ? self::utc($start) : null,
            $end !== null ? self::utc($end) : null,
            100000,
            0,
            100000,
            'EGP',
            InvoiceStatus::Paid,
            self::utc('2027-01-01'),
            self::utc('2027-01-08'),
            self::utc('2027-01-02'),
            ''
        );
    }

    public function testPeriodsKeepTheAnchorDayInCairo(): void
    {
        // 23:30 UTC on Jan 30 is already Jan 31 in Cairo.
        $first = BillingPeriod::first(self::utc('2027-01-30 23:30:00'), BillingCycle::Monthly);
        self::assertSame(31, $first['anchor']);
        self::assertEquals(self::cairo('2027-01-31 00:00'), $first['start']);
        self::assertEquals(self::cairo('2027-02-28 00:00'), $first['end']);
        self::assertEquals(self::cairo('2027-03-31 00:00'), BillingPeriod::next($first['end'], 31, BillingCycle::Monthly));
        self::assertEquals(self::cairo('2028-02-29 00:00'), BillingPeriod::next(self::cairo('2027-02-28 00:00'), 29, BillingCycle::Yearly));
        self::assertEquals(self::cairo('2028-01-15 00:00'), BillingPeriod::next(self::cairo('2027-12-15 00:00'), 15, BillingCycle::Monthly));
        $this->expectException(\InvalidArgumentException::class);
        BillingPeriod::next(self::utc('2027-01-01'), 0, BillingCycle::Monthly);
    }

    public function testStandingBoundaries(): void
    {
        $d = new BillingDurations(7, 30);
        $paid = self::sub(SubscriptionStatus::Active, '2027-02-01 00:00:00');
        self::assertSame(BillingState::Active, Standing::of($paid, $d, self::utc('2027-01-31 23:59:59')));
        self::assertSame(BillingState::PastDue, Standing::of($paid, $d, self::utc('2027-02-01 00:00:00')));
        self::assertSame(BillingState::Limited, Standing::of($paid, $d, self::utc('2027-02-08 00:00:00')));
        self::assertSame(BillingState::Suspended, Standing::of($paid, $d, self::utc('2027-03-03 00:00:00')));
        $trial = self::sub(SubscriptionStatus::Trial, null, '2027-02-01 00:00:00');
        self::assertSame(BillingState::Trial, Standing::of($trial, $d, self::utc('2027-01-31')));
        self::assertSame(BillingState::TrialEnded, Standing::of($trial, $d, self::utc('2027-02-01')));
        self::assertSame(SubscriptionStatus::Limited, BillingState::TrialEnded->storedStatus());
        self::assertSame(BillingState::Suspended, Standing::of($trial, $d, self::utc('2027-03-03')));
        self::assertSame(BillingState::PendingSetup, Standing::of(self::sub(SubscriptionStatus::PendingSetup), $d, self::utc('2027-01-01')));
        self::assertSame(BillingState::Cancelled, Standing::of(self::sub(SubscriptionStatus::Cancelled, '2027-02-01'), $d, self::utc('2027-01-01')));
        $next = Standing::next($paid, $d, self::utc('2027-02-02'));
        self::assertNotNull($next);
        self::assertSame(BillingState::Limited, $next[0]);
        self::assertEquals(self::utc('2027-02-08'), $next[1]);
        self::assertNull(Standing::next($paid, $d, self::utc('2027-04-01')));
        // Grace days count on the Cairo calendar: summer time ends on 28 October 2027, the boundary stays at 00:00 Cairo.
        $october = self::sub(SubscriptionStatus::Active, '2027-10-24 21:00:00');
        self::assertEquals(self::cairo('2027-11-01 00:00'), Standing::plus($october->periodEnd, 7));
        self::assertSame(BillingState::PastDue, Standing::of($october, $d, self::cairo('2027-10-31 23:30')));
        $this->expectException(\InvalidArgumentException::class);
        new BillingDurations(-1, 30);
    }

    public function testModePolicyFollowsCoverageForBillingRows(): void
    {
        $policy = new ModePolicy(7, 30);
        $paid = self::sub(SubscriptionStatus::Active, '2027-02-01 00:00:00');
        $state = $policy->decide(false, $paid, self::utc('2027-02-03'));
        self::assertSame(Mode::Full, $state->mode);
        self::assertSame(Mode::Limited, $state->nextMode);
        self::assertSame('past_due', $state->status);
        // The stored status is stale (still active) but the licence follows the coverage.
        self::assertSame(Mode::Limited, $policy->decide(false, $paid, self::utc('2027-02-10'))->mode);
        self::assertSame(Mode::Blocked, $policy->decide(false, $paid, self::utc('2027-03-05'))->mode);
        self::assertSame(Mode::Setup, $policy->decide(false, self::sub(SubscriptionStatus::PendingSetup), self::utc('2027-01-01'))->mode);
        self::assertSame(Mode::Blocked, $policy->decide(true, $paid, self::utc('2027-01-10'))->mode);
    }

    public function testEffectRule(): void
    {
        $now = self::utc('2027-01-20 10:00:00');
        $active = self::sub(SubscriptionStatus::Active, '2027-02-01 00:00:00', null, '2026-12-01');
        $renewal = self::invoice(InvoiceKind::Renewal, '2027-02-01 00:00:00', '2027-03-01 00:00:00');
        $extended = EffectRule::decide($renewal, $active, BillingState::Active, $now, true);
        self::assertSame(Effect::EXTENDED, $extended->kind);
        self::assertEquals(self::utc('2027-03-01'), $extended->end);
        self::assertEquals(self::utc('2027-02-01'), $extended->expectedEnd);

        // Coverage moved since the invoice was issued: never extend twice.
        $moved = self::sub(SubscriptionStatus::Active, '2027-03-01 00:00:00', null, '2026-12-01');
        self::assertSame(Effect::REVIEW, EffectRule::decide($renewal, $moved, BillingState::Active, $now, true)->kind);

        // Paid while suspended: a new period from today.
        $restart = EffectRule::decide($renewal, $active, BillingState::Suspended, $now, true);
        self::assertSame(Effect::RESTARTED, $restart->kind);
        self::assertSame(20, $restart->anchor);

        $initial = self::invoice(InvoiceKind::Initial);
        $pending = self::sub(SubscriptionStatus::PendingSetup);
        self::assertSame(Effect::WAIT, EffectRule::decide($initial, $pending, BillingState::PendingSetup, $now, false)->kind);
        self::assertSame(Effect::ACTIVATED, EffectRule::decide($initial, $pending, BillingState::PendingSetup, $now, true)->kind);

        $trial = self::sub(SubscriptionStatus::Trial, null, '2027-01-25 00:00:00', '2027-01-11');
        $duringTrial = EffectRule::decide($initial, $trial, BillingState::Trial, $now, true);
        self::assertSame(Effect::RESTARTED, $duringTrial->kind);
        self::assertSame(25, $duringTrial->anchor);

        self::assertSame(Effect::REVIEW, EffectRule::decide($initial, $active, BillingState::Active, $now, true)->kind);
        self::assertSame(Effect::NONE_CANCELLED, EffectRule::decide($renewal, self::sub(SubscriptionStatus::Cancelled, '2027-02-01'), BillingState::Cancelled, $now, true)->kind);
    }

    public function testBalanceAndRefunds(): void
    {
        $p = static fn (int $id, PaymentKind $kind, int $amount, ?int $of = null): Payment
            => new Payment($id, 1, 1, 1, $kind, $amount, 'instapay', 'manual', 'R' . $id, $of, self::utc('2027-01-02'), '', 1);
        $payments = [$p(1, PaymentKind::Payment, 60000), $p(2, PaymentKind::Payment, 40000), $p(3, PaymentKind::Refund, -15000, 1)];
        self::assertSame(15000, Balance::of(100000, $payments));
        self::assertSame(15000, Balance::refundedFrom(1, $payments));
        self::assertSame(0, Balance::refundedFrom(2, $payments));
        self::assertSame(-5000, Balance::of(100000, [$p(4, PaymentKind::Payment, 105000)]));
        self::assertSame(45000, Balance::refundable($payments[0], $payments));
        // 500 of an overpayment moved to the next invoice as credit cannot be refunded from this one too.
        $moved = [$p(5, PaymentKind::Payment, 150000), $p(6, PaymentKind::CreditOut, -50000)];
        self::assertSame(100000, Balance::refundable($moved[0], $moved));
    }

    public function testSourceRefAndInvoiceNumber(): void
    {
        self::assertSame('IP 123 ABC', SourceRef::normalise("  ip   ١٢٣\tabc "));
        foreach (['', 'OUT:5', '<script>', str_repeat('A', 101)] as $bad) {
            try {
                SourceRef::normalise($bad);
                self::fail('accepted ' . $bad);
            } catch (DomainError $e) {
                self::assertSame('payment.ref_invalid', $e->errorCode);
            }
        }
        // 23:00 UTC on Dec 31 is already the new year in Cairo.
        self::assertSame('2028', InvoiceNumber::series(self::utc('2027-12-31 23:00:00')));
        self::assertSame('INV-2027-00042', InvoiceNumber::format('2027', 42));
        $this->expectException(\InvalidArgumentException::class);
        InvoiceNumber::format('27', 1);
    }
}
