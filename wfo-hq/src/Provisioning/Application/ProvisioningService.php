<?php

namespace WfoHq\Provisioning\Application;

use WfoHq\Companies\Application\CompanyService;
use WfoHq\Companies\Domain\Company;
use WfoHq\Companies\Domain\CompanyStatus;
use WfoHq\Licensing\Application\LicenceService;
use WfoHq\Plans\Application\PlanService;
use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Audit\RequestContext;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Db\Transaction;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Support\Reason;
use WfoHq\Provisioning\Domain\Job;
use WfoHq\Provisioning\Domain\JobPayload;
use WfoHq\Provisioning\Domain\JobStatus;
use WfoHq\Provisioning\Domain\JobType;
use WfoHq\Subscriptions\Application\SubscriptionService;

/** What Ahmed does with provisioning jobs from HQ (docs/tasks/phase-7-provisioning.md §3). */
final class ProvisioningService
{
    public const PER_PAGE = 30;

    public function __construct(
        private readonly JobRepository $jobs,
        private readonly CompanyService $companies,
        private readonly SubscriptionService $subscriptions,
        private readonly PlanService $plans,
        private readonly LicenceService $licences,
        private readonly ProvisioningSettings $settings,
        private readonly Transaction $transaction,
        private readonly Audit $audit,
        private readonly Clock $clock,
        private readonly RequestContext $context,
        private readonly AgentTokenRepository $agents,
    ) {
    }

    /** Queues the site for a pending company. */
    public function queueCreate(int $companyId, string $reason): int
    {
        $reason = Reason::check($reason);
        $this->assertOn();
        return $this->transaction->run(function () use ($companyId, $reason): int {
            $company = $this->companies->lockForProvisioning($companyId);
            if ($company->status !== CompanyStatus::Pending) {
                throw new DomainError('provisioning.company_not_pending', 'Only a pending company gets a new site. For a failed one, clean up and use "Cleaned up — retry".');
            }
            if ($this->jobs->unreviewed($companyId, JobType::Create->value) !== null) {
                throw new DomainError('provisioning.review_first', 'An earlier site job for this company is waiting for review: the site may be half made. Clean up and use "Cleaned up — retry", or close it first.');
            }
            if ($this->jobs->exists($companyId, JobType::Create->value, JobStatus::Succeeded->value)) {
                throw new DomainError('provisioning.site_made', 'This company\'s site was already made.');
            }
            return $this->insertCreate($company, $reason, null);
        });
    }

    /**
     * Ahmed's Send / Resend invite button: the agent asks the company site to email its admin a link to set a password.
     * Works with auto-invite off (that switch is only about sending it without a click).
     */
    public function queueInvite(int $companyId, string $reason): int
    {
        $reason = Reason::check($reason);
        $this->assertOn();
        return $this->transaction->run(function () use ($companyId, $reason): int {
            $company = $this->companies->lockForProvisioning($companyId);
            if ($company->status !== CompanyStatus::Live) {
                throw new DomainError('provisioning.company_not_live', 'Only a live company\'s site can send the invitation.');
            }
            return $this->insertInvite($company, $reason);
        });
    }

    /**
     * Sends the first invitation by itself when auto-invite is on and everything is in place: the company is live,
     * its site checked in with HQ, the admin has no access yet, and no invite job was ever made for it (so a failed
     * one is never repeated without Ahmed). Safe to call any number of times.
     *
     * @return int|null the new job's id
     */
    public function autoInviteIfDue(int $companyId): ?int
    {
        if (!$this->settings->enabled() || !$this->settings->autoInvite()) {
            return null;
        }
        return $this->transaction->run(function () use ($companyId): ?int {
            $company = $this->companies->lockForProvisioning($companyId);
            // Only sites the agent made: a site made by hand had its password handed over another way.
            if ($company->status !== CompanyStatus::Live || CompanyService::hasAdminAccess($company)
                || !$this->jobs->exists($companyId, JobType::Create->value, JobStatus::Succeeded->value)
                || $this->licences->forCompany($companyId)?->lastCheckAt === null
                || $this->jobs->everFor($companyId, JobType::ResendInvite->value)) {
                return null;
            }
            return $this->insertInvite($company, 'automatic: the site is live and checked in');
        });
    }

    /** Cancels a job that has not started; a key given to the agent stops working. */
    public function cancel(int $jobId, string $reason): void
    {
        $reason = Reason::check($reason);
        $peek = $this->peek($jobId);
        $this->transaction->run(function () use ($peek, $reason): void {
            $company = $this->companies->lockForProvisioning($peek->companyId);
            $job = $this->locked($peek->id);
            if (!($job->status === JobStatus::Queued || ($job->status === JobStatus::Claimed && !$job->started()))) {
                throw new DomainError('provisioning.cannot_cancel', 'Only a job that has not started can be cancelled. A started one goes to review if it stops.');
            }
            $now = $this->clock->now();
            $fields = ['status' => JobStatus::Cancelled->value, 'open_slot' => null, 'finished_at' => Dates::toDb($now), 'review_reason' => 'cancelled'];
            if ($job->status === JobStatus::Claimed && $job->licencePrefix !== '' && $this->licences->revokeDelivered($job->companyId, $job->licencePrefix, $job->id)) {
                $fields['licence_revoked_at'] = Dates::toDb($now);
            }
            $this->jobs->update($job->id, $fields, $now);
            if ($job->type === JobType::Create && $company->status === CompanyStatus::Provisioning) {
                $this->companies->moveForProvisioning($company, CompanyStatus::Pending, '', $job->id, 'job cancelled');
            }
            $this->audit->record('provisioning_job.cancelled', 'provisioning_job', $job->id, ['company_id' => $job->companyId, 'type' => $job->type->value, 'from' => $job->status->value, 'reason' => $reason]);
        });
    }

    /** After Ahmed ran remove_failed_company.sh: the failed attempt is closed and a new job queued. */
    public function retryAfterCleanup(int $jobId, string $reason): int
    {
        $reason = Reason::check($reason);
        $this->assertOn();
        $peek = $this->peek($jobId);
        return $this->transaction->run(function () use ($peek, $reason): int {
            $company = $this->companies->lockForProvisioning($peek->companyId);
            $job = $this->locked($peek->id);
            if ($job->type !== JobType::Create || $job->reviewedAt !== null || !in_array($job->status, [JobStatus::NeedsReview, JobStatus::Failed], true)) {
                throw new DomainError('provisioning.cannot_retry', 'Only a failed or stopped site job that nobody has closed yet can be retried.');
            }
            $now = $this->clock->now();
            $this->jobs->update($job->id, [
                'status' => JobStatus::Failed->value, 'reviewed_at' => Dates::toDb($now), 'reviewed_by' => $this->actor(),
                'finished_at' => Dates::toDb($job->finishedAt ?? $now),
            ], $now);
            if ($company->status === CompanyStatus::Failed || $company->status === CompanyStatus::Provisioning) {
                $this->companies->moveForProvisioning($company, CompanyStatus::Pending, '', $job->id, 'cleaned up, trying again');
                $company = $this->companies->lockForProvisioning($company->id);
            }
            if ($company->status !== CompanyStatus::Pending) {
                throw new DomainError('provisioning.company_not_pending', 'The company is ' . $company->status->value . ', so no new site is made.');
            }
            $this->audit->record('provisioning_job.reviewed', 'provisioning_job', $job->id, ['decision' => 'retry', 'reason' => $reason]);
            return $this->insertCreate($company, $reason, $job->id);
        });
    }

    /** Ahmed looked at the site and it works: the job and the company are marked done. */
    public function markSiteOk(int $jobId, string $siteUrl, string $reason): void
    {
        $reason = Reason::check($reason);
        $peek = $this->peek($jobId);
        $this->transaction->run(function () use ($peek, $siteUrl, $reason): void {
            $company = $this->companies->lockForProvisioning($peek->companyId);
            $job = $this->locked($peek->id);
            if ($job->type !== JobType::Create || $job->reviewedAt !== null || !in_array($job->status, [JobStatus::NeedsReview, JobStatus::Failed], true)) {
                throw new DomainError('provisioning.cannot_mark_ok', 'Only a failed or stopped site job that nobody has closed yet can be marked OK.');
            }
            if (!$job->started()) {
                throw new DomainError('provisioning.never_started', 'The agent never started this site, so there is nothing to mark OK. Close it and create the site again.');
            }
            $slug = (string) ($job->payload['slug'] ?? '');
            $siteUrl = trim($siteUrl) !== '' ? trim($siteUrl) : $job->siteUrl;
            $normal = JobPayload::normaliseSiteUrl($siteUrl, $slug, '');
            if ($normal === null) {
                throw new DomainError('provisioning.site_url_invalid', 'Write the site address (https://' . $slug . '.…, with nothing after the domain).');
            }
            $siteUrl = $normal;
            $now = $this->clock->now();
            $this->jobs->update($job->id, [
                'status' => JobStatus::Succeeded->value, 'site_url' => $siteUrl, 'reviewed_at' => Dates::toDb($now), 'reviewed_by' => $this->actor(),
                'finished_at' => Dates::toDb($job->finishedAt ?? $now),
            ], $now);
            if ($company->status === CompanyStatus::Failed || $company->status === CompanyStatus::Provisioning) {
                $this->companies->moveForProvisioning($company, CompanyStatus::Live, $siteUrl, $job->id, 'site checked by hand');
            }
            $this->audit->record('provisioning_job.reviewed', 'provisioning_job', $job->id, ['decision' => 'site_ok', 'site_url' => $siteUrl, 'reason' => $reason]);
        });
    }

    /** Closes a job Ahmed has dealt with in another way. */
    public function close(int $jobId, string $reason): void
    {
        $reason = Reason::check($reason);
        $peek = $this->peek($jobId);
        $this->transaction->run(function () use ($peek, $reason): void {
            $company = $this->companies->lockForProvisioning($peek->companyId);
            $job = $this->locked($peek->id);
            if ($job->reviewedAt !== null || !in_array($job->status, [JobStatus::NeedsReview, JobStatus::Failed], true)) {
                throw new DomainError('provisioning.cannot_close', 'Only a failed or stopped job that nobody has closed yet can be closed.');
            }
            $now = $this->clock->now();
            $this->jobs->update($job->id, [
                'status' => $job->status === JobStatus::NeedsReview ? JobStatus::Cancelled->value : JobStatus::Failed->value,
                'reviewed_at' => Dates::toDb($now), 'reviewed_by' => $this->actor(), 'finished_at' => Dates::toDb($job->finishedAt ?? $now),
            ], $now);
            if ($job->type === JobType::Create && !$job->started() && $company->status === CompanyStatus::Provisioning) {
                // Nothing was made: the company can get a new site job.
                $this->companies->moveForProvisioning($company, CompanyStatus::Pending, '', $job->id, 'job closed, nothing was made');
            }
            $this->audit->record('provisioning_job.reviewed', 'provisioning_job', $job->id, ['decision' => 'close', 'reason' => $reason]);
        });
    }

    public function find(int $id): ?Job
    {
        return $this->jobs->find($id);
    }

    /** @return list<Job> */
    public function forCompany(int $companyId): array
    {
        return $this->jobs->forCompany($companyId);
    }

    /** @return array{rows: list<Job>, total: int} */
    public function page(string $status, int $page): array
    {
        return $this->jobs->page($status, max(1, $page), self::PER_PAGE);
    }

    /** @return list<Job> */
    public function review(): array
    {
        return $this->jobs->review($this->clock->now()->modify('-15 minutes'));
    }

    public function enabled(): bool
    {
        return $this->settings->enabled();
    }

    private function insertCreate(Company $company, string $reason, ?int $retryOf): int
    {
        $s = $this->subscriptions->liveForCompany($company->id);
        $version = $s !== null ? $this->plans->version($s->planVersionId) : null;
        $plan = $version !== null ? $this->plans->plan($version->planId) : null;
        if ($plan === null) {
            throw new DomainError('provisioning.no_plan', 'This company has no live subscription with a plan.');
        }
        $payload = JobPayload::forCreate($company->slug, $company->name, $company->contactEmail, $plan->code);
        $now = $this->clock->now();
        $id = $this->jobs->insert([
            'company_id' => $company->id, 'type' => JobType::Create->value, 'status' => JobStatus::Queued->value,
            'open_slot' => JobType::Create->slot($company->id), 'server_code' => $company->serverCode,
            'payload' => (string) json_encode($payload, JSON_UNESCAPED_SLASHES), 'retry_of' => $retryOf,
            'queued_by' => $this->actor(), 'created_at' => Dates::toDb($now), 'updated_at' => Dates::toDb($now),
        ]);
        if ($id === null) {
            throw new DomainError('provisioning.job_open', 'This company already has a site job waiting or running.');
        }
        $this->audit->record('provisioning_job.queued', 'provisioning_job', $id, ['company_id' => $company->id, 'type' => 'create', 'slug' => $company->slug, 'retry_of' => $retryOf, 'reason' => $reason]);
        return $id;
    }

    private function insertInvite(Company $company, string $reason): int
    {
        $payload = JobPayload::forInvite($company->slug);
        $now = $this->clock->now();
        $id = $this->jobs->insert([
            'company_id' => $company->id, 'type' => JobType::ResendInvite->value, 'status' => JobStatus::Queued->value,
            'open_slot' => JobType::ResendInvite->slot($company->id), 'server_code' => $this->siteServer($company),
            'payload' => (string) json_encode($payload, JSON_UNESCAPED_SLASHES), 'retry_of' => null,
            'queued_by' => $this->actor(), 'created_at' => Dates::toDb($now), 'updated_at' => Dates::toDb($now),
        ]);
        if ($id === null) {
            throw new DomainError('provisioning.invite_open', 'An invitation for this company is already waiting or being sent.');
        }
        $this->audit->record('provisioning_job.queued', 'provisioning_job', $id, ['company_id' => $company->id, 'type' => 'resend_invite', 'slug' => $company->slug, 'reason' => $reason]);
        return $id;
    }

    /**
     * The server the company's site is on: the company's own server code, or else the code of the agent that made the
     * site (so with two servers the invitation goes to the one that has the site). '' when neither says.
     */
    private function siteServer(Company $company): string
    {
        if ($company->serverCode !== '') {
            return $company->serverCode;
        }
        foreach ($this->jobs->forCompany($company->id) as $job) {
            if ($job->type === JobType::Create && $job->status === JobStatus::Succeeded && $job->agentId !== null) {
                return $this->agents->find($job->agentId)->serverCode ?? '';
            }
        }
        return '';
    }

    private function assertOn(): void
    {
        if (!$this->settings->enabled()) {
            throw new DomainError('provisioning.off', 'Provisioning is off. Turn it on in Provisioning settings once the agent is installed.');
        }
    }

    private function peek(int $jobId): Job
    {
        $job = $this->jobs->find($jobId);
        if ($job === null) {
            throw new DomainError('provisioning.job_not_found', 'That job does not exist.');
        }
        return $job;
    }

    private function locked(int $jobId): Job
    {
        $job = $this->jobs->find($jobId, true);
        if ($job === null) {
            throw new DomainError('provisioning.job_not_found', 'That job does not exist.');
        }
        return $job;
    }

    private function actor(): int
    {
        return max(0, $this->context->actorUserId());
    }
}
