<?php

namespace WfoHq\Licensing\Application;

use WfoHq\Companies\Domain\Company;
use WfoHq\Companies\Domain\CompanyStatus;
use WfoHq\Licensing\Domain\LicenceState;
use WfoHq\Licensing\Domain\ModePolicy;
use WfoHq\Plans\Application\PlanService;
use WfoHq\Plans\Domain\EntitlementCatalog;
use WfoHq\Subscriptions\Application\EntitlementsService;
use WfoHq\Subscriptions\Application\SubscriptionService;
use WfoHq\Subscriptions\Domain\Subscription;

/**
 * What HQ would sign for a company now: the mode and the entitlements. Shared by the check and the licence panel.
 */
final class LicenceStates
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly EntitlementsService $entitlements,
        private readonly PlanService $plans,
        private readonly LicensingSettings $settings,
    ) {
    }

    /**
     * @return array{state: LicenceState, subscription: ?Subscription, plan: ?string, plan_version: ?int, limits: array<string, int>, features: array<string, bool>}
     */
    public function forCompany(Company $company, \DateTimeImmutable $now): array
    {
        $subscription = $this->subscriptions->liveForCompany($company->id);
        $policy = new ModePolicy($this->settings->graceDays(), $this->settings->suspendDays());
        $state = $policy->decide($company->status === CompanyStatus::Archived, $subscription, $now);

        $plan = null;
        $planVersion = null;
        $limits = [];
        $features = [];
        if ($subscription !== null) {
            $version = $this->plans->version($subscription->planVersionId);
            if ($version !== null) {
                $planVersion = $version->version;
                $plan = $this->plans->plan($version->planId)?->code;
            }
            foreach ($this->entitlements->forCompany($company->id)?->all() ?? [] as $key => $value) {
                if (EntitlementCatalog::isLimit($key)) {
                    $limits[$key] = (int) $value;
                } elseif (str_starts_with($key, 'feature.')) {
                    $features[substr($key, 8)] = $value === '1';
                }
            }
        }
        return ['state' => $state, 'subscription' => $subscription, 'plan' => $plan, 'plan_version' => $planVersion, 'limits' => $limits, 'features' => $features];
    }
}
