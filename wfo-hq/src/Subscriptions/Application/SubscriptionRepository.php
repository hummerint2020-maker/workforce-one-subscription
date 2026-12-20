<?php

namespace WfoHq\Subscriptions\Application;

use WfoHq\Subscriptions\Domain\BillingCycle;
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
}
