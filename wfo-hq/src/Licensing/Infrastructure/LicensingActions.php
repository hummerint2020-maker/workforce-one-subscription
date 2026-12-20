<?php

namespace WfoHq\Licensing\Infrastructure;

use WfoHq\Companies\Application\CompanyService;
use WfoHq\Licensing\Application\LicenceService;
use WfoHq\Platform\Admin\AdminAction;
use WfoHq\Platform\Admin\Input;
use WfoHq\Platform\Admin\Query;

final class LicensingActions
{
    /** The company page (owned by the Companies module), addressed by its slug only. */
    private const COMPANY_PAGE = 'wfo-hq-companies';

    public function __construct(private readonly LicenceService $licences, private readonly CompanyService $companies)
    {
    }

    public function issue(): void
    {
        $company = self::postedCompany();
        AdminAction::runAndShow('wfohq_licence_issue_' . $company, function (Input $in) use ($company): callable {
            $key = $this->licences->issue($company, $in->text('reason'));
            return $this->reveal($company, $key);
        }, self::back($company));
    }

    public function rotate(): void
    {
        $company = self::postedCompany();
        AdminAction::runAndShow('wfohq_licence_rotate_' . $company, function (Input $in) use ($company): callable {
            $key = $this->licences->rotate($company, $in->text('expected_prefix'), $in->text('reason'));
            return $this->reveal($company, $key);
        }, self::back($company));
    }

    public function revoke(): void
    {
        $company = self::postedCompany();
        AdminAction::run('wfohq_licence_revoke_' . $company, function (Input $in) use ($company): string {
            $this->licences->revoke($company, $in->text('expected_prefix'), $in->text('reason'));
            return __('Licence key revoked. The company site gets no answer from HQ now.', 'wfo-hq');
        }, self::back($company));
    }

    public function resetSite(): void
    {
        $company = self::postedCompany();
        AdminAction::run('wfohq_licence_reset_site_' . $company, function (Input $in) use ($company): string {
            $this->licences->resetSite($company, $in->text('expected_prefix'), $in->text('reason'));
            return __('Site binding reset. The next check binds the licence again.', 'wfo-hq');
        }, self::back($company));
    }

    private function reveal(int $company, string $key): callable
    {
        $name = (string) $this->companies->get($company)?->name;
        $back = self::back($company);
        return static function () use ($name, $key, $back): void {
            KeyRevealPage::render($name, $key, $back);
        };
    }

    private static function back(int $company): string
    {
        return Query::page(self::COMPANY_PAGE, ['company' => $company]);
    }

    private static function postedCompany(): int
    {
        return isset($_POST['company_id']) ? absint(wp_unslash($_POST['company_id'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- part of the nonce action checked right after.
    }
}
