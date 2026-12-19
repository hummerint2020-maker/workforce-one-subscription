<?php

namespace WfoHq\Tests;

use PHPUnit\Framework\TestCase;
use WfoHq\Companies\Domain\Company;
use WfoHq\Companies\Domain\CompanyStatus;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Subscriptions\Domain\BillingCycle;
use WfoHq\Subscriptions\Domain\Subscription;
use WfoHq\Subscriptions\Domain\SubscriptionStatus;

final class StatusTest extends TestCase
{
    public function testCompanyMoves(): void
    {
        $allowed = [
            'pending' => ['provisioning', 'live', 'failed', 'archived'],
            'provisioning' => ['live', 'failed'],
            'failed' => ['pending', 'archived'],
            'live' => ['archived'],
            'archived' => [],
        ];
        foreach (CompanyStatus::cases() as $from) {
            foreach (CompanyStatus::cases() as $to) {
                $this->assertSame(in_array($to->value, $allowed[$from->value], true), $from->canMoveTo($to), $from->value . ' → ' . $to->value);
            }
        }
    }

    public function testSubscriptionMoves(): void
    {
        $allowed = [
            'pending_setup' => ['trial', 'cancelled'],
            'trial' => ['limited', 'suspended', 'cancelled'],
            'active' => ['past_due', 'limited', 'suspended', 'cancelled'],
            'past_due' => ['active', 'limited', 'suspended', 'cancelled'],
            'limited' => ['active', 'past_due', 'suspended', 'cancelled'],
            'suspended' => ['active', 'past_due', 'limited', 'cancelled'],
            'cancelled' => [],
        ];
        foreach (SubscriptionStatus::cases() as $from) {
            foreach (SubscriptionStatus::cases() as $to) {
                $this->assertSame(in_array($to->value, $allowed[$from->value], true), $from->canMoveTo($to), $from->value . ' → ' . $to->value);
            }
            $this->assertSame($from !== SubscriptionStatus::Cancelled, $from->isLive());
        }
    }

    public function testActiveNeedsAFirstPeriod(): void
    {
        $never = new Subscription(1, 1, 1, SubscriptionStatus::Suspended, BillingCycle::Monthly, null, null, null, null, false);
        try {
            $never->assertCanMoveTo(SubscriptionStatus::Active);
            $this->fail('expected needs_activation');
        } catch (DomainError $e) {
            $this->assertSame('subscription.needs_activation', $e->errorCode);
        }
        $started = new Subscription(1, 1, 1, SubscriptionStatus::Suspended, BillingCycle::Monthly, new \DateTimeImmutable('2027-01-01'), null, null, null, false);
        $started->assertCanMoveTo(SubscriptionStatus::Active);
        $this->addToAssertionCount(1);
    }

    public function testLiveNeedsAnHttpsSiteUrl(): void
    {
        $company = new Company(1, 'acme', 'Acme', 'a@example.com', '', CompanyStatus::Pending, '', '', 'not_sent', '', new \DateTimeImmutable());
        foreach (['' => 'company.live_needs_site_url', 'http://acme.example.com' => 'company.site_url_invalid'] as $url => $code) {
            try {
                $company->assertCanMoveTo(CompanyStatus::Live, $url);
                $this->fail('expected ' . $code);
            } catch (DomainError $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
        $this->assertSame('https://acme.example.com', $company->assertCanMoveTo(CompanyStatus::Live, 'https://acme.example.com'));
        $this->assertSame('', $company->assertCanMoveTo(CompanyStatus::Failed, ''));
    }
}
