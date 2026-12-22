<?php

namespace WfoHq\Provisioning\Domain;

enum JobType: string
{
    case Create = 'create';
    case ResendInvite = 'resend_invite';

    public function slot(int $companyId): string
    {
        return ($this === self::Create ? 'create:' : 'invite:') . $companyId;
    }

    /** @return list<string> the result codes the agent may send for this type */
    public function resultCodes(): array
    {
        return $this === self::Create
            ? ['ok', 'invalid_payload', 'site_exists', 'script_failed', 'checks_failed', 'interrupted']
            : ['ok', 'invalid_payload', 'site_not_found', 'user_not_found', 'not_company_admin', 'mail_failed'];
    }
}
