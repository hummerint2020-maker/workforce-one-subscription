<?php

namespace WfoHq\Subscriptions\Infrastructure;

use WfoHq\Plans\Application\PlanService;
use WfoHq\Plans\Domain\EntitlementCatalog;
use WfoHq\Platform\Admin\AdminAction;
use WfoHq\Platform\Admin\Time;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Security\Capabilities;
use WfoHq\Subscriptions\Application\EntitlementsService;
use WfoHq\Subscriptions\Application\OverrideService;
use WfoHq\Subscriptions\Application\SubscriptionService;
use WfoHq\Subscriptions\Domain\SubscriptionStatus;

/**
 * On the company page: the live subscription, its effective entitlements and the exceptions.
 */
final class SubscriptionPanel
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly OverrideService $overrides,
        private readonly EntitlementsService $entitlements,
        private readonly PlanService $plans,
    ) {
    }

    public function render(int $companyId): void
    {
        if (!current_user_can(Capabilities::MANAGE)) {
            return;
        }
        $subscription = $this->subscriptions->liveForCompany($companyId);
        echo '<h2>' . esc_html__('Subscription', 'wfo-hq') . '</h2>';
        if ($subscription === null) {
            echo '<p>' . esc_html__('No live subscription.', 'wfo-hq') . '</p>';
            return;
        }
        $version = $this->plans->version($subscription->planVersionId);
        $plan = $version !== null ? $this->plans->plan($version->planId) : null;
        echo '<table class="form-table">';
        self::row(__('Plan', 'wfo-hq'), $plan !== null ? sprintf('%s (%s), version %d', $plan->nameEn, $plan->code, $version->version) : '?');
        self::row(__('Status', 'wfo-hq'), $subscription->status->value . ' · ' . ($subscription->isBilling()
            ? __('set by billing (invoices and payments move it)', 'wfo-hq')
            : __('set by hand (billing leaves it alone)', 'wfo-hq')));
        self::row(__('Billing', 'wfo-hq'), $subscription->cycle->value);
        self::row(__('Period', 'wfo-hq'), $subscription->periodStart !== null ? Time::show(Dates::toDb($subscription->periodStart), 'Y-m-d') . ' → ' . Time::show($subscription->periodEnd !== null ? Dates::toDb($subscription->periodEnd) : null, 'Y-m-d') : __('Not started (starts with billing)', 'wfo-hq'));
        if ($subscription->trialEndsAt !== null) {
            self::row(__('Trial ends', 'wfo-hq'), Time::show(Dates::toDb($subscription->trialEndsAt)));
        }
        echo '</table>';

        $targets = $subscription->status->manualTargets();
        if ($targets !== []) {
            echo '<form method="post" action="' . esc_url(AdminAction::url()) . '">';
            AdminAction::field('wfohq_subscription_status_' . $subscription->id, 'wfohq_subscription_status');
            printf('<input type="hidden" name="subscription_id" value="%d"><input type="hidden" name="company_id" value="%d">', (int) $subscription->id, (int) $companyId);
            if ($subscription->isBilling()) {
                echo '<p class="description">' . esc_html__('Changing the status by hand takes this subscription out of billing: invoices and payments stop moving it until you return it to billing.', 'wfo-hq') . '</p>';
            }
            echo '<p><select name="status">';
            foreach ($targets as $target) {
                printf('<option value="%1$s">%1$s</option>', esc_attr($target->value));
            }
            echo '</select> ';
            if (in_array(SubscriptionStatus::Trial, $targets, true)) {
                printf(
                    '<label>%s <input type="datetime-local" name="trial_ends_at" value="%s"></label> ',
                    esc_html__('Trial ends (if trial)', 'wfo-hq'),
                    esc_attr(Time::forInput(new \DateTimeImmutable('+' . SubscriptionService::TRIAL_DAYS . ' days', new \DateTimeZone('UTC'))))
                );
            }
            printf('<input type="text" name="reason" placeholder="%s" required minlength="3" maxlength="255"> ', esc_attr__('Reason', 'wfo-hq'));
            printf('<button class="button" type="submit">%s</button></p></form>', esc_html__('Change status', 'wfo-hq'));
        }
        if (!$subscription->isBilling() && $subscription->status !== SubscriptionStatus::Cancelled) {
            echo '<form method="post" action="' . esc_url(AdminAction::url()) . '">';
            AdminAction::field('wfohq_subscription_billing_' . $subscription->id, 'wfohq_subscription_billing');
            printf('<input type="hidden" name="subscription_id" value="%d"><input type="hidden" name="company_id" value="%d">', (int) $subscription->id, (int) $companyId);
            printf('<p><input type="text" name="reason" placeholder="%s" required minlength="3" maxlength="255"> ', esc_attr__('Reason', 'wfo-hq'));
            printf('<button class="button" type="submit">%s</button></p>', esc_html__('Return to billing', 'wfo-hq'));
            echo '<p class="description">' . esc_html__('Billing then sets the status from the paid period again, at its next run.', 'wfo-hq') . '</p></form>';
        }

        $effective = $this->entitlements->forCompany($companyId);
        echo '<h2>' . esc_html__('What this company may use now', 'wfo-hq') . '</h2>';
        echo '<table class="widefat striped" style="max-width:720px"><thead><tr><th>' . esc_html__('Entitlement', 'wfo-hq') . '</th><th>' . esc_html__('Plan', 'wfo-hq')
            . '</th><th>' . esc_html__('Now', 'wfo-hq') . '</th></tr></thead><tbody>';
        foreach (EntitlementCatalog::keys() as $key) {
            $planValue = $version?->entitlements->get($key);
            $now = $effective?->all()[$key] ?? null;
            $byOverride = $effective?->overrideFor($key) !== null;
            printf(
                '<tr><td><code>%s</code></td><td>%s</td><td>%s%s</td></tr>',
                esc_html($key),
                esc_html(self::shown($key, $planValue)),
                $byOverride ? '<strong>' : '',
                esc_html(self::shown($key, $now)) . ($byOverride ? ' (' . esc_html__('exception', 'wfo-hq') . ')</strong>' : '')
            );
        }
        echo '</tbody></table>';

        echo '<h2>' . esc_html__('Exceptions', 'wfo-hq') . '</h2>';
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Entitlement', 'wfo-hq') . '</th><th>' . esc_html__('Value', 'wfo-hq') . '</th><th>'
            . esc_html__('Ends', 'wfo-hq') . '</th><th>' . esc_html__('Reason', 'wfo-hq') . '</th><th>' . esc_html__('State', 'wfo-hq') . '</th></tr></thead><tbody>';
        foreach ($this->overrides->recentFor($companyId) as $override) {
            $active = $override->isActiveAt($now);
            echo '<tr>';
            printf('<td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td><td>', esc_html($override->key), esc_html(self::shown($override->key, $override->value)), esc_html(Time::show(Dates::toDb($override->expiresAt))), esc_html($override->reason));
            if ($active) {
                echo '<form method="post" action="' . esc_url(AdminAction::url()) . '">';
                AdminAction::field('wfohq_override_end_' . $override->id, 'wfohq_override_end');
                printf('<input type="hidden" name="override_id" value="%d"><input type="hidden" name="company_id" value="%d">', (int) $override->id, (int) $companyId);
                printf('<input type="text" name="reason" placeholder="%s" required minlength="3" maxlength="255"> ', esc_attr__('Reason to end', 'wfo-hq'));
                printf('<button class="button-link-delete" type="submit">%s</button></form>', esc_html__('End now', 'wfo-hq'));
            } else {
                echo esc_html($override->endedAt !== null ? __('Ended', 'wfo-hq') : __('Expired', 'wfo-hq'));
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';

        echo '<h3>' . esc_html__('Add an exception', 'wfo-hq') . '</h3><form method="post" action="' . esc_url(AdminAction::url()) . '">';
        AdminAction::field('wfohq_override_add_' . $companyId, 'wfohq_override_add');
        printf('<input type="hidden" name="company_id" value="%d"><p><select name="ent_key">', (int) $companyId);
        foreach (EntitlementCatalog::keys() as $key) {
            printf('<option value="%1$s">%1$s</option>', esc_attr($key));
        }
        echo '</select> ';
        printf('<input type="text" name="ent_value" placeholder="%s" required> ', esc_attr__('Value (number, or 0/1 for a feature)', 'wfo-hq'));
        printf('<label>%s <input type="datetime-local" name="expires_at" required></label> ', esc_html__('Ends', 'wfo-hq'));
        printf('<input type="text" name="reason" placeholder="%s" required minlength="3" maxlength="255"> ', esc_attr__('Reason', 'wfo-hq'));
        printf('<button class="button" type="submit">%s</button></p>', esc_html__('Add exception', 'wfo-hq'));
        echo '<p class="description">' . esc_html__('The value replaces the plan\'s value until the exception ends.', 'wfo-hq') . '</p></form>';
    }

    private static function shown(string $key, ?string $value): string
    {
        if ($value === null) {
            return '—';
        }
        if (EntitlementCatalog::isLimit($key)) {
            return $value;
        }
        return $value === '1' ? __('allowed', 'wfo-hq') : __('off', 'wfo-hq');
    }

    private static function row(string $label, string $value): void
    {
        printf('<tr><th>%s</th><td>%s</td></tr>', esc_html($label), esc_html($value));
    }
}
