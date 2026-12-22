<?php

namespace WfoHq\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Provisioning\Domain\AgentTokenKey;
use WfoHq\Provisioning\Domain\JobPayload;
use WfoHq\Provisioning\Domain\JobStatus;
use WfoHq\Provisioning\Domain\JobType;
use WfoHq\Provisioning\Domain\ResultCode;

final class ProvisioningTest extends TestCase
{
    public function testAgentTokenKey(): void
    {
        $key = AgentTokenKey::fromBytes(str_repeat("\x01", 32));
        self::assertMatchesRegularExpression('/^wfoa_[A-Za-z0-9_-]{43}$/', $key->plain());
        self::assertSame(13, strlen($key->prefix()));
        self::assertSame($key->hash(), AgentTokenKey::parseBearer('Bearer ' . $key->plain())?->hash());
        foreach (['', 'Bearer x', 'Bearer ' . substr($key->plain(), 5), 'bearer ' . $key->plain(), 'Bearer ' . $key->plain() . "\n"] as $bad) {
            self::assertNull(AgentTokenKey::parseBearer($bad), var_export($bad, true));
        }
    }

    public function testPayloadRefusesWhatTheAgentWouldRefuse(): void
    {
        self::assertSame(['slug' => 'acme', 'name' => 'شركة أكمي', 'admin_email' => 'a@acme.example', 'plan_code' => 'basic'], JobPayload::forCreate('acme', 'شركة أكمي', 'a@acme.example', 'basic'));
        $cases = [
            ['Acme', 'A', 'a@b.co', 'basic', 'provisioning.slug_invalid'],
            ['acme-', 'A', 'a@b.co', 'basic', 'provisioning.slug_invalid'],
            ['acme', "A\nApp: https://evil", 'a@b.co', 'basic', 'provisioning.name_invalid'],
            ['acme', "A\u{202E}B", 'a@b.co', 'basic', 'provisioning.name_invalid'],
            ['acme', '--name', 'a@b.co', 'basic', 'provisioning.name_invalid'],
            ['acme', str_repeat('x', 101), 'a@b.co', 'basic', 'provisioning.name_invalid'],
            ['acme', 'A', 'not-an-email', 'basic', 'provisioning.email_invalid'],
            ['acme', 'A', 'a@b.co', 'Basic Plan', 'provisioning.plan_invalid'],
        ];
        foreach ($cases as [$slug, $name, $email, $plan, $code]) {
            try {
                JobPayload::forCreate($slug, $name, $email, $plan);
                self::fail('accepted ' . $name);
            } catch (DomainError $e) {
                self::assertSame($code, $e->errorCode);
            }
        }
    }

    public function testSiteUrlRule(): void
    {
        self::assertTrue(JobPayload::siteUrlFits('https://acme.wfo.example.com/app/', 'acme', 'wfo.example.com'));
        self::assertTrue(JobPayload::siteUrlFits('https://acme.anything.example', 'acme', ''));
        self::assertFalse(JobPayload::siteUrlFits('http://acme.wfo.example.com', 'acme', 'wfo.example.com'));
        self::assertFalse(JobPayload::siteUrlFits('https://evil.example.com', 'acme', 'wfo.example.com'));
        self::assertFalse(JobPayload::siteUrlFits('https://acme.wfo.example.com.evil.tld', 'acme', 'wfo.example.com'));
        self::assertFalse(JobPayload::siteUrlFits('https://user@acme.wfo.example.com', 'acme', 'wfo.example.com'));
        self::assertFalse(JobPayload::siteUrlFits('https://acme.wfo.example.com:8443', 'acme', 'wfo.example.com'));
        self::assertFalse(JobPayload::siteUrlFits('https://acmex.example', 'acme', ''));
        self::assertSame('https://acme.wfo.example.com', JobPayload::normaliseSiteUrl('https://ACME.wfo.example.com/', 'acme', 'wfo.example.com'));
        self::assertNull(JobPayload::normaliseSiteUrl('https://acme.wfo.example.com/app/', 'acme', 'wfo.example.com'));
        self::assertNull(JobPayload::normaliseSiteUrl('https://acme.wfo.example.com/?x=1', 'acme', 'wfo.example.com'));
        self::assertNull(JobPayload::normaliseSiteUrl('https://acme.wfo.example.com/#f', 'acme', 'wfo.example.com'));
    }

    public function testResultsAndTypes(): void
    {
        self::assertSame(JobStatus::Succeeded, ResultCode::jobStatus(JobType::Create, 'ok'));
        self::assertSame(JobStatus::Failed, ResultCode::jobStatus(JobType::Create, 'invalid_payload'));
        foreach (['site_exists', 'script_failed', 'checks_failed', 'interrupted'] as $code) {
            self::assertSame(JobStatus::NeedsReview, ResultCode::jobStatus(JobType::Create, $code));
            self::assertSame('failed', ResultCode::companyMove(JobType::Create, $code));
        }
        self::assertSame('live', ResultCode::companyMove(JobType::Create, 'ok'));
        self::assertSame('', ResultCode::companyMove(JobType::ResendInvite, 'ok'));
        self::assertSame(JobStatus::Failed, ResultCode::jobStatus(JobType::ResendInvite, 'mail_failed'));
        self::assertSame('create:7', JobType::Create->slot(7));
        self::assertSame('invite:7', JobType::ResendInvite->slot(7));
        self::assertNotContains('site_exists', JobType::ResendInvite->resultCodes());
        self::assertTrue(JobStatus::Claimed->isOpen());
        self::assertFalse(JobStatus::NeedsReview->isOpen());
        self::assertNotSame(JobPayload::resultHash('ok', '', 'https://a.b'), JobPayload::resultHash('ok', '', 'https://a.c'));
    }

    /** The same plain-address rule as the agent and new_company.sh: nothing WP-CLI could read as an option. */
    public function testPlainEmailAndInvitePayload(): void
    {
        foreach (['a@b.co', 'ahmed.m+hq@sub.example.com', 'x_y%z@example.org'] as $ok) {
            self::assertTrue(JobPayload::plainEmail($ok), $ok);
        }
        foreach (['--exec=`id`|@x.co', '-x@example.com', 'a$(id)@example.com', "a'b@x.co", 'a@-b.co', 'a@b.c', 'a@b'] as $bad) {
            self::assertFalse(JobPayload::plainEmail($bad), $bad);
        }
        try {
            JobPayload::forCreate('acme', 'Acme', '--require=/tmp/x@x.co', 'basic');
            self::fail('an option-like email must be refused');
        } catch (DomainError $e) {
            self::assertSame('provisioning.email_invalid', $e->errorCode);
        }
        self::assertSame(['slug' => 'acme'], JobPayload::forInvite('acme'));
        $this->expectException(DomainError::class);
        JobPayload::forInvite('../etc');
    }
}
