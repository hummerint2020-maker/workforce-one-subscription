<?php

namespace WfoHq\Provisioning\Infrastructure;

use WfoHq\Companies\Application\CompanyService;
use WfoHq\Platform\Admin\AdminAction;
use WfoHq\Platform\Admin\Flash;
use WfoHq\Platform\Admin\Query;
use WfoHq\Platform\Admin\Time;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Security\Capabilities;
use WfoHq\Provisioning\Application\AgentTokenService;
use WfoHq\Provisioning\Application\ProvisioningService;
use WfoHq\Provisioning\Application\ProvisioningSettings;
use WfoHq\Provisioning\Domain\Job;
use WfoHq\Provisioning\Domain\JobStatus;

/** Provisioning: agents, jobs, the review list and the settings, as tabs. */
final class ProvisioningPage
{
    public const SLUG = 'wfo-hq-provisioning';

    public function __construct(
        private readonly ProvisioningService $provisioning,
        private readonly AgentTokenService $tokens,
        private readonly CompanyService $companies,
        private readonly ProvisioningSettings $settings,
        private readonly Clock $clock,
    ) {
    }

    public static function url(string $tab = 'agents'): string
    {
        return Query::page(self::SLUG, ['tab' => $tab]);
    }

    public function render(): void
    {
        if (!current_user_can(Capabilities::MANAGE)) {
            wp_die(esc_html__('You do not have access to this page.', 'wfo-hq'), '', ['response' => 403]);
        }
        $tab = Query::key('tab');
        $tabs = ['agents' => __('Agents', 'wfo-hq'), 'jobs' => __('Jobs', 'wfo-hq'), 'review' => __('Review', 'wfo-hq'), 'settings' => __('Settings', 'wfo-hq')];
        $tab = isset($tabs[$tab]) ? $tab : 'agents';
        echo '<div class="wrap"><h1>' . esc_html__('Provisioning', 'wfo-hq') . '</h1>';
        $old = Flash::render();
        if (!$this->settings->enabled()) {
            printf('<div class="notice notice-info inline"><p>%s</p></div>', esc_html__('Provisioning is off: agents get "provisioning off" and nothing is queued. Turn it on in Settings once the agent is installed and its check passes.', 'wfo-hq'));
        }
        echo '<nav class="nav-tab-wrapper">';
        foreach ($tabs as $key => $label) {
            printf('<a class="nav-tab%s" href="%s">%s</a>', $key === $tab ? ' nav-tab-active' : '', esc_url(self::url($key)), esc_html($label));
        }
        echo '</nav>';
        match ($tab) {
            'jobs' => $this->jobs(),
            'review' => $this->review(),
            'settings' => $this->settingsForm($old),
            default => $this->agents($old),
        };
        echo '</div>';
    }

    /** @param array<string, string> $old */
    private function agents(array $old): void
    {
        echo '<h2>' . esc_html__('Add an agent', 'wfo-hq') . '</h2><p class="description">' . esc_html__('An agent is the small program on the customers\' server that makes the sites. It asks HQ every minute for work with its token.', 'wfo-hq') . '</p>';
        echo '<form method="post" action="' . esc_url(AdminAction::url()) . '"><table class="form-table">';
        AdminAction::field('wfohq_agent_create', 'wfohq_agent_create');
        $field = static function (string $name, string $label, string $help, string $value) {
            printf('<tr><th><label for="%1$s">%2$s</label></th><td><input type="text" id="%1$s" name="%1$s" value="%3$s" class="regular-text">%4$s</td></tr>', esc_attr($name), esc_html($label), esc_attr($value), $help !== '' ? '<p class="description">' . esc_html($help) . '</p>' : '');
        };
        $field('name', __('Name', 'wfo-hq'), '', $old['name'] ?? '');
        $field('server_code', __('Server code', 'wfo-hq'), __('Optional: the agent then takes only companies with this server code.', 'wfo-hq'), $old['server_code'] ?? '');
        $field('allowed_ip', __('Server IP', 'wfo-hq'), __('Optional but best: the token works only from this address.', 'wfo-hq'), $old['allowed_ip'] ?? '');
        $field('base_domain', __('Base domain', 'wfo-hq'), __('Optional: site addresses the agent reports must be under it.', 'wfo-hq'), $old['base_domain'] ?? '');
        printf('</table><p><button class="button button-primary" type="submit">%s</button></p></form>', esc_html__('Create token', 'wfo-hq'));

        echo '<h2>' . esc_html__('Agents', 'wfo-hq') . '</h2><table class="widefat striped"><thead><tr>';
        foreach ([__('Name', 'wfo-hq'), __('Token', 'wfo-hq'), __('Server', 'wfo-hq'), __('Last seen', 'wfo-hq'), __('Version', 'wfo-hq'), ''] as $head) {
            echo '<th>' . esc_html($head) . '</th>';
        }
        echo '</tr></thead><tbody>';
        $all = $this->tokens->all();
        if ($all === []) {
            echo '<tr><td colspan="6">' . esc_html__('No agents yet.', 'wfo-hq') . '</td></tr>';
        }
        foreach ($all as $token) {
            printf(
                '<tr><td>%s</td><td><code>%s…</code></td><td>%s</td><td>%s</td><td>%s</td><td>',
                esc_html($token->name),
                esc_html($token->prefix),
                esc_html(trim($token->serverCode . ' ' . $token->allowedIp . ' ' . $token->baseDomain)),
                esc_html($token->lastUsedAt !== null ? Time::show(Dates::toDb($token->lastUsedAt)) . ' · ' . $token->lastIp : __('Never', 'wfo-hq')),
                esc_html($token->lastAgentVersion)
            );
            if ($token->isActive()) {
                echo '<details><summary>' . esc_html__('Revoke', 'wfo-hq') . '</summary><form method="post" action="' . esc_url(AdminAction::url()) . '">';
                AdminAction::field('wfohq_agent_revoke_' . $token->id, 'wfohq_agent_revoke');
                printf('<input type="hidden" name="agent_id" value="%d"><input type="hidden" name="expected_prefix" value="%s">', (int) $token->id, esc_attr($token->prefix));
                printf('<p><label><input type="checkbox" name="even_if_busy" value="1"> %s</label></p>', esc_html__('Revoke anyway, even if it is working on a job', 'wfo-hq'));
                printf('<p><input type="text" name="reason" placeholder="%s" required minlength="3" maxlength="255"> <button class="button-link-delete" type="submit">%s</button></p></form></details>', esc_attr__('Reason', 'wfo-hq'), esc_html__('Revoke now', 'wfo-hq'));
            } else {
                echo esc_html__('revoked', 'wfo-hq') . ' ' . esc_html(Time::show($token->revokedAt !== null ? Dates::toDb($token->revokedAt) : null));
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private function jobs(): void
    {
        $status = Query::key('status');
        $page = max(1, Query::int('paged'));
        echo '<ul class="subsubsub">';
        $links = [sprintf('<li><a href="%s"%s>%s</a></li>', esc_url(self::url('jobs')), $status === '' ? ' class="current"' : '', esc_html__('All', 'wfo-hq'))];
        foreach (JobStatus::cases() as $case) {
            $links[] = sprintf('<li><a href="%s"%s>%s</a></li>', esc_url(Query::page(self::SLUG, ['tab' => 'jobs', 'status' => $case->value])), $case->value === $status ? ' class="current"' : '', esc_html($case->value));
        }
        echo implode(' | ', $links) . '</ul><br class="clear">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each part escaped above.
        $result = $this->provisioning->page($status, $page);
        $this->table($result['rows']);
        $pages = (int) ceil($result['total'] / ProvisioningService::PER_PAGE);
        for ($i = 1; $pages > 1 && $i <= $pages; $i++) {
            printf($i === $page ? ' <strong>%2$d</strong>' : ' <a href="%1$s">%2$d</a>', esc_url(Query::page(self::SLUG, array_filter(['tab' => 'jobs', 'status' => $status, 'paged' => $i]))), (int) $i);
        }
    }

    private function review(): void
    {
        echo '<p class="description">' . esc_html__('Jobs that need you: a site that may be half made, a failed job, or a job waiting more than 15 minutes. Open the company to act.', 'wfo-hq') . '</p>';
        $now = $this->clock->now();
        foreach ($this->tokens->all() as $token) {
            if ($token->isActive() && ($token->lastUsedAt === null || $token->lastUsedAt < $now->modify('-10 minutes'))) {
                printf('<div class="notice notice-warning inline"><p>%s</p></div>', esc_html(sprintf(
                    /* translators: 1: agent name, 2: time */
                    __('The agent "%1$s" has not asked for work since %2$s. Check the server (see the agent guide).', 'wfo-hq'),
                    $token->name,
                    $token->lastUsedAt !== null ? Time::show(Dates::toDb($token->lastUsedAt)) : __('it was made', 'wfo-hq')
                )));
            }
        }
        $this->table($this->provisioning->review());
    }

    /** @param array<string, string> $old */
    private function settingsForm(array $old): void
    {
        echo '<form method="post" action="' . esc_url(AdminAction::url()) . '"><table class="form-table">';
        AdminAction::field('wfohq_provisioning_settings', 'wfohq_provisioning_settings');
        printf('<tr><th>%s</th><td><label><input type="checkbox" name="enabled" value="1"%s> %s</label></td></tr>', esc_html__('Provisioning', 'wfo-hq'), checked($this->settings->enabled(), true, false), esc_html__('On', 'wfo-hq'));
        printf(
            '<tr><th>%s</th><td><label><input type="checkbox" name="auto_invite" value="1"%s> %s</label><p class="description">%s</p></td></tr>',
            esc_html__('Admin invitation', 'wfo-hq'),
            checked($this->settings->autoInvite(), true, false),
            esc_html__('Send it by itself after the site\'s first check', 'wfo-hq'),
            esc_html__('Needs working email on company sites. Until then keep it off and confirm the admin\'s access by hand.', 'wfo-hq')
        );
        printf('<tr><th>%s</th><td><input type="number" name="claim_minutes" min="10" max="120" value="%d"></td></tr>', esc_html__('A claim lasts (minutes)', 'wfo-hq'), (int) ($old['claim_minutes'] ?? $this->settings->claimMinutes()));
        printf('<tr><th>%s</th><td><input type="number" name="max_attempts" min="1" max="20" value="%d"></td></tr>', esc_html__('Automatic retries before review', 'wfo-hq'), (int) ($old['max_attempts'] ?? $this->settings->maxAttempts()));
        printf('</table><p><button class="button button-primary" type="submit">%s</button></p></form>', esc_html__('Save settings', 'wfo-hq'));
    }

    /** @param list<Job> $jobs */
    private function table(array $jobs): void
    {
        echo '<table class="widefat striped"><thead><tr>';
        foreach ([__('Job', 'wfo-hq'), __('Company', 'wfo-hq'), __('Type', 'wfo-hq'), __('Status', 'wfo-hq'), __('Step / result', 'wfo-hq'), __('Tries', 'wfo-hq'), __('Trace', 'wfo-hq'), __('Updated', 'wfo-hq')] as $head) {
            echo '<th>' . esc_html($head) . '</th>';
        }
        echo '</tr></thead><tbody>';
        if ($jobs === []) {
            echo '<tr><td colspan="8">' . esc_html__('Nothing here.', 'wfo-hq') . '</td></tr>';
        }
        foreach ($jobs as $job) {
            $company = $this->companies->get($job->companyId);
            printf(
                '<tr><td>#%d</td><td><a href="%s">%s</a></td><td>%s</td><td>%s</td><td>%s</td><td>%d</td><td><code>%s</code></td><td>%s</td></tr>',
                (int) $job->id,
                esc_url(Query::page('wfo-hq-companies', ['company' => $job->companyId])),
                esc_html($company !== null ? $company->name : '#' . $job->companyId),
                esc_html($job->type->value),
                esc_html($job->status->value . ($job->reviewReason !== '' ? ' (' . $job->reviewReason . ')' : '')),
                esc_html(trim($job->stage . ' ' . $job->resultCode . ($job->failedStep !== '' ? ' @ ' . $job->failedStep : ''))),
                (int) $job->attempts,
                esc_html($job->traceId !== '' ? substr($job->traceId, 0, 8) . '…' : '—'),
                esc_html(Time::show(Dates::toDb($job->updatedAt)))
            );
        }
        echo '</tbody></table>';
    }
}
