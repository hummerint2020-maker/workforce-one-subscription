<?php

namespace WfoHq\Provisioning\Infrastructure;

use WfoHq\Platform\Admin\AdminAction;
use WfoHq\Platform\Admin\Input;
use WfoHq\Platform\Admin\Query;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Provisioning\Application\AgentTokenService;
use WfoHq\Provisioning\Application\ProvisioningService;

/** The provisioning forms. Every nonce names the object it changes. */
final class ProvisioningActions
{
    private const COMPANY_PAGE = 'wfo-hq-companies';

    public function __construct(private readonly ProvisioningService $provisioning, private readonly AgentTokenService $tokens)
    {
    }

    public function createAgent(): void
    {
        AdminAction::runAndShow('wfohq_agent_create', function (Input $in): callable {
            $name = $in->text('name');
            $made = $this->tokens->create($name, $in->text('server_code'), $in->text('allowed_ip'), $in->text('base_domain'));
            $token = $made['token'];
            return static function () use ($name, $token): void {
                TokenRevealPage::render($name, $token, ProvisioningPage::url('agents'));
            };
        }, ProvisioningPage::url('agents'));
    }

    public function revokeAgent(): void
    {
        $id = self::posted('agent_id');
        AdminAction::run('wfohq_agent_revoke_' . $id, function (Input $in) use ($id): string {
            $this->tokens->revoke($id, $in->text('expected_prefix'), $in->text('reason'), $in->bool('even_if_busy'));
            return __('Agent token revoked. That agent gets no more work.', 'wfo-hq');
        }, ProvisioningPage::url('agents'));
    }

    public function queueCreate(): void
    {
        $company = self::posted('company_id');
        AdminAction::run('wfohq_provisioning_create_' . $company, function (Input $in) use ($company): string {
            $this->provisioning->queueCreate($company, $in->text('reason'));
            return __('The site is queued. The agent picks it up within a minute.', 'wfo-hq');
        }, self::companyPage($company));
    }

    public function queueInvite(): void
    {
        $company = self::posted('company_id');
        AdminAction::run('wfohq_provisioning_invite_' . $company, function (Input $in) use ($company): string {
            $this->provisioning->queueInvite($company, $in->text('reason'));
            return __('The invitation is queued. The agent asks the site to send it within a minute.', 'wfo-hq');
        }, self::companyPage($company));
    }

    public function cancel(): void
    {
        $job = self::posted('job_id');
        AdminAction::run('wfohq_provisioning_cancel_' . $job, function (Input $in) use ($job): string {
            $this->provisioning->cancel($job, $in->text('reason'));
            return __('Job cancelled.', 'wfo-hq');
        }, $this->back($job));
    }

    public function retry(): void
    {
        $job = self::posted('job_id');
        AdminAction::run('wfohq_provisioning_retry_' . $job, function (Input $in) use ($job): string {
            if (!$in->bool('cleaned')) {
                throw new DomainError('provisioning.not_cleaned', 'Tick the box once remove_failed_company.sh has printed "Cleaned" on the server: the site script cannot run over a half-made site.');
            }
            $this->provisioning->retryAfterCleanup($job, $in->text('reason'));
            return __('A new site job is queued.', 'wfo-hq');
        }, $this->back($job));
    }

    public function markOk(): void
    {
        $job = self::posted('job_id');
        AdminAction::run('wfohq_provisioning_ok_' . $job, function (Input $in) use ($job): string {
            $this->provisioning->markSiteOk($job, $in->url('site_url'), $in->text('reason'));
            return __('Marked OK: the company is live.', 'wfo-hq');
        }, $this->back($job));
    }

    public function close(): void
    {
        $job = self::posted('job_id');
        AdminAction::run('wfohq_provisioning_close_' . $job, function (Input $in) use ($job): string {
            $this->provisioning->close($job, $in->text('reason'));
            return __('Job closed.', 'wfo-hq');
        }, $this->back($job));
    }

    public function saveSettings(): void
    {
        AdminAction::run('wfohq_provisioning_settings', function (Input $in): string {
            $minutes = $in->int('claim_minutes');
            $attempts = $in->int('max_attempts');
            if ($minutes < 10 || $minutes > 120 || $attempts < 1 || $attempts > 20) {
                throw new DomainError('provisioning.settings_invalid', 'A claim lasts 10 to 120 minutes, and 1 to 20 automatic retries are allowed.');
            }
            update_option(ProvisioningSettingsReader::ENABLED, $in->bool('enabled') ? '1' : '0', false);
            update_option(ProvisioningSettingsReader::AUTO_INVITE, $in->bool('auto_invite') ? '1' : '0', false);
            update_option(ProvisioningSettingsReader::CLAIM_MINUTES, $minutes, false);
            update_option(ProvisioningSettingsReader::MAX_ATTEMPTS, $attempts, false);
            return __('Provisioning settings saved.', 'wfo-hq');
        }, ProvisioningPage::url('settings'));
    }

    private function back(int $jobId): string
    {
        $job = $this->provisioning->find($jobId);
        return $job !== null ? self::companyPage($job->companyId) : ProvisioningPage::url('review');
    }

    private static function companyPage(int $company): string
    {
        return Query::page(self::COMPANY_PAGE, ['company' => $company]);
    }

    private static function posted(string $name): int
    {
        return isset($_POST[$name]) ? absint(wp_unslash($_POST[$name])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- part of the nonce action checked right after.
    }
}
