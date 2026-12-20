<?php

namespace WfoHq\Companies\Infrastructure;

use WfoHq\Companies\Application\CompanyService;
use WfoHq\Companies\Domain\NewCompany;
use WfoHq\Platform\Admin\AdminAction;
use WfoHq\Platform\Admin\Input;
use WfoHq\Platform\Admin\Query;

final class CompaniesActions
{
    public function __construct(private readonly CompanyService $companies)
    {
    }

    public function companyAdd(): void
    {
        AdminAction::run('wfohq_company_add', function (Input $in): string {
            $company = NewCompany::from($in->text('slug'), $in->text('name'), $in->email('contact_email'), $in->text('contact_phone'), $in->text('server_code'), $in->textarea('notes'));
            $this->companies->add($company, $in->int('plan_version_id'), $in->choice('billing_cycle', ['monthly', 'yearly']));
            return __('Company added with a subscription waiting for setup.', 'wfo-hq');
        }, Query::page(CompaniesModule::PAGE, ['action' => 'add']), Query::page(CompaniesModule::PAGE));
    }

    public function companyStatus(): void
    {
        $id = isset($_POST['company_id']) ? absint(wp_unslash($_POST['company_id'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- part of the nonce action checked right after.
        AdminAction::run('wfohq_company_status_' . $id, function (Input $in) use ($id): string {
            $this->companies->changeStatus($id, $in->text('status'), $in->text('reason'), $in->url('site_url'));
            return __('Company status changed.', 'wfo-hq');
        }, Query::page(CompaniesModule::PAGE, ['company' => $id]));
    }
}
