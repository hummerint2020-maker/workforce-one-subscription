<?php

namespace WfoHq\Provisioning\Application;

use WfoHq\Companies\Application\CompanyService;
use WfoHq\Companies\Domain\CompanyStatus;
use WfoHq\Licensing\Application\LicenceService;
use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Db\Transaction;
use WfoHq\Platform\Security\Random;
use WfoHq\Provisioning\Domain\AgentToken;
use WfoHq\Provisioning\Domain\Job;
use WfoHq\Provisioning\Domain\JobPayload;
use WfoHq\Provisioning\Domain\JobStatus;
use WfoHq\Provisioning\Domain\JobType;
use WfoHq\Provisioning\Domain\ResultCode;

/**
 * What the agent asks for (docs/tasks/phase-7-provisioning.md §2): the next job, a claim, renewals and the result.
 * Lock order everywhere: company, then job, then licence. Plain reads happen before the transaction starts, so the
 * reads after the locks see what other transactions committed meanwhile.
 */
final class AgentApiService
{
    public const RENEW_SECONDS = 300;

    public function __construct(
        private readonly JobRepository $jobs,
        private readonly CompanyService $companies,
        private readonly LicenceService $licences,
        private readonly ProvisioningSettings $settings,
        private readonly Transaction $transaction,
        private readonly Audit $audit,
        private readonly Clock $clock,
        private readonly Random $random,
    ) {
    }

    /**
     * @param list<string> $types the job types the agent knows
     * @return array{id: int, type: string, queued_at: string}|null
     */
    public function poll(AgentToken $agent, array $types): ?array
    {
        $this->sweepExpired(20);
        $known = array_values(array_intersect($types, [JobType::Create->value, JobType::ResendInvite->value]));
        if ($known === []) {
            return null;
        }
        $job = $this->jobs->oldestQueued($known, $agent->serverCode);
        return $job === null ? null : ['id' => $job->id, 'type' => $job->type->value, 'queued_at' => $job->createdAt->format('Y-m-d\TH:i:s\Z')];
    }

    /** @return array<string, mixed> the claim answer (the claim token and the licence key appear only here) */
    public function claim(AgentToken $agent, int $jobId, string $requestId): array
    {
        if (!preg_match('/^[A-Za-z0-9-]{8,64}$/D', $requestId)) {
            throw new AgentRefused(422, 'request_invalid', 'request_id must be 8-64 letters, digits or dashes.');
        }
        $peek = $this->jobs->find($jobId);
        if ($peek === null || !$agent->serves($peek->serverCode)) {
            throw new AgentRefused(404, 'job_not_found', 'No such job.');
        }
        $outcome = $this->transaction->run(function () use ($agent, $peek, $requestId): array {
            $company = $this->companies->lockForProvisioning($peek->companyId);
            $job = $this->locked($peek->id);
            $replay = $job->status === JobStatus::Claimed && $job->agentId === $agent->id && !$job->started()
                && $job->claimRequestId !== '' && hash_equals($job->claimRequestId, $requestId);
            if (!$replay) {
                if ($job->status === JobStatus::Claimed || $job->status === JobStatus::Running) {
                    return ['refuse' => [409, 'job_taken', 'Another claim holds this job.']];
                }
                if ($job->status !== JobStatus::Queued) {
                    return ['refuse' => [409, 'job_not_queued', 'This job is not waiting any more.']];
                }
            }
            $now = $this->clock->now();
            $companyOk = $job->type === JobType::Create
                ? in_array($company->status, [CompanyStatus::Pending, CompanyStatus::Provisioning], true)
                : $company->status === CompanyStatus::Live;
            if (!$companyOk) {
                // Ahmed changed the company meanwhile: the job no longer applies, and a key already given out stops working.
                $fields = ['status' => JobStatus::Cancelled->value, 'open_slot' => null, 'review_reason' => 'company_changed', 'finished_at' => Dates::toDb($now)];
                if ($job->status === JobStatus::Claimed && $job->licencePrefix !== '' && $this->licences->revokeDelivered($job->companyId, $job->licencePrefix, $job->id)) {
                    $fields['licence_revoked_at'] = Dates::toDb($now);
                }
                $this->jobs->update($job->id, $fields, $now);
                $this->audit->record('provisioning_job.cancelled', 'provisioning_job', $job->id, ['company_id' => $job->companyId, 'reason' => 'company is ' . $company->status->value]);
                return ['refuse' => [409, 'company_changed', 'The company changed in HQ; the job was cancelled.']];
            }
            if ($job->type === JobType::Create && $company->status === CompanyStatus::Pending) {
                $this->companies->moveForProvisioning($company, CompanyStatus::Provisioning, '', $job->id, 'claimed by agent ' . $agent->name);
            }
            $licence = $job->type === JobType::Create ? $this->licences->issueForProvisioning($job->companyId, $job->id) : null;
            $claimToken = $this->token(32);
            $traceId = $replay ? $job->traceId : bin2hex($this->random->bytes(16));
            $expires = $now->modify('+' . $this->settings->claimMinutes() . ' minutes');
            $this->jobs->update($job->id, [
                'status' => JobStatus::Claimed->value, 'agent_id' => $agent->id, 'claim_token_hash' => hash('sha256', $claimToken),
                'claim_request_id' => $requestId, 'trace_id' => $traceId, 'claimed_at' => Dates::toDb($now), 'claim_expires_at' => Dates::toDb($expires),
                'stage' => 'claimed', 'licence_prefix' => $licence['prefix'] ?? '', 'licence_delivered_at' => $licence !== null ? Dates::toDb($now) : null,
                'attempts' => $replay ? $job->attempts : $job->attempts + 1,
            ], $now);
            $this->audit->record('provisioning_job.claimed', 'provisioning_job', $job->id, [
                'company_id' => $job->companyId, 'agent_id' => $agent->id, 'trace_id' => $traceId, 'prefix' => $licence['prefix'] ?? '', 'replay' => $replay,
            ]);
            $answer = [
                'job' => ['id' => $job->id, 'type' => $job->type->value],
                'claim_token' => $claimToken,
                'trace_id' => $traceId,
                'claim_expires_at' => $expires->format('Y-m-d\TH:i:s\Z'),
                'renew_every' => self::RENEW_SECONDS,
                'payload' => $job->payload,
            ];
            if ($licence !== null) {
                $answer['licence'] = ['key' => $licence['key'], 'prefix' => $licence['prefix']];
            }
            return ['answer' => $answer];
        });
        if (isset($outcome['refuse'])) {
            [$status, $code, $message] = $outcome['refuse'];
            throw new AgentRefused($status, $code, $message);
        }
        return $outcome['answer'];
    }

    /** @return array{claim_expires_at: string} */
    public function renew(AgentToken $agent, int $jobId, string $claimToken, string $traceId, string $stage): array
    {
        if (!in_array($stage, ['running', 'checking'], true)) {
            throw new AgentRefused(422, 'request_invalid', 'stage must be running or checking.');
        }
        $peek = $this->jobs->find($jobId);
        if ($peek === null) {
            throw new AgentRefused(409, 'claim_lost', 'This claim is no longer valid. Stop and do not run anything for this job.');
        }
        $outcome = $this->transaction->run(function () use ($agent, $peek, $claimToken, $traceId, $stage): array {
            $company = $this->companies->lockForProvisioning($peek->companyId);
            $job = $this->locked($peek->id);
            if (!$this->owns($agent, $job, $claimToken, $traceId)
                || !($job->status === JobStatus::Claimed || $job->status === JobStatus::Running || $job->lateClaimStillAccepted())) {
                return ['refuse' => true];
            }
            $now = $this->clock->now();
            if ($job->type === JobType::Create && !$job->started() && $company->status !== CompanyStatus::Provisioning) {
                // Ahmed changed the company before the site was started: nothing may run for it.
                $fields = ['status' => JobStatus::Cancelled->value, 'open_slot' => null, 'review_reason' => 'company_changed', 'finished_at' => Dates::toDb($now)];
                if ($job->licencePrefix !== '' && $this->licences->revokeDelivered($job->companyId, $job->licencePrefix, $job->id)) {
                    $fields['licence_revoked_at'] = Dates::toDb($now);
                }
                $this->jobs->update($job->id, $fields, $now);
                $this->audit->record('provisioning_job.cancelled', 'provisioning_job', $job->id, ['company_id' => $job->companyId, 'reason' => 'company is ' . $company->status->value]);
                return ['refuse' => true];
            }
            if ($job->type === JobType::ResendInvite && $company->status !== CompanyStatus::Live) {
                // Ahmed suspended or archived the company after the claim: no email goes out.
                $this->jobs->update($job->id, ['status' => JobStatus::Cancelled->value, 'open_slot' => null, 'review_reason' => 'company_changed', 'finished_at' => Dates::toDb($now)], $now);
                $this->audit->record('provisioning_job.cancelled', 'provisioning_job', $job->id, ['company_id' => $job->companyId, 'reason' => 'company is ' . $company->status->value]);
                return ['refuse' => true];
            }
            if ($job->lateClaimStillAccepted() && $this->jobs->openFor($job->companyId, $job->type->value) !== null) {
                return ['refuse' => true]; // another job of this type is open now: this claim cannot come back
            }
            $expires = $now->modify('+' . $this->settings->claimMinutes() . ' minutes');
            $fields = ['claim_expires_at' => Dates::toDb($expires), 'stage' => $stage];
            if ($job->status !== JobStatus::Running) {
                $fields['status'] = JobStatus::Running->value;
                $fields['review_reason'] = '';
                if ($job->lateClaimStillAccepted()) {
                    $fields['open_slot'] = $job->type->slot($job->companyId);
                }
                if (!$job->started()) {
                    $fields['started_at'] = Dates::toDb($now);
                }
            }
            $this->jobs->update($job->id, $fields, $now);
            if ($job->status !== JobStatus::Running) {
                $this->audit->record('provisioning_job.started', 'provisioning_job', $job->id, ['trace_id' => $job->traceId, 'stage' => $stage, 'after_review' => $job->lateClaimStillAccepted()]);
            }
            return ['expires' => $expires];
        });
        if (isset($outcome['refuse'])) {
            throw new AgentRefused(409, 'claim_lost', 'This claim is no longer valid. Stop and do not run anything for this job.');
        }
        return ['claim_expires_at' => $outcome['expires']->format('Y-m-d\TH:i:s\Z')];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{accepted: bool, repeat: bool, job: Job}
     */
    public function report(AgentToken $agent, int $jobId, array $body): array
    {
        $allowed = ['claim_token', 'trace_id', 'result_code', 'failed_step', 'site_url'];
        if (array_diff(array_keys($body), $allowed) !== []) {
            throw new AgentRefused(422, 'result_invalid', 'Unknown field in the result.');
        }
        foreach ($allowed as $field) {
            if (!is_string($body[$field] ?? '')) {
                throw new AgentRefused(422, 'result_invalid', $field . ' must be a string.');
            }
        }
        $claimToken = (string) ($body['claim_token'] ?? '');
        $traceId = (string) ($body['trace_id'] ?? '');
        $code = (string) ($body['result_code'] ?? '');
        $step = (string) ($body['failed_step'] ?? '');
        $siteUrl = (string) ($body['site_url'] ?? '');
        $peek = $this->jobs->find($jobId);
        if ($peek === null || !$agent->serves($peek->serverCode)) {
            throw new AgentRefused(404, 'job_not_found', 'No such job.');
        }
        if (!in_array($code, $peek->type->resultCodes(), true) || !preg_match('/^[a-z_]{0,32}$/D', $step)) {
            throw new AgentRefused(422, 'result_invalid', 'Unknown result_code or failed_step.');
        }
        $slug = (string) ($peek->payload['slug'] ?? '');
        $needsUrl = $peek->type === JobType::Create && $code === 'ok';
        if ($needsUrl || $siteUrl !== '') {
            $normal = JobPayload::normaliseSiteUrl($siteUrl, $slug, $agent->baseDomain);
            if ($normal === null) {
                throw new AgentRefused(422, 'result_invalid', 'site_url must be the https address of this company\'s site (no path, query or fragment).');
            }
            $siteUrl = $normal;
        }
        $hash = JobPayload::resultHash($code, $step, $siteUrl);
        $outcome = $this->transaction->run(function () use ($agent, $peek, $claimToken, $traceId, $code, $step, $siteUrl, $hash): array {
            $company = $this->companies->lockForProvisioning($peek->companyId);
            $job = $this->locked($peek->id);
            if (!$this->owns($agent, $job, $claimToken, $traceId)) {
                return ['refuse' => [409, 'claim_lost', 'This claim is no longer valid.']];
            }
            if ($job->resultHash !== '' && !$job->lateClaimStillAccepted()) {
                return hash_equals($job->resultHash, $hash)
                    ? ['repeat' => $job]
                    : ['refuse' => [409, 'result_conflict', 'A different result was already recorded for this job.']];
            }
            if (!($job->status === JobStatus::Claimed || $job->status === JobStatus::Running || $job->lateClaimStillAccepted())) {
                return ['refuse' => [409, 'claim_lost', 'This job was closed in HQ.']];
            }
            $now = $this->clock->now();
            $status = ResultCode::jobStatus($job->type, $code);
            $reviewReason = $status === JobStatus::NeedsReview ? $code : '';
            $move = ResultCode::companyMove($job->type, $code);
            if ($move !== '' && $company->status !== CompanyStatus::Provisioning) {
                // Ahmed changed the company while the site was being made: leave it, and let him look.
                $status = JobStatus::NeedsReview;
                $reviewReason = 'company_changed';
                $move = '';
            }
            $this->jobs->update($job->id, [
                'status' => $status->value, 'open_slot' => null, 'result_code' => $code, 'failed_step' => $step, 'site_url' => $siteUrl,
                'result_hash' => $hash, 'result_at' => Dates::toDb($now), 'finished_at' => $status->isFinal() ? Dates::toDb($now) : null,
                'review_reason' => $reviewReason, 'stage' => 'done',
            ], $now);
            if ($job->type === JobType::ResendInvite && $code === 'ok') {
                $this->companies->markInviteSent($company, $job->id);
            }
            if ($move === 'live') {
                $this->companies->moveForProvisioning($company, CompanyStatus::Live, $siteUrl, $job->id, 'site made by the agent');
            } elseif ($move === 'failed') {
                $this->companies->moveForProvisioning($company, CompanyStatus::Failed, '', $job->id, 'site not made: ' . $code);
            }
            $this->audit->record('provisioning_job.finished', 'provisioning_job', $job->id, [
                'company_id' => $job->companyId, 'type' => $job->type->value, 'result_code' => $code, 'failed_step' => $step, 'site_url' => $siteUrl,
                'trace_id' => $job->traceId, 'status' => $status->value,
            ]);
            return ['done' => $this->locked($job->id)];
        });
        if (isset($outcome['refuse'])) {
            [$status, $refusal, $message] = $outcome['refuse'];
            throw new AgentRefused($status, $refusal, $message);
        }
        return isset($outcome['repeat'])
            ? ['accepted' => true, 'repeat' => true, 'job' => $outcome['repeat']]
            : ['accepted' => true, 'repeat' => false, 'job' => $outcome['done']];
    }

    /**
     * Claims that ran out. Not started: back to the queue (the key given out stops working), or to review after too
     * many tries. Started: to review, because a site may be half made.
     */
    public function sweepExpired(int $limit): int
    {
        $count = 0;
        foreach ($this->jobs->expiredClaims($this->clock->now(), $limit) as $id) {
            $peek = $this->jobs->find($id);
            if ($peek === null) {
                continue;
            }
            $count += $this->transaction->run(function () use ($peek): int {
                $this->companies->lockForProvisioning($peek->companyId);
                $job = $this->locked($peek->id);
                $now = $this->clock->now();
                if (!in_array($job->status, [JobStatus::Claimed, JobStatus::Running], true) || $job->claimExpiresAt === null || $job->claimExpiresAt >= $now) {
                    return 0;
                }
                if ($job->started()) {
                    $this->jobs->update($job->id, ['status' => JobStatus::NeedsReview->value, 'open_slot' => null, 'review_reason' => 'claim_expired'], $now);
                    $this->audit->record('provisioning_job.claim_expired', 'provisioning_job', $job->id, ['trace_id' => $job->traceId, 'started' => true, 'stage' => $job->stage]);
                    return 1;
                }
                $fields = ['agent_id' => null, 'claim_token_hash' => null, 'claim_request_id' => null, 'claimed_at' => null, 'claim_expires_at' => null, 'stage' => ''];
                if ($job->licencePrefix !== '' && $this->licences->revokeDelivered($job->companyId, $job->licencePrefix, $job->id)) {
                    $fields['licence_revoked_at'] = Dates::toDb($now);
                }
                if ($job->attempts >= $this->settings->maxAttempts()) {
                    $fields += ['status' => JobStatus::NeedsReview->value, 'open_slot' => null, 'review_reason' => 'claim_retries'];
                } else {
                    $fields += ['status' => JobStatus::Queued->value];
                }
                $this->jobs->update($job->id, $fields, $now);
                $this->audit->record('provisioning_job.claim_expired', 'provisioning_job', $job->id, ['trace_id' => $job->traceId, 'started' => false, 'attempts' => $job->attempts, 'to' => $fields['status']]);
                return 1;
            });
        }
        return $count;
    }

    private function owns(AgentToken $agent, Job $job, string $claimToken, string $traceId): bool
    {
        return $job->agentId === $agent->id && $job->claimTokenHash !== '' && $claimToken !== ''
            && hash_equals($job->claimTokenHash, hash('sha256', $claimToken)) && hash_equals($job->traceId, $traceId);
    }

    private function locked(int $jobId): Job
    {
        $job = $this->jobs->find($jobId, true);
        if ($job === null) {
            throw new AgentRefused(404, 'job_not_found', 'No such job.');
        }
        return $job;
    }

    private function token(int $bytes): string
    {
        return rtrim(strtr(base64_encode($this->random->bytes($bytes)), '+/', '-_'), '=');
    }
}
