<?php

namespace WfoHq\Licensing\Application;

use WfoHq\Companies\Application\CompanyService;
use WfoHq\Companies\Domain\Company;
use WfoHq\Companies\Domain\CompanyStatus;
use WfoHq\Licensing\Domain\Checkin;
use WfoHq\Licensing\Domain\Licence;
use WfoHq\Licensing\Domain\LicenceKey;
use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Transaction;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Security\Random;
use WfoHq\Platform\Support\Reason;

/**
 * Issuing, rotating and revoking a company's licence key. A new key is returned once, to be shown once:
 * only its hash is stored, and the audit log names its first 8 characters.
 */
final class LicenceService
{
    public function __construct(
        private readonly LicenceRepository $licences,
        private readonly CompanyService $companies,
        private readonly Transaction $transaction,
        private readonly Audit $audit,
        private readonly Clock $clock,
        private readonly Random $random,
    ) {
    }

    /** @return string the new key, in plain text (show it once) */
    public function issue(int $companyId, string $reason): string
    {
        $reason = Reason::check($reason);
        return $this->transaction->run(function () use ($companyId, $reason): string {
            $this->usableCompany($companyId);
            $existing = $this->licences->forCompany($companyId, true);
            if ($existing !== null && $existing->isActive()) {
                throw new DomainError('licence.exists', 'This company already has a licence key. If you just pressed the button twice, the key from the first press was not shown: make a new key.');
            }
            $key = $this->newKey();
            $now = $this->clock->now();
            if ($existing === null) {
                $id = $this->licences->insert($companyId, $key->hash(), $key->prefix(), $now);
            } else {
                $id = $existing->id;
                $this->licences->replaceKey($id, $key->hash(), $key->prefix(), $now);
            }
            $this->audit->record('licence.issued', 'licence', $id, [
                'company_id' => $companyId, 'prefix' => $key->prefix(), 'reissue' => $existing !== null, 'reason' => $reason,
            ]);
            return $key->plain();
        });
    }

    /** A new key in place of the old one; the old one stops working at once. @return string the new key */
    public function rotate(int $companyId, string $expectedPrefix, string $reason): string
    {
        $reason = Reason::check($reason);
        return $this->transaction->run(function () use ($companyId, $expectedPrefix, $reason): string {
            $this->usableCompany($companyId);
            $licence = $this->current($companyId, $expectedPrefix);
            $key = $this->newKey();
            $this->licences->replaceKey($licence->id, $key->hash(), $key->prefix(), $this->clock->now());
            $this->audit->record('licence.rotated', 'licence', $licence->id, [
                'company_id' => $companyId, 'old_prefix' => $licence->keyPrefix, 'new_prefix' => $key->prefix(), 'reason' => $reason,
            ]);
            return $key->plain();
        });
    }

    /** The key stops working; the site gets no signed answer and falls back on its own (this is not "blocked"). */
    public function revoke(int $companyId, string $expectedPrefix, string $reason): void
    {
        $reason = Reason::check($reason);
        $this->transaction->run(function () use ($companyId, $expectedPrefix, $reason): void {
            $licence = $this->current($companyId, $expectedPrefix);
            $this->licences->revoke($licence->id, $this->clock->now());
            $this->audit->record('licence.revoked', 'licence', $licence->id, [
                'company_id' => $companyId, 'prefix' => $licence->keyPrefix, 'reason' => $reason,
            ]);
        });
    }

    /**
     * For the agent (phase 7): a key for a company being set up, replacing any active one, inside the caller's
     * transaction (the job's claim). The key goes to the agent once.
     *
     * @return array{key: string, prefix: string}
     */
    public function issueForProvisioning(int $companyId, int $jobId): array
    {
        if (!$this->transaction->inTransaction()) {
            throw new \LogicException('issueForProvisioning() must run inside the claim\'s transaction.');
        }
        $this->usableCompany($companyId);
        $existing = $this->licences->forCompany($companyId, true);
        $key = $this->newKey();
        $now = $this->clock->now();
        if ($existing === null) {
            $id = $this->licences->insert($companyId, $key->hash(), $key->prefix(), $now);
            $this->audit->record('licence.issued', 'licence', $id, ['company_id' => $companyId, 'prefix' => $key->prefix(), 'via' => 'provisioning', 'job_id' => $jobId]);
        } else {
            $this->licences->replaceKey($existing->id, $key->hash(), $key->prefix(), $now);
            $this->audit->record($existing->isActive() ? 'licence.rotated' : 'licence.issued', 'licence', $existing->id, [
                'company_id' => $companyId, 'old_prefix' => $existing->keyPrefix, 'prefix' => $key->prefix(), 'via' => 'provisioning', 'job_id' => $jobId,
            ]);
        }
        return ['key' => $key->plain(), 'prefix' => $key->prefix()];
    }

    /** Revokes a key given to an agent whose claim ran out unused, only if it is still that key. */
    public function revokeDelivered(int $companyId, string $prefix, int $jobId): bool
    {
        if (!$this->transaction->inTransaction()) {
            throw new \LogicException('revokeDelivered() must run inside a transaction.');
        }
        $licence = $this->licences->forCompany($companyId, true);
        if ($licence === null || !$licence->isActive() || $prefix === '' || !hash_equals($licence->keyPrefix, $prefix)) {
            return false;
        }
        $this->licences->revoke($licence->id, $this->clock->now());
        $this->audit->record('licence.revoked', 'licence', $licence->id, ['company_id' => $companyId, 'prefix' => $prefix, 'via' => 'provisioning', 'job_id' => $jobId, 'reason' => 'the agent\'s claim ran out before it used the key']);
        return true;
    }

    /** Forgets the bound site host: the next check binds again (to the company's site address, or the caller's host). */
    public function resetSite(int $companyId, string $expectedPrefix, string $reason): void
    {
        $reason = Reason::check($reason);
        $this->transaction->run(function () use ($companyId, $expectedPrefix, $reason): void {
            $licence = $this->current($companyId, $expectedPrefix);
            $this->licences->resetSite($licence->id, $this->clock->now());
            $this->audit->record('licence.site_reset', 'licence', $licence->id, [
                'company_id' => $companyId, 'old_site' => $licence->siteHost, 'refused_site' => $licence->refusedHost, 'reason' => $reason,
            ]);
        });
    }

    public function forCompany(int $companyId): ?Licence
    {
        return $this->licences->forCompany($companyId);
    }

    /** @return list<Checkin> */
    public function recentCheckins(int $licenceId, int $limit = 20): array
    {
        return $this->licences->recentCheckins($licenceId, $limit);
    }

    private function usableCompany(int $companyId): Company
    {
        $company = $this->companies->get($companyId);
        if ($company === null) {
            throw new DomainError('company.not_found', 'That company does not exist.');
        }
        if ($company->status === CompanyStatus::Archived) {
            throw new DomainError('licence.company_archived', 'This company is archived: it gets no new licence key.');
        }
        return $company;
    }

    /** The active licence, locked, if it is still the one the screen showed (same key prefix). */
    private function current(int $companyId, string $expectedPrefix): Licence
    {
        $licence = $this->licences->forCompany($companyId, true);
        if ($licence === null || !$licence->isActive()) {
            throw new DomainError('licence.not_found', 'This company has no active licence key.');
        }
        if (!hash_equals($licence->keyPrefix, $expectedPrefix)) {
            throw new DomainError('licence.changed_meanwhile', 'The licence key changed since this page was opened (another tab, or the form was sent twice). Nothing was done. If the form was sent twice, the new key was not shown: make a new key again.');
        }
        return $licence;
    }

    private function newKey(): LicenceKey
    {
        return LicenceKey::fromBytes($this->random->bytes(LicenceKey::BYTES));
    }
}
