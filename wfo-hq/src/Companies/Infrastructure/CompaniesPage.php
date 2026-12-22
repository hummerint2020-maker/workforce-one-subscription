<?php

namespace WfoHq\Companies\Infrastructure;

use WfoHq\Companies\Application\CompanyService;
use WfoHq\Companies\Domain\Company;
use WfoHq\Companies\Domain\CompanyStatus;
use WfoHq\Plans\Application\PlanService;
use WfoHq\Platform\Admin\AdminAction;
use WfoHq\Platform\Admin\Flash;
use WfoHq\Platform\Admin\Query;
use WfoHq\Platform\Admin\Time;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Money\Minor;
use WfoHq\Platform\Security\Capabilities;
use WfoHq\Subscriptions\Application\SubscriptionService;

/**
 * Companies screen: the list, the add form and one company's page (the Subscriptions module adds its panel there).
 */
final class CompaniesPage
{
    public function __construct(
        private readonly CompanyService $companies,
        private readonly SubscriptionService $subscriptions,
        private readonly PlanService $plans,
    ) {
    }

    public function render(): void
    {
        if (!current_user_can(Capabilities::MANAGE)) {
            wp_die(esc_html__('You do not have access to this page.', 'wfo-hq'), '', ['response' => 403]);
        }
        echo '<div class="wrap">';
        $old = Flash::render();
        $id = Query::int('company');
        $company = $id > 0 ? $this->companies->get($id) : null;
        if ($company !== null) {
            $this->companyView($company);
        } elseif (Query::key('action') === 'add') {
            $this->addForm($old);
        } else {
            $this->listView();
        }
        echo '</div>';
    }

    private function listView(): void
    {
        printf('<h1 class="wp-heading-inline">%s</h1> <a class="page-title-action" href="%s">%s</a><hr class="wp-header-end">', esc_html__('Companies', 'wfo-hq'), esc_url(Query::page(CompaniesModule::PAGE, ['action' => 'add'])), esc_html__('Add company', 'wfo-hq'));
        $status = Query::key('status');
        $search = Query::text('s');
        $pageNumber = max(1, Query::int('paged'));
        $result = $this->companies->page($status, $search, $pageNumber);

        echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr(CompaniesModule::PAGE) . '"><p class="search-box">';
        echo '<select name="status"><option value="">' . esc_html__('All statuses', 'wfo-hq') . '</option>';
        foreach (CompanyStatus::cases() as $case) {
            printf('<option value="%1$s"%2$s>%1$s</option>', esc_attr($case->value), selected($status, $case->value, false));
        }
        printf('</select> <input type="search" name="s" value="%s" placeholder="%s"> <button class="button">%s</button></p></form>', esc_attr($search), esc_attr__('Name or slug', 'wfo-hq'), esc_html__('Filter', 'wfo-hq'));

        $ids = array_map(static fn (Company $c): int => $c->id, $result['rows']);
        $subs = $this->subscriptions->liveForCompanies($ids);
        $versions = $this->plans->versionsByIds(array_values(array_map(static fn ($s): int => $s->planVersionId, $subs)));
        /** @var array<int, \WfoHq\Plans\Domain\Plan> $plans */
        $plans = [];
        foreach ($this->plans->plans() as $plan) {
            $plans[$plan->id] = $plan;
        }

        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Company', 'wfo-hq') . '</th><th>' . esc_html__('Slug', 'wfo-hq') . '</th><th>'
            . esc_html__('Status', 'wfo-hq') . '</th><th>' . esc_html__('Plan', 'wfo-hq') . '</th><th>' . esc_html__('Subscription', 'wfo-hq') . '</th><th>'
            . esc_html__('Added', 'wfo-hq') . '</th></tr></thead><tbody>';
        if ($result['rows'] === []) {
            echo '<tr><td colspan="6">' . esc_html__('No companies yet.', 'wfo-hq') . '</td></tr>';
        }
        foreach ($result['rows'] as $company) {
            $sub = $subs[$company->id] ?? null;
            $version = $sub !== null ? ($versions[$sub->planVersionId] ?? null) : null;
            $plan = $version !== null ? ($plans[$version->planId] ?? null) : null;
            printf(
                '<tr><td><a href="%s"><strong>%s</strong></a></td><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                esc_url(Query::page(CompaniesModule::PAGE, ['company' => $company->id])),
                esc_html($company->name),
                esc_html($company->slug),
                esc_html($company->status->value),
                esc_html($plan !== null ? $plan->code . ' v' . $version->version : '—'),
                esc_html($sub !== null ? $sub->status->value : '—'),
                esc_html(Time::show(Dates::toDb($company->createdAt), 'Y-m-d'))
            );
        }
        echo '</tbody></table>';
        $pages = (int) ceil($result['total'] / CompanyService::PER_PAGE);
        if ($pages > 1) {
            echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post((string) paginate_links([
                'base' => add_query_arg('paged', '%#%'), 'format' => '', 'current' => $pageNumber, 'total' => $pages,
            ])) . '</div></div>';
        }
    }

    /** @param array<string, string> $old */
    private function addForm(array $old): void
    {
        echo '<h1>' . esc_html__('Add company', 'wfo-hq') . '</h1>';
        printf('<p><a href="%s">&larr; %s</a></p>', esc_url(Query::page(CompaniesModule::PAGE)), esc_html__('All companies', 'wfo-hq'));
        $choices = $this->plans->selectableVersions();
        if ($choices === []) {
            echo '<div class="notice notice-error"><p>' . esc_html__('No plan version can be picked now: add or un-retire a plan version first.', 'wfo-hq') . '</p></div>';
            return;
        }
        echo '<form method="post" action="' . esc_url(AdminAction::url()) . '">';
        AdminAction::field('wfohq_company_add', 'wfohq_company_add');
        echo '<table class="form-table">';
        $fields = [
            'name' => [__('Company name', 'wfo-hq'), ''],
            'slug' => [__('Slug', 'wfo-hq'), __('The site address (slug.domain), 2 to 28 lowercase letters, digits and dashes. Cannot change later.', 'wfo-hq')],
            'contact_email' => [__('Contact email', 'wfo-hq'), __('Invoices and reminders go here.', 'wfo-hq')],
            'contact_phone' => [__('Contact phone', 'wfo-hq'), ''],
            'server_code' => [__('Server code', 'wfo-hq'), __('Which customer server hosts it (optional for now).', 'wfo-hq')],
        ];
        foreach ($fields as $name => [$label, $help]) {
            printf(
                '<tr><th><label for="%1$s">%2$s</label></th><td><input type="%5$s" class="regular-text" id="%1$s" name="%1$s" value="%3$s"%6$s>%4$s</td></tr>',
                esc_attr($name),
                esc_html($label),
                esc_attr($old[$name] ?? ''),
                $help !== '' ? '<p class="description">' . esc_html($help) . '</p>' : '',
                $name === 'contact_email' ? 'email' : 'text',
                in_array($name, ['name', 'slug', 'contact_email'], true) ? ' required' : ''
            );
        }
        echo '<tr><th><label for="plan_version_id">' . esc_html__('Plan', 'wfo-hq') . '</label></th><td><select id="plan_version_id" name="plan_version_id">';
        foreach ($choices as ['plan' => $plan, 'version' => $version]) {
            printf(
                '<option value="%d"%s>%s</option>',
                (int) $version->id,
                selected($old['plan_version_id'] ?? '', (string) $version->id, false),
                esc_html(sprintf('%s v%d (%s %s / month, %s employees)', $plan->nameEn, $version->version, Minor::format($version->priceMonthlyMinor), $version->currency, $version->entitlements->get('max_employees') ?? '?'))
            );
        }
        echo '</select></td></tr>';
        echo '<tr><th>' . esc_html__('Billing', 'wfo-hq') . '</th><td><select name="billing_cycle">';
        foreach (['monthly' => __('Monthly', 'wfo-hq'), 'yearly' => __('Yearly', 'wfo-hq')] as $value => $label) {
            printf('<option value="%s"%s>%s</option>', esc_attr($value), selected($old['billing_cycle'] ?? 'monthly', $value, false), esc_html($label));
        }
        echo '</select></td></tr>';
        printf('<tr><th><label for="notes">%s</label></th><td><textarea id="notes" name="notes" rows="3" class="large-text">%s</textarea></td></tr>', esc_html__('Notes', 'wfo-hq'), esc_textarea($old['notes'] ?? ''));
        do_action('wfohq_company_add_fields', $old); // rows other modules add to this form (Provisioning: create the site now)
        echo '</table><p class="description">' . esc_html__('The company starts as pending with its subscription waiting for setup; nothing is billed and no site is made yet.', 'wfo-hq') . '</p>';
        submit_button(__('Add company', 'wfo-hq'));
        echo '</form>';
    }

    private function companyView(Company $company): void
    {
        printf('<h1>%s <code>%s</code></h1>', esc_html($company->name), esc_html($company->slug));
        printf('<p><a href="%s">&larr; %s</a></p>', esc_url(Query::page(CompaniesModule::PAGE)), esc_html__('All companies', 'wfo-hq'));
        echo '<table class="form-table">';
        $rows = [
            __('Status', 'wfo-hq') => $company->status->value,
            __('Site', 'wfo-hq') => $company->siteUrl !== '' ? $company->siteUrl : '—',
            __('Contact', 'wfo-hq') => trim($company->contactEmail . '  ' . $company->contactPhone),
            __('Server', 'wfo-hq') => $company->serverCode !== '' ? $company->serverCode : '—',
            __('Admin invitation', 'wfo-hq') => $company->adminInviteStatus,
            __('Added', 'wfo-hq') => Time::show(Dates::toDb($company->createdAt)),
        ];
        foreach ($rows as $label => $value) {
            printf('<tr><th>%s</th><td>%s</td></tr>', esc_html($label), esc_html($value));
        }
        if ($company->notes !== '') {
            printf('<tr><th>%s</th><td>%s</td></tr>', esc_html__('Notes', 'wfo-hq'), nl2br(esc_html($company->notes)));
        }
        echo '</table>';

        $targets = $company->status->manualTargets();
        if ($targets !== []) {
            echo '<h2>' . esc_html__('Change company status', 'wfo-hq') . '</h2><form method="post" action="' . esc_url(AdminAction::url()) . '">';
            AdminAction::field('wfohq_company_status_' . $company->id, 'wfohq_company_status');
            printf('<input type="hidden" name="company_id" value="%d"><p><select name="status">', (int) $company->id);
            foreach ($targets as $target) {
                printf('<option value="%1$s">%1$s</option>', esc_attr($target->value));
            }
            echo '</select> ';
            printf('<input type="url" name="site_url" value="%s" placeholder="https://slug.example.com" class="regular-text"> ', esc_attr($company->siteUrl));
            printf('<input type="text" name="reason" placeholder="%s" required minlength="3" maxlength="255"> ', esc_attr__('Reason', 'wfo-hq'));
            printf('<button class="button" type="submit">%s</button></p>', esc_html__('Change status', 'wfo-hq'));
            echo '<p class="description">' . esc_html__('Live needs the site address. Archiving cancels a subscription that is still waiting for setup; any other subscription must be cancelled first.', 'wfo-hq') . '</p></form>';
        }

        do_action('wfohq_company_panels', $company->id);
    }
}
