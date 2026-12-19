<?php

namespace WfoHq\Plans\Infrastructure;

use WfoHq\Plans\Application\PlanService;
use WfoHq\Plans\Domain\EntitlementCatalog;
use WfoHq\Plans\Domain\Plan;
use WfoHq\Plans\Domain\PlanVersion;
use WfoHq\Platform\Admin\AdminAction;
use WfoHq\Platform\Admin\Flash;
use WfoHq\Platform\Admin\Query;
use WfoHq\Platform\Admin\Time;
use WfoHq\Platform\Money\Minor;
use WfoHq\Platform\Security\Capabilities;

/**
 * Plans screen: the list, one plan with its versions, and the version form (new, copy, edit an unused one).
 */
final class PlansPage
{
    public function __construct(private readonly PlanService $plans)
    {
    }

    public function render(): void
    {
        if (!current_user_can(Capabilities::MANAGE)) {
            wp_die(esc_html__('You do not have access to this page.', 'wfo-hq'), '', ['response' => 403]);
        }
        echo '<div class="wrap">';
        $old = Flash::render();
        $planId = Query::int('plan');
        $plan = $planId > 0 ? $this->plans->plan($planId) : null;
        $action = Query::key('action');
        if ($plan !== null && ($action === 'new-version' || $action === 'edit')) {
            $this->versionForm($plan, $action, $old);
        } elseif ($plan !== null) {
            $this->planView($plan, $old);
        } else {
            $this->listView($old);
        }
        echo '</div>';
    }

    /** @param array<string, string> $old */
    private function listView(array $old): void
    {
        echo '<h1>' . esc_html__('Plans', 'wfo-hq') . '</h1>';
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Code', 'wfo-hq') . '</th><th>' . esc_html__('Name', 'wfo-hq')
            . '</th><th>' . esc_html__('Public', 'wfo-hq') . '</th><th>' . esc_html__('Versions', 'wfo-hq') . '</th></tr></thead><tbody>';
        foreach ($this->plans->plans() as $plan) {
            $versions = $this->plans->versionsOf($plan->id);
            $live = count(array_filter($versions, static fn (PlanVersion $v): bool => !$v->isRetired()));
            printf(
                '<tr><td><a href="%s"><code>%s</code></a></td><td>%s / %s</td><td>%s</td><td>%s</td></tr>',
                esc_url(Query::page(PlansModule::PAGE, ['plan' => $plan->id])),
                esc_html($plan->code),
                esc_html($plan->nameEn),
                esc_html($plan->nameAr),
                $plan->isPublic ? esc_html__('Yes', 'wfo-hq') : esc_html__('No', 'wfo-hq'),
                esc_html(sprintf(__('%1$d (%2$d not retired)', 'wfo-hq'), count($versions), $live))
            );
        }
        echo '</tbody></table>';

        echo '<h2>' . esc_html__('New plan', 'wfo-hq') . '</h2><form method="post" action="' . esc_url(AdminAction::url()) . '">';
        AdminAction::field('wfohq_plan_add', 'wfohq_plan_add');
        echo '<table class="form-table">';
        self::textRow('code', __('Code', 'wfo-hq'), $old['code'] ?? '', __('Lowercase letters, digits and _; cannot change later.', 'wfo-hq'));
        $this->detailRows($old, null);
        echo '</table>';
        submit_button(__('Create plan', 'wfo-hq'));
        echo '</form>';
    }

    /** @param array<string, string> $old */
    private function planView(Plan $plan, array $old): void
    {
        printf('<h1>%s <code>%s</code></h1>', esc_html($plan->nameEn), esc_html($plan->code));
        printf('<p><a href="%s">&larr; %s</a></p>', esc_url(Query::page(PlansModule::PAGE)), esc_html__('All plans', 'wfo-hq'));

        echo '<h2>' . esc_html__('Versions', 'wfo-hq') . '</h2>';
        printf('<p><a class="button button-primary" href="%s">%s</a></p>', esc_url(Query::page(PlansModule::PAGE, ['plan' => $plan->id, 'action' => 'new-version'])), esc_html__('New version', 'wfo-hq'));
        echo '<table class="widefat striped"><thead><tr><th>#</th><th>' . esc_html__('Monthly', 'wfo-hq') . '</th><th>' . esc_html__('Yearly', 'wfo-hq')
            . '</th><th>' . esc_html__('Employees', 'wfo-hq') . '</th><th>' . esc_html__('Daily workers', 'wfo-hq') . '</th><th>' . esc_html__('Features allowed', 'wfo-hq')
            . '</th><th>' . esc_html__('Starts', 'wfo-hq') . '</th><th>' . esc_html__('State', 'wfo-hq') . '</th><th></th></tr></thead><tbody>';
        foreach ($this->plans->versionsOf($plan->id) as $version) {
            $set = $version->entitlements;
            $features = count(array_filter(EntitlementCatalog::FEATURES, static fn (string $f): bool => $set->get('feature.' . $f) === '1'));
            $state = $version->isRetired() ? __('Retired', 'wfo-hq') : ($version->isUsed() ? __('In use (locked)', 'wfo-hq') : __('Not used yet (editable)', 'wfo-hq'));
            printf(
                '<tr><td>%d</td><td>%s %s</td><td>%s %s</td><td>%s</td><td>%s</td><td>%d / %d</td><td>%s</td><td>%s</td><td>',
                (int) $version->version,
                esc_html(Minor::format($version->priceMonthlyMinor)),
                esc_html($version->currency),
                esc_html(Minor::format($version->priceYearlyMinor)),
                esc_html($version->currency),
                esc_html($set->get('max_employees') ?? '—'),
                esc_html($set->get('max_daily_workers') ?? '—'),
                (int) $features,
                count(EntitlementCatalog::FEATURES),
                esc_html(Time::show($version->validFrom->format('Y-m-d H:i:s'))),
                esc_html($state)
            );
            printf('<a href="%s">%s</a>', esc_url(Query::page(PlansModule::PAGE, ['plan' => $plan->id, 'action' => 'new-version', 'from' => $version->id])), esc_html__('Copy to a new version', 'wfo-hq'));
            if (!$version->isUsed() && !$version->isRetired()) {
                printf(' | <a href="%s">%s</a>', esc_url(Query::page(PlansModule::PAGE, ['plan' => $plan->id, 'action' => 'edit', 'version' => $version->id])), esc_html__('Edit', 'wfo-hq'));
            }
            if (!$version->isRetired()) {
                echo '<form method="post" action="' . esc_url(AdminAction::url()) . '" style="margin-top:4px">';
                AdminAction::field('wfohq_version_retire_' . $version->id, 'wfohq_version_retire');
                printf('<input type="hidden" name="version_id" value="%d"><input type="hidden" name="plan_id" value="%d">', (int) $version->id, (int) $plan->id);
                printf('<input type="text" name="reason" placeholder="%s" required minlength="3" maxlength="255"> ', esc_attr__('Reason to retire', 'wfo-hq'));
                printf('<button class="button-link-delete" type="submit">%s</button></form>', esc_html__('Retire', 'wfo-hq'));
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';

        echo '<h2>' . esc_html__('Plan details', 'wfo-hq') . '</h2><form method="post" action="' . esc_url(AdminAction::url()) . '">';
        AdminAction::field('wfohq_plan_update_' . $plan->id, 'wfohq_plan_update');
        printf('<input type="hidden" name="plan_id" value="%d">', (int) $plan->id);
        echo '<table class="form-table">';
        $this->detailRows($old, $plan);
        echo '</table>';
        submit_button(__('Save plan', 'wfo-hq'));
        echo '</form>';
    }

    /** @param array<string, string> $old */
    private function versionForm(Plan $plan, string $action, array $old): void
    {
        $editing = $action === 'edit' ? $this->plans->version(Query::int('version')) : null;
        $source = $editing ?? (Query::int('from') > 0 ? $this->plans->version(Query::int('from')) : null);
        if ($source !== null && $source->planId !== $plan->id) {
            $source = null;
            $editing = null;
        }
        if ($action === 'edit' && ($editing === null || $editing->isUsed() || $editing->isRetired())) {
            echo '<div class="notice notice-error"><p>' . esc_html__('This version cannot be edited: it is used by a subscription or retired. Copy it to a new version instead.', 'wfo-hq') . '</p></div>';
            printf('<p><a href="%s">&larr; %s</a></p>', esc_url(Query::page(PlansModule::PAGE, ['plan' => $plan->id])), esc_html($plan->nameEn));
            return;
        }
        $title = $editing !== null ? sprintf(__('Edit version %1$d of %2$s', 'wfo-hq'), $editing->version, $plan->nameEn) : sprintf(__('New version of %s', 'wfo-hq'), $plan->nameEn);
        echo '<h1>' . esc_html($title) . '</h1>';
        printf('<p><a href="%s">&larr; %s</a></p>', esc_url(Query::page(PlansModule::PAGE, ['plan' => $plan->id])), esc_html($plan->nameEn));
        echo '<form method="post" action="' . esc_url(AdminAction::url()) . '">';
        if ($editing !== null) {
            AdminAction::field('wfohq_version_update_' . $editing->id, 'wfohq_version_update');
            printf('<input type="hidden" name="version_id" value="%d">', (int) $editing->id);
        } else {
            AdminAction::field('wfohq_version_add_' . $plan->id, 'wfohq_version_add');
            printf('<input type="hidden" name="copied_from" value="%d">', (int) ($source !== null ? $source->id : 0));
        }
        printf('<input type="hidden" name="plan_id" value="%d">', (int) $plan->id);

        $value = static fn (string $key, string $default): string => $old[$key] ?? $default;
        echo '<table class="form-table">';
        self::textRow('price_monthly', __('Monthly price', 'wfo-hq'), $value('price_monthly', $source !== null ? Minor::format($source->priceMonthlyMinor) : '0.00'), __('Pounds, e.g. 150 or 150.50.', 'wfo-hq'));
        self::textRow('price_yearly', __('Yearly price', 'wfo-hq'), $value('price_yearly', $source !== null ? Minor::format($source->priceYearlyMinor) : '0.00'), '');
        self::textRow('currency', __('Currency', 'wfo-hq'), $value('currency', $source !== null ? $source->currency : 'EGP'), '');
        $validFrom = $value('valid_from', Time::forInput($source !== null && $editing !== null ? $source->validFrom : new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));
        printf('<tr><th><label for="valid_from">%s</label></th><td><input type="datetime-local" id="valid_from" name="valid_from" value="%s" required></td></tr>', esc_html__('Starts (Cairo time)', 'wfo-hq'), esc_attr($validFrom));
        foreach (EntitlementCatalog::LIMITS as $key) {
            self::textRow($key, $key, $value($key, $source?->entitlements->get($key) ?? '0'), __('Whole number.', 'wfo-hq'));
        }
        echo '<tr><th>' . esc_html__('Features the company admin may turn on', 'wfo-hq') . '</th><td>';
        $resubmitted = isset($old['features_submitted']) ? array_filter(explode(',', $old['features'] ?? '')) : null;
        echo '<input type="hidden" name="features_submitted" value="1">';
        foreach (EntitlementCatalog::FEATURES as $feature) {
            $checked = $resubmitted !== null
                ? in_array($feature, $resubmitted, true)
                : ($source === null || $source->entitlements->get('feature.' . $feature) !== '0');
            printf('<label style="display:inline-block;min-width:16em"><input type="checkbox" name="features[]" value="%s"%s> %s</label> ', esc_attr($feature), checked($checked, true, false), esc_html($feature));
        }
        echo '</td></tr></table>';
        submit_button($editing !== null ? __('Save version', 'wfo-hq') : __('Create version', 'wfo-hq'));
        echo '</form>';
    }

    /** @param array<string, string> $old */
    private function detailRows(array $old, ?Plan $plan): void
    {
        self::textRow('name_en', __('English name', 'wfo-hq'), $old['name_en'] ?? ($plan !== null ? $plan->nameEn : ''), '');
        self::textRow('name_ar', __('Arabic name', 'wfo-hq'), $old['name_ar'] ?? ($plan !== null ? $plan->nameAr : ''), '');
        self::textRow('sort', __('Order', 'wfo-hq'), $old['sort'] ?? (string) ($plan !== null ? $plan->sort : 0), '');
        $public = isset($old['is_public']) ? $old['is_public'] === '1' : ($plan !== null && $plan->isPublic);
        printf('<tr><th>%s</th><td><input type="hidden" name="is_public" value="0"><label><input type="checkbox" name="is_public" value="1"%s> %s</label></td></tr>', esc_html__('Public', 'wfo-hq'), checked($public, true, false), esc_html__('Shown to customers (later phases)', 'wfo-hq'));
    }

    private static function textRow(string $name, string $label, string $value, string $help): void
    {
        printf(
            '<tr><th><label for="%1$s">%2$s</label></th><td><input type="text" class="regular-text" id="%1$s" name="%1$s" value="%3$s">%4$s</td></tr>',
            esc_attr($name),
            esc_html($label),
            esc_attr($value),
            $help !== '' ? '<p class="description">' . esc_html($help) . '</p>' : ''
        );
    }
}
