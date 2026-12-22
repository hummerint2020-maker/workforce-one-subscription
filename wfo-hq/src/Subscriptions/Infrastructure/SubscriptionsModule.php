<?php

namespace WfoHq\Subscriptions\Infrastructure;

use WfoHq\Plugin;

final class SubscriptionsModule
{
    public static function register(Plugin $plugin): void
    {
        $panel = new SubscriptionPanel($plugin->subscriptions(), $plugin->overrides(), $plugin->entitlements(), $plugin->plans());
        $actions = new SubscriptionsActions($plugin->subscriptions(), $plugin->overrides());
        // The company page (Companies module) leaves room for this panel; each module renders and handles its own forms.
        add_action('wfohq_company_panels', [$panel, 'render']);
        add_action('admin_post_wfohq_subscription_status', [$actions, 'subscriptionStatus']);
        add_action('admin_post_wfohq_subscription_billing', [$actions, 'returnToBilling']);
        add_action('admin_post_wfohq_override_add', [$actions, 'overrideAdd']);
        add_action('admin_post_wfohq_override_end', [$actions, 'overrideEnd']);
    }
}
