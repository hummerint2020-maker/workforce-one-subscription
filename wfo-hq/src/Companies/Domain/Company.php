<?php

namespace WfoHq\Companies\Domain;

use WfoHq\Platform\Errors\DomainError;

final class Company
{
    public function __construct(
        public readonly int $id,
        public readonly string $slug,
        public readonly string $name,
        public readonly string $contactEmail,
        public readonly string $contactPhone,
        public readonly CompanyStatus $status,
        public readonly string $siteUrl,
        public readonly string $serverCode,
        public readonly string $adminInviteStatus,
        public readonly string $notes,
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }

    /** Checks a manual status change and returns the site URL to keep (live needs one). */
    public function assertCanMoveTo(CompanyStatus $to, string $siteUrl): string
    {
        if (!$this->status->canMoveTo($to)) {
            throw new DomainError('company.transition_not_allowed', sprintf('A company cannot move from %s to %s by hand.', $this->status->value, $to->value));
        }
        $siteUrl = trim($siteUrl) !== '' ? trim($siteUrl) : $this->siteUrl;
        if ($siteUrl !== '' && (!str_starts_with($siteUrl, 'https://') || filter_var($siteUrl, FILTER_VALIDATE_URL) === false || strlen($siteUrl) > 255)) {
            throw new DomainError('company.site_url_invalid', 'The site address must start with https://.');
        }
        if ($to === CompanyStatus::Live && $siteUrl === '') {
            throw new DomainError('company.live_needs_site_url', 'Write the site address before marking the company live.');
        }
        return $siteUrl;
    }
}
