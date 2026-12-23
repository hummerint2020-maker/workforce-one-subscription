<?php

namespace WfoHq\Licensing\Application;

use WfoHq\Companies\Application\CompanyService;
use WfoHq\Licensing\Domain\CheckRequest;
use WfoHq\Licensing\Domain\Checkin;
use WfoHq\Licensing\Domain\Licence;
use WfoHq\Licensing\Domain\LicenceKey;
use WfoHq\Licensing\Domain\LicenceLifetime;
use WfoHq\Licensing\Domain\LicencePayload;
use WfoHq\Licensing\Domain\SiteHost;
use WfoHq\Licensing\Domain\Token;
use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Transaction;
use WfoHq\Platform\Errors\DomainError;

/**
 * One licence check, after the endpoint's own guards (https, rate limits, body size, key format).
 * Successful checks are kept in checkins, never in audit_log; only a first site binding is audited.
 */
final class CheckService
{
    /** The normal lifetime; a staging HQ may ask for minutes (LicenceLifetime). */
    public const TOKEN_DAYS = 7;

    public function __construct(
        private readonly LicenceRepository $licences,
        private readonly CompanyService $companies,
        private readonly LicenceStates $states,
        private readonly Signer $signer,
        private readonly Transaction $transaction,
        private readonly Audit $audit,
        private readonly Clock $clock,
        private readonly int $tokenSeconds = LicenceLifetime::DEFAULT_SECONDS,
    ) {
    }

    /** True when this key belongs to an active licence (the endpoint uses it to tell failures apart). */
    public function isActive(LicenceKey $key): bool
    {
        return $this->licences->activeByHash($key->hash()) !== null;
    }

    /**
     * @param array<array-key, mixed> $body the decoded JSON body
     * @throws CheckRefused|SigningUnavailable
     */
    public function check(LicenceKey $key, array $body, string $ip): CheckResult
    {
        $licence = $this->licences->activeByHash($key->hash());
        if ($licence === null) {
            throw new CheckRefused('unauthorized', 401, 'Unauthorized.');
        }
        try {
            $request = CheckRequest::fromArray($body);
        } catch (DomainError $e) {
            throw new CheckRefused('request_invalid', 400, $e->getMessage());
        }
        $company = $this->companies->get($licence->companyId);
        if ($company === null) {
            throw new CheckRefused('unauthorized', 401, 'Unauthorized.');
        }
        $now = $this->clock->now();
        $kid = $this->signer->kid(); // before anything is written: no signer, no record
        $bound = $licence->siteHost !== '' ? $licence->siteHost : (SiteHost::fromUrl($company->siteUrl) ?? '');
        if ($bound !== '' && $bound !== $request->site) {
            // Written on its own (not in a transaction that the refusal would roll back): the panel shows the last refused host.
            $this->licences->noteRefusedSite($licence->id, $request->site, $now);
            throw new CheckRefused('site_mismatch', 403, 'This licence key belongs to another site.');
        }

        return $this->transaction->run(function () use ($licence, $key, $company, $request, $ip, $now, $kid): CheckResult {
            // Locked and read again: a rotate or revoke that committed since the lookup wins, and waits for no token.
            if (!$this->licences->lockActive($licence->id, $key->hash())) {
                throw new CheckRefused('unauthorized', 401, 'Unauthorized.');
            }
            $site = $this->bindOrCompare($licence, SiteHost::fromUrl($company->siteUrl), $request->site, $now);
            $resolved = $this->states->forCompany($company, $now);
            $state = $resolved['state'];
            $subscription = $resolved['subscription'];
            $payload = new LicencePayload(
                $kid,
                $company->slug,
                $site,
                $request->nonce,
                $state->mode,
                $state->status ?? $subscription?->status->value ?? 'none',
                $state->nextMode,
                $state->nextAt?->getTimestamp(),
                $resolved['plan'],
                $resolved['plan_version'],
                $resolved['limits'],
                $resolved['features'],
                $subscription?->periodEnd?->setTimezone(new \DateTimeZone('Africa/Cairo'))->format('Y-m-d'),
                $now->getTimestamp(),
                $now->getTimestamp() + $this->tokenSeconds
            );
            $encoded = Token::encodedPayload($payload->toJson());
            $token = Token::join($encoded, $this->signer->sign(Token::message($encoded)));
            $this->licences->recordCheck($licence->id, new Checkin(
                $now,
                $ip,
                $request->pluginVersion,
                $request->employees,
                $request->dailyWorkers,
                $request->modeApplied,
                $state->mode->value
            ));
            return new CheckResult($token, $payload, $licence->companyId);
        });
    }

    /** The host the licence is bound to after this check; refuses a different host. */
    private function bindOrCompare(Licence $licence, ?string $companyHost, string $caller, \DateTimeImmutable $now): string
    {
        $expected = $licence->siteHost !== '' ? $licence->siteHost : ($companyHost ?? '');
        if ($expected === '') {
            if ($this->licences->bindSite($licence->id, $caller, $now)) {
                $this->audit->record('licence.site_bound', 'licence', $licence->id, ['company_id' => $licence->companyId, 'site' => $caller]);
                return $caller;
            }
            $expected = (string) $this->licences->forCompany($licence->companyId)?->siteHost; // another check bound it first
        }
        if ($caller !== $expected) {
            throw new CheckRefused('site_mismatch', 403, 'This licence key belongs to another site.');
        }
        return $expected;
    }
}
