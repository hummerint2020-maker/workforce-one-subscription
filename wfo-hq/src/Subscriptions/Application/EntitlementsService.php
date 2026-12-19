<?php

namespace WfoHq\Subscriptions\Application;

use WfoHq\Plans\Application\PlanService;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Subscriptions\Domain\EffectiveEntitlements;

/**
 * Entitlements::forCompany() of the plan: what a company may use now.
 */
final class EntitlementsService
{
    public function __construct(
        private readonly SubscriptionRepository $subscriptions,
        private readonly OverrideRepository $overrides,
        private readonly PlanService $plans,
        private readonly Clock $clock,
    ) {
    }

    /** null when the company has no live subscription. */
    public function forCompany(int $companyId): ?EffectiveEntitlements
    {
        $subscription = $this->subscriptions->liveForCompany($companyId);
        if ($subscription === null) {
            return null;
        }
        $version = $this->plans->version($subscription->planVersionId);
        if ($version === null) {
            return null;
        }
        $now = $this->clock->now();
        return EffectiveEntitlements::resolve($version->entitlements, $this->overrides->activeFor($companyId, $now), $now);
    }
}
