<?php

namespace WfoHq\Provisioning\Infrastructure;

use WfoHq\Companies\Application\CompanyService;
use WfoHq\Companies\Domain\CompanyStatus;
use WfoHq\Platform\Admin\AdminAction;
use WfoHq\Platform\Admin\Time;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Security\Capabilities;
use WfoHq\Provisioning\Application\ProvisioningService;
use WfoHq\Provisioning\Domain\Job;
use WfoHq\Provisioning\Domain\JobStatus;
use WfoHq\Provisioning\Domain\JobType;

/** On the company page: the site's jobs and what Ahmed can do with them. Prints nothing while provisioning is off. */
final class ProvisioningPanel
{
    public function __construct(private readonly ProvisioningService $provisioning, private readonly CompanyService $companies)
    {
    }

    public function render(int $companyId): void
    {
        if (!current_user_can(Capabilities::MANAGE) || !$this->provisioning->enabled()) {
            return;
        }
        $company = $this->companies->get($companyId);
        if ($company === null || $company->status === CompanyStatus::Archived) {
            return;
        }
        $jobs = $this->provisioning->forCompany($companyId);
        echo '<h2>' . esc_html__('Site', 'wfo-hq') . '</h2>';
        if ($jobs === []) {
            echo '<p>' . esc_html__('No site jobs yet.', 'wfo-hq') . '</p>';
        } else {
            echo '<table class="widefat striped" style="max-width:960px"><thead><tr>';
            foreach ([__('Job', 'wfo-hq'), __('Type', 'wfo-hq'), __('Status', 'wfo-hq'), __('Step / result', 'wfo-hq'), __('Tries', 'wfo-hq'), __('Trace', 'wfo-hq'), __('Updated', 'wfo-hq'), ''] as $head) {
                echo '<th>' . esc_html($head) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ($jobs as $job) {
                printf(
                    '<tr><td>#%d</td><td>%s</td><td>%s</td><td>%s</td><td>%d</td><td><code>%s</code></td><td>%s</td><td>',
                    (int) $job->id,
                    esc_html($job->type->value),
                    esc_html($job->status->value . ($job->reviewReason !== '' ? ' (' . $job->reviewReason . ')' : '') . ($job->reviewedAt !== null ? ' · ' . __('closed', 'wfo-hq') : '')),
                    esc_html(trim($job->stage . ' ' . $job->resultCode . ($job->failedStep !== '' ? ' @ ' . $job->failedStep : '') . ($job->siteUrl !== '' ? ' · ' . $job->siteUrl : ''))),
                    (int) $job->attempts,
                    esc_html($job->traceId),
                    esc_html(Time::show(Dates::toDb($job->updatedAt)))
                );
                $this->actions($job);
                echo '</td></tr>';
            }
            echo '</tbody></table>';
        }
        $openCreate = false;
        $made = false;
        foreach ($jobs as $job) {
            if ($job->type === JobType::Create && ($job->status->isOpen() || ($job->reviewedAt === null && in_array($job->status, [JobStatus::NeedsReview, JobStatus::Failed], true)))) {
                $openCreate = true;
            }
            if ($job->type === JobType::Create && $job->status === JobStatus::Succeeded) {
                $made = true;
            }
        }
        $openInvite = false;
        foreach ($jobs as $job) {
            if ($job->type === JobType::ResendInvite && $job->status->isOpen()) {
                $openInvite = true;
            }
        }
        if ($company->status === CompanyStatus::Live && !$openInvite) {
            $sent = CompanyService::hasAdminAccess($company);
            echo '<form method="post" action="' . esc_url(AdminAction::url()) . '">';
            AdminAction::field('wfohq_provisioning_invite_' . $companyId, 'wfohq_provisioning_invite');
            printf('<input type="hidden" name="company_id" value="%d">', (int) $companyId);
            printf('<p><input type="text" name="reason" value="%s" required minlength="3" maxlength="255"> ', esc_attr($sent ? __('the admin asked for a new link', 'wfo-hq') : __('first invitation', 'wfo-hq')));
            printf(
                '<button class="button" type="submit">%s</button> <span class="description">%s</span></p></form>',
                esc_html($sent ? __('Resend invite', 'wfo-hq') : __('Send invite', 'wfo-hq')),
                esc_html__('The company site emails its admin a link to set a password.', 'wfo-hq')
            );
        }
        if ($company->status === CompanyStatus::Pending && !$openCreate && !$made) {
            echo '<form method="post" action="' . esc_url(AdminAction::url()) . '">';
            AdminAction::field('wfohq_provisioning_create_' . $companyId, 'wfohq_provisioning_create');
            printf('<input type="hidden" name="company_id" value="%d">', (int) $companyId);
            printf('<p><input type="text" name="reason" value="%s" required minlength="3" maxlength="255"> ', esc_attr__('new company', 'wfo-hq'));
            printf('<button class="button button-primary" type="submit">%s</button></p></form>', esc_html__('Create site', 'wfo-hq'));
        }
    }

    private function actions(Job $job): void
    {
        $form = static function (string $action, int $jobId, string $label, string $extra = '', string $class = 'button'): void {
            echo '<form method="post" action="' . esc_url(AdminAction::url()) . '" style="margin:4px 0">';
            AdminAction::field($action . '_' . $jobId, $action);
            printf('<input type="hidden" name="job_id" value="%d">', (int) $jobId);
            echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts below.
            printf('<input type="text" name="reason" placeholder="%s" required minlength="3" maxlength="255"> <button class="%s" type="submit">%s</button></form>', esc_attr__('Reason', 'wfo-hq'), esc_attr($class), esc_html($label));
        };
        if ($job->status === JobStatus::Queued || ($job->status === JobStatus::Claimed && !$job->started())) {
            $form('wfohq_provisioning_cancel', $job->id, __('Cancel', 'wfo-hq'), '', 'button-link-delete');
            return;
        }
        if ($job->reviewedAt !== null || !in_array($job->status, [JobStatus::NeedsReview, JobStatus::Failed], true)) {
            return;
        }
        if ($job->type !== JobType::Create) {
            $form('wfohq_provisioning_close', $job->id, __('Close', 'wfo-hq'), '', 'button-link-delete');
            return;
        }
        echo '<details><summary>' . esc_html__('Deal with it', 'wfo-hq') . '</summary>';
        $form('wfohq_provisioning_retry', $job->id, __('Cleaned up — retry', 'wfo-hq'), '<p><label><input type="checkbox" name="cleaned" value="1" required> '
            . esc_html__('I ran remove_failed_company.sh on the server and it printed "Cleaned"', 'wfo-hq') . '</label></p>');
        if ($job->started()) {
            $form('wfohq_provisioning_ok', $job->id, __('Mark site OK', 'wfo-hq'), sprintf('<input type="url" name="site_url" value="%s" placeholder="https://" class="regular-text"> ', esc_attr($job->siteUrl)));
        }
        $form('wfohq_provisioning_close', $job->id, __('Close', 'wfo-hq'), '', 'button-link-delete');
        echo '</details>';
    }
}
