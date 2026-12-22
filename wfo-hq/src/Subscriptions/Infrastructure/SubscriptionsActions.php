<?php

namespace WfoHq\Subscriptions\Infrastructure;

use WfoHq\Platform\Admin\AdminAction;
use WfoHq\Platform\Admin\Input;
use WfoHq\Platform\Admin\Query;
use WfoHq\Subscriptions\Application\OverrideService;
use WfoHq\Subscriptions\Application\SubscriptionService;

final class SubscriptionsActions
{
    /** The company page (owned by the Companies module), addressed by its slug only. */
    private const COMPANY_PAGE = 'wfo-hq-companies';

    public function __construct(private readonly SubscriptionService $subscriptions, private readonly OverrideService $overrides)
    {
    }

    public function subscriptionStatus(): void
    {
        $id = self::postedId('subscription_id');
        $company = self::postedId('company_id');
        AdminAction::run('wfohq_subscription_status_' . $id, function (Input $in) use ($id): string {
            $this->subscriptions->changeStatus($id, $in->text('status'), $in->text('reason'), $in->localDateTime('trial_ends_at'));
            return __('Subscription status changed.', 'wfo-hq');
        }, self::back($company));
    }

    public function returnToBilling(): void
    {
        $id = self::postedId('subscription_id');
        $company = self::postedId('company_id');
        AdminAction::run('wfohq_subscription_billing_' . $id, function (Input $in) use ($id): string {
            $this->subscriptions->returnToBilling($id, $in->text('reason'));
            return __('Billing sets this subscription\'s status again.', 'wfo-hq');
        }, self::back($company));
    }

    public function overrideAdd(): void
    {
        $company = self::postedId('company_id');
        AdminAction::run('wfohq_override_add_' . $company, function (Input $in) use ($company): string {
            $this->overrides->add($company, $in->text('ent_key'), $in->text('ent_value'), $in->localDateTime('expires_at'), $in->text('reason'));
            return __('Exception added.', 'wfo-hq');
        }, self::back($company));
    }

    public function overrideEnd(): void
    {
        $id = self::postedId('override_id');
        $company = self::postedId('company_id');
        AdminAction::run('wfohq_override_end_' . $id, function (Input $in) use ($id): string {
            $this->overrides->end($id, $in->text('reason'));
            return __('Exception ended.', 'wfo-hq');
        }, self::back($company));
    }

    private static function back(int $company): string
    {
        return Query::page(self::COMPANY_PAGE, ['company' => $company]);
    }

    private static function postedId(string $name): int
    {
        return isset($_POST[$name]) ? absint(wp_unslash($_POST[$name])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- part of the nonce action checked right after.
    }
}
