<?php

namespace WfoHq\Companies\Application;

use WfoHq\Companies\Domain\Company;
use WfoHq\Companies\Domain\CompanyStatus;
use WfoHq\Companies\Domain\NewCompany;
use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Transaction;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Support\Reason;
use WfoHq\Subscriptions\Application\SubscriptionService;

final class CompanyService
{
    public const PER_PAGE = 20;

    public function __construct(
        private readonly CompanyRepository $companies,
        private readonly SubscriptionService $subscriptions,
        private readonly Transaction $transaction,
        private readonly Audit $audit,
        private readonly Clock $clock,
    ) {
    }

    /** Adds a company (pending) with its pending_setup subscription, all or nothing. */
    public function add(NewCompany $company, int $planVersionId, string $cycle): int
    {
        return $this->transaction->run(function () use ($company, $planVersionId, $cycle): int {
            if ($this->companies->slugExists($company->slug)) {
                throw new DomainError('company.slug_taken', 'Another company already uses the slug ' . $company->slug . '.');
            }
            $id = $this->companies->insert($company, $this->clock->now());
            $this->audit->record('company.created', 'company', $id, [
                'slug' => $company->slug, 'name' => $company->name, 'plan_version_id' => $planVersionId, 'billing_cycle' => $cycle,
            ]);
            $this->subscriptions->openForNewCompany($id, $planVersionId, $cycle);
            return $id;
        });
    }

    public function changeStatus(int $id, string $to, string $reason, string $siteUrl = ''): void
    {
        $target = CompanyStatus::tryFrom($to);
        if ($target === null) {
            throw new DomainError('company.status_invalid', 'Pick a company status.');
        }
        $reason = Reason::check($reason);
        $this->transaction->run(function () use ($id, $target, $reason, $siteUrl): void {
            $company = $this->companies->find($id, true); // lock order: company, then its subscription
            if ($company === null) {
                throw new DomainError('company.not_found', 'That company does not exist.');
            }
            $url = $company->assertCanMoveTo($target, $siteUrl);
            if ($target === CompanyStatus::Archived) {
                $this->subscriptions->closeForArchivedCompany($id, $reason);
            }
            $this->companies->updateStatus($id, $target, $url, $this->clock->now());
            $this->audit->record('company.status_changed', 'company', $id, [
                'from' => $company->status->value, 'to' => $target->value, 'reason' => $reason,
            ] + ($url !== $company->siteUrl ? ['site_url' => $url] : []));
        });
    }

    /**
     * Ahmed confirms the company admin can sign in (until phase 7 sends the invitation itself). One of the conditions
     * for the first paid period (phase 6).
     */
    public function confirmAdminAccess(int $id, string $reason): void
    {
        $reason = Reason::check($reason);
        $this->transaction->run(function () use ($id, $reason): void {
            $company = $this->companies->find($id, true);
            if ($company === null) {
                throw new DomainError('company.not_found', 'That company does not exist.');
            }
            if ($company->status === CompanyStatus::Archived) {
                throw new DomainError('company.archived', 'This company is archived.');
            }
            if (self::hasAdminAccess($company)) {
                throw new DomainError('company.admin_access_known', 'The admin\'s access is already confirmed.');
            }
            $this->companies->setAdminInviteStatus($id, 'confirmed', $this->clock->now());
            $this->audit->record('company.admin_access_confirmed', 'company', $id, ['from' => $company->adminInviteStatus, 'reason' => $reason]);
        });
    }

    /** Locks the company row for a provisioning step (lock order: company first). Must run inside a transaction. */
    public function lockForProvisioning(int $id): Company
    {
        if (!$this->transaction->inTransaction()) {
            throw new \LogicException('lockForProvisioning() must run inside a transaction.');
        }
        $company = $this->companies->find($id, true);
        if ($company === null) {
            throw new DomainError('company.not_found', 'That company does not exist.');
        }
        return $company;
    }

    /**
     * A status move made by provisioning (phase 7), on a company the caller locked. Only these moves:
     * pending → provisioning, provisioning → live / failed / pending, failed → pending / live.
     */
    public function moveForProvisioning(Company $company, CompanyStatus $to, string $siteUrl, int $jobId, string $why): void
    {
        $allowed = [
            CompanyStatus::Pending->value => [CompanyStatus::Provisioning],
            CompanyStatus::Provisioning->value => [CompanyStatus::Live, CompanyStatus::Failed, CompanyStatus::Pending],
            CompanyStatus::Failed->value => [CompanyStatus::Pending, CompanyStatus::Live],
        ];
        if (!in_array($to, $allowed[$company->status->value] ?? [], true)) {
            throw new DomainError('company.transition_not_allowed', sprintf('Provisioning cannot move a company from %s to %s.', $company->status->value, $to->value));
        }
        $url = $siteUrl !== '' ? $siteUrl : $company->siteUrl;
        if ($to === CompanyStatus::Live && ($url === '' || !str_starts_with($url, 'https://') || strlen($url) > 255)) {
            throw new DomainError('company.site_url_invalid', 'The site address must start with https://.');
        }
        $this->companies->updateStatus($company->id, $to, $url, $this->clock->now());
        $this->audit->record('company.status_changed', 'company', $company->id, [
            'from' => $company->status->value, 'to' => $to->value, 'by' => 'provisioning', 'job_id' => $jobId, 'reason' => $why,
        ] + ($url !== $company->siteUrl ? ['site_url' => $url] : []));
    }

    /**
     * The agent sent the company admin the invitation (phase 7.3), on a company the caller locked. Never lowers a
     * status that already gives access (sent, accepted, confirmed). Returns whether the status changed.
     */
    public function markInviteSent(Company $company, int $jobId): bool
    {
        if (self::hasAdminAccess($company) || $company->status === CompanyStatus::Archived) {
            return false;
        }
        $this->companies->setAdminInviteStatus($company->id, 'sent', $this->clock->now());
        $this->audit->record('company.admin_invited', 'company', $company->id, ['from' => $company->adminInviteStatus, 'by' => 'provisioning', 'job_id' => $jobId]);
        return true;
    }

    /** The company admin has been invited or confirmed by Ahmed. */
    public static function hasAdminAccess(Company $company): bool
    {
        return in_array($company->adminInviteStatus, ['sent', 'accepted', 'confirmed'], true);
    }

    public function get(int $id): ?Company
    {
        return $this->companies->find($id);
    }

    /** @return array{rows: list<Company>, total: int} */
    public function page(string $status, string $search, int $page): array
    {
        return $this->companies->page(CompanyStatus::tryFrom($status), trim($search), max(1, $page), self::PER_PAGE);
    }
}
