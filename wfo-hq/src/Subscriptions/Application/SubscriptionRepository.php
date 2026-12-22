<?php

namespace WfoHq\Subscriptions\Application;

use WfoHq\Subscriptions\Domain\BillingCycle;
use WfoHq\Subscriptions\Domain\StatusSource;
use WfoHq\Subscriptions\Domain\Subscription;
use WfoHq\Subscriptions\Domain\SubscriptionStatus;

interface SubscriptionRepository
{
    public function insert(int $companyId, int $planVersionId, SubscriptionStatus $status, BillingCycle $cycle, \DateTimeImmutable $now): int;

    public function find(int $id, bool $forUpdate = false): ?Subscription;

    public function liveForCompany(int $companyId, bool $forUpdate = false): ?Subscription;

    /**
     * @param list<int> $companyIds
     * @return array<int, Subscription> company id => live subscription
     */
    public function liveForCompanies(array $companyIds): array;

    public function updateStatus(int $id, SubscriptionStatus $status, ?\DateTimeImmutable $trialEndsAt, \DateTimeImmutable $now): void;

    /** Sets the period, its anchor day and the status (activation, a restart). */
    public function setPeriod(int $id, \DateTimeImmutable $start, \DateTimeImmutable $end, int $anchor, int $planVersionId, BillingCycle $cycle, SubscriptionStatus $status, \DateTimeImmutable $now): void;

    /**
     * Moves period_end from $expectedEnd to $newEnd and applies the renewal's plan and cycle, only if period_end is still $expectedEnd.
     *
     * @return int 1 when changed, 0 when period_end had moved
     */
    public function setCoverageIf(int $id, \DateTimeImmutable $expectedEnd, \DateTimeImmutable $newEnd, int $planVersionId, BillingCycle $cycle, SubscriptionStatus $status, \DateTimeImmutable $now): int;

    /** Sets the status a billing row stands at, only if it is still $expected. @return int rows changed */
    public function setStanding(int $id, SubscriptionStatus $expected, SubscriptionStatus $to, \DateTimeImmutable $now): int;

    public function setSource(int $id, StatusSource $source, \DateTimeImmutable $now): void;

    public function setActivatedAt(int $id, \DateTimeImmutable $at, \DateTimeImmutable $now): void;

    /**
     * Billing-managed live subscriptions, oldest first.
     * @return list<int>
     */
    public function billingIds(int $afterId, int $limit): array;
}
