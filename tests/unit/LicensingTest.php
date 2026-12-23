<?php

namespace WfoHq\Tests;

use PHPUnit\Framework\TestCase;
use WfoHq\Licensing\Domain\Base64Url;
use WfoHq\Licensing\Domain\CheckRequest;
use WfoHq\Licensing\Domain\LicenceKey;
use WfoHq\Licensing\Domain\LicenceLifetime;
use WfoHq\Licensing\Domain\LicencePayload;
use WfoHq\Licensing\Domain\Mode;
use WfoHq\Licensing\Domain\ModePolicy;
use WfoHq\Licensing\Domain\SigningKey;
use WfoHq\Licensing\Domain\SiteHost;
use WfoHq\Licensing\Domain\Token;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Subscriptions\Domain\BillingCycle;
use WfoHq\Subscriptions\Domain\Subscription;
use WfoHq\Subscriptions\Domain\SubscriptionStatus;

final class LicensingTest extends TestCase
{
    public function testBase64UrlRoundTripsAndIsStrict(): void
    {
        foreach (['', "\0", 'ab', 'abc', random_bytes(16), random_bytes(32), random_bytes(64)] as $bytes) {
            $this->assertSame($bytes, Base64Url::decode(Base64Url::encode($bytes)));
        }
        $this->assertNull(Base64Url::decode('ab+c'), 'standard alphabet refused');
        $this->assertNull(Base64Url::decode('abc='), 'padding refused');
        $this->assertNull(Base64Url::decode('abcde'), 'impossible length refused');
        // 16 bytes → 22 characters; the last character carries 2 unused bits. A changed unused bit must not decode.
        $text = Base64Url::encode(str_repeat("\xAB", 16));
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
        $last = strpos($alphabet, $text[21]);
        $sibling = $text;
        $sibling[21] = $alphabet[$last ^ 1];
        $this->assertNull(Base64Url::decode($sibling), 'a different last character (same bytes in a lax decoder) is refused');
    }

    public function testLicenceLifetimeIsShortOnlyOnAStagingHq(): void
    {
        $week = 7 * 86400;
        $this->assertSame($week, LicenceLifetime::seconds(null, 'staging'), 'no constant: 7 days');
        $this->assertSame(600, LicenceLifetime::seconds(10, 'staging'));
        $this->assertSame(10, LicenceLifetime::shortMinutes(10, 'staging'));
        foreach (['production', 'development', 'local', ''] as $env) {
            $this->assertSame($week, LicenceLifetime::seconds(10, $env), 'ignored outside staging: ' . $env);
        }
        foreach ([4, 1441, 0, -5, '10', 10.0, true, [10]] as $bad) {
            $this->assertSame($week, LicenceLifetime::seconds($bad, 'staging'), 'only a whole number 5 to 1440: ' . var_export($bad, true));
            $this->assertNull(LicenceLifetime::shortMinutes($bad, 'staging'));
        }
        $this->assertSame(300, LicenceLifetime::seconds(5, 'staging'));
        $this->assertSame(86400, LicenceLifetime::seconds(1440, 'staging'));
    }

    public function testLicenceKey(): void
    {
        $key = LicenceKey::fromBytes(str_repeat("\x01", 32));
        $this->assertSame(43, strlen($key->plain()));
        $this->assertSame(substr($key->plain(), 0, 8), $key->prefix());
        $this->assertSame(hash('sha256', str_repeat("\x01", 32)), $key->hash());
        $this->assertSame($key->hash(), LicenceKey::parseBearer('Bearer ' . $key->plain())?->hash());
        foreach (['bearer ' . $key->plain(), 'Bearer  ' . $key->plain(), 'Bearer ' . substr($key->plain(), 1), 'Bearer ' . $key->plain() . "\n", 'Basic abc', ''] as $bad) {
            $this->assertNull(LicenceKey::parseBearer($bad), var_export($bad, true));
        }
        $noncanonical = $key->plain();
        $noncanonical[42] = $noncanonical[42] === 'E' ? 'F' : 'E';
        $this->assertNull(LicenceKey::parseBearer('Bearer ' . $noncanonical), 'a key with changed unused bits is refused');
        $this->expectException(\InvalidArgumentException::class);
        LicenceKey::fromBytes('short');
    }

    public function testSiteHost(): void
    {
        $this->assertSame('acme.example.com', SiteHost::normalize('ACME.example.com.'));
        $this->assertSame('acme.example.com', SiteHost::fromUrl('https://acme.example.com/wp'));
        $this->assertNull(SiteHost::fromUrl('http://acme.example.com'));
        $this->assertNull(SiteHost::normalize('acme.example.com:443'));
        $this->assertNull(SiteHost::normalize('-bad.example.com'));
        $this->assertNull(SiteHost::normalize(''));
    }

    /** @return array<string, mixed> */
    private static function body(): array
    {
        return ['site' => 'acme.example.com', 'nonce' => Base64Url::encode(str_repeat('n', 16)), 'plugin_version' => '3.31.196', 'employees' => 12, 'daily_workers' => 0, 'mode_applied' => 'none', 'wp' => '6.9', 'php' => '8.3.6'];
    }

    public function testCheckRequestAcceptsAGoodBody(): void
    {
        $request = CheckRequest::fromArray(self::body());
        $this->assertSame(['acme.example.com', '3.31.196', 12, 0, 'none'], [$request->site, $request->pluginVersion, $request->employees, $request->dailyWorkers, $request->modeApplied]);
        $without = self::body();
        unset($without['wp'], $without['php']);
        $this->assertSame('none', CheckRequest::fromArray($without)->modeApplied, 'wp and php are optional');
    }

    /** @return array<string, array{string, mixed}> */
    public static function badFields(): array
    {
        return [
            'site missing'        => ['site', null],
            'site with a port'    => ['site', 'acme.example.com:8080'],
            'nonce short'         => ['nonce', 'abc'],
            'nonce not canonical' => ['nonce', str_repeat('A', 21) . 'B'],
            'version'             => ['plugin_version', 'latest'],
            'employees string'    => ['employees', '12'],
            'employees negative'  => ['employees', -1],
            'employees too many'  => ['employees', 1000001],
            'daily float'         => ['daily_workers', 1.5],
            'mode'                => ['mode_applied', 'god'],
            'wp'                  => ['wp', '<script>'],
            'php array'           => ['php', ['8']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badFields')]
    public function testCheckRequestRefusesABadField(string $field, mixed $value): void
    {
        $body = self::body();
        if ($value === null) {
            unset($body[$field]);
        } else {
            $body[$field] = $value;
        }
        try {
            CheckRequest::fromArray($body);
            $this->fail('accepted ' . $field);
        } catch (DomainError $e) {
            $this->assertSame('licence.request_invalid', $e->errorCode);
            $this->assertStringContainsString($field, $e->getMessage());
        }
    }

    private static function sub(SubscriptionStatus $status, ?string $periodEnd = null, ?string $trialEnds = null): Subscription
    {
        $utc = new \DateTimeZone('UTC');
        $d = static fn (?string $v): ?\DateTimeImmutable => $v === null ? null : new \DateTimeImmutable($v, $utc);
        return new Subscription(1, 1, 1, $status, BillingCycle::Monthly, $d($periodEnd === null ? null : '2026-12-01'), $d($periodEnd), null, $d($trialEnds), false);
    }

    public function testModePolicyTable(): void
    {
        $policy = new ModePolicy(7, 30);
        $now = new \DateTimeImmutable('2027-01-10 00:00:00', new \DateTimeZone('UTC'));
        $show = static fn ($s): string => $s->mode->value . '>' . ($s->nextMode?->value ?? '-') . '@' . ($s->nextAt?->format('Y-m-d') ?? '-') . ($s->stale ? '!' : '');

        $this->assertSame('blocked>-@-', $show($policy->decide(false, null, $now)), 'no live subscription');
        $this->assertSame('blocked>-@-', $show($policy->decide(true, self::sub(SubscriptionStatus::Active, '2027-02-01'), $now)), 'archived company');
        $this->assertSame('setup>-@-', $show($policy->decide(false, self::sub(SubscriptionStatus::PendingSetup), $now)));
        $this->assertSame('full>limited@2027-01-20', $show($policy->decide(false, self::sub(SubscriptionStatus::Trial, null, '2027-01-20'), $now)), 'trial ends → limited, no grace');
        $this->assertSame('full>limited@2027-02-08', $show($policy->decide(false, self::sub(SubscriptionStatus::Active, '2027-02-01'), $now)), 'active: period end + 7');
        $this->assertSame('full>limited@2027-01-12', $show($policy->decide(false, self::sub(SubscriptionStatus::PastDue, '2027-01-05'), $now)), 'past due inside grace');
        $this->assertSame('limited>blocked@2027-02-04', $show($policy->decide(false, self::sub(SubscriptionStatus::Limited, '2027-01-05'), $now)), 'limited: period end + 30');
        $this->assertSame('blocked>-@-', $show($policy->decide(false, self::sub(SubscriptionStatus::Suspended, '2027-01-05'), $now)));
        $this->assertSame('blocked>-@-', $show($policy->decide(false, self::sub(SubscriptionStatus::Cancelled, '2027-01-05'), $now)));
        // Statuses move by hand until billing: a passed or missing date announces no next step.
        $this->assertSame('full>-@-!', $show($policy->decide(false, self::sub(SubscriptionStatus::PastDue, '2026-12-01'), $now)), 'grace already over');
        $this->assertSame('full>-@-!', $show($policy->decide(false, self::sub(SubscriptionStatus::Trial), $now)), 'trial without an end');
        $this->assertSame('full>-@-!', $show($policy->decide(false, self::sub(SubscriptionStatus::Active, '2027-01-03'), $now->modify('+7 days'))), 'exactly at next_at');
    }

    private static function payload(int $iat = 1798761600, string $site = 'acme.example.com', string $nonce = 'bm5ubm5ubm5ubm5ubm5ubg'): LicencePayload
    {
        return new LicencePayload('2026a', 'acme', $site, $nonce, Mode::Full, 'active', Mode::Limited, 1801526400, 'basic', 1, ['max_employees' => 25, 'max_daily_workers' => 10], ['breaks' => true, 'whatsapp' => false], '2027-01-31', $iat, $iat + 7 * 86400);
    }

    public function testPayloadJsonIsFixed(): void
    {
        $this->assertSame(
            '{"v":1,"kid":"2026a","sub":"acme","site":"acme.example.com","nonce":"bm5ubm5ubm5ubm5ubm5ubg","mode":"full","status":"active","next_mode":"limited","next_at":1801526400,'
            . '"plan":"basic","plan_version":1,"limits":{"max_employees":25,"max_daily_workers":10},"features":{"breaks":true,"whatsapp":false},"period_end":"2027-01-31","iat":1798761600,"exp":1799366400}',
            self::payload()->toJson()
        );
        $empty = new LicencePayload('k', 's', 'h', 'n', Mode::Blocked, 'none', null, null, null, null, [], [], null, 1, 2);
        $this->assertStringContainsString('"next_mode":null,"next_at":null,"plan":null,"plan_version":null,"limits":{},"features":{},"period_end":null', $empty->toJson());
    }

    /** @return array{string, array<string, string>} */
    private static function signed(LicencePayload $payload, string $secret): array
    {
        $encoded = Token::encodedPayload($payload->toJson());
        return [Token::join($encoded, sodium_crypto_sign_detached(Token::message($encoded), $secret)), []];
    }

    public function testTokenVerifies(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $keys = ['2026a' => sodium_crypto_sign_publickey($pair)];
        [$token] = self::signed(self::payload(), sodium_crypto_sign_secretkey($pair));
        $now = 1798761600 + 60;
        $ok = Token::verify($token, $keys, 'acme.example.com', 'bm5ubm5ubm5ubm5ubm5ubg', $now);
        $this->assertTrue($ok['ok'], $ok['reason']);
        $this->assertSame('full', $ok['payload']['mode']);

        $this->assertSame('site_mismatch', Token::verify($token, $keys, 'evil.example.com', 'bm5ubm5ubm5ubm5ubm5ubg', $now)['reason']);
        $this->assertSame('nonce_mismatch', Token::verify($token, $keys, 'acme.example.com', 'AAAAAAAAAAAAAAAAAAAAAA', $now)['reason']);
        $this->assertSame('expired', Token::verify($token, $keys, 'acme.example.com', 'bm5ubm5ubm5ubm5ubm5ubg', 1798761600 + 7 * 86400)['reason']);
        $this->assertTrue(Token::verify($token, $keys, 'acme.example.com', 'bm5ubm5ubm5ubm5ubm5ubg', 1798761600 - 600)['ok'], 'a site clock 10 minutes behind still accepts');
        $this->assertSame('iat_future', Token::verify($token, $keys, 'acme.example.com', 'bm5ubm5ubm5ubm5ubm5ubg', 1798761600 - 601)['reason']);
        $this->assertSame('unknown_kid', Token::verify($token, ['2025a' => $keys['2026a']], 'acme.example.com', 'bm5ubm5ubm5ubm5ubm5ubg', $now)['reason']);
        $other = sodium_crypto_sign_keypair();
        $this->assertSame('bad_signature', Token::verify($token, ['2026a' => sodium_crypto_sign_publickey($other)], 'acme.example.com', 'bm5ubm5ubm5ubm5ubm5ubg', $now)['reason']);
        foreach (['', 'abc', $token . '.x', str_replace('.', '', $token)] as $bad) {
            $this->assertSame('malformed', Token::verify($bad, $keys, 'acme.example.com', 'x', $now)['reason']);
        }
        // Without the context prefix the signature does not verify (no cross-protocol reuse).
        [$payloadPart] = explode('.', $token);
        $bare = $payloadPart . '.' . Base64Url::encode(sodium_crypto_sign_detached($payloadPart, sodium_crypto_sign_secretkey($pair)));
        $this->assertSame('bad_signature', Token::verify($bare, $keys, 'acme.example.com', 'bm5ubm5ubm5ubm5ubm5ubg', $now)['reason']);
    }

    public function testEveryChangedCharacterIsRefused(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $keys = ['2026a' => sodium_crypto_sign_publickey($pair)];
        [$token] = self::signed(self::payload(), sodium_crypto_sign_secretkey($pair));
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
        for ($i = 0, $n = strlen($token); $i < $n; $i++) {
            if ($token[$i] === '.') {
                continue;
            }
            $changed = $token;
            $changed[$i] = $alphabet[(strpos($alphabet, $token[$i]) + 1) % 64];
            $this->assertFalse(Token::verify($changed, $keys, 'acme.example.com', 'bm5ubm5ubm5ubm5ubm5ubg', 1798761660)['ok'], 'position ' . $i);
        }
    }

    public function testSigningKeyChecks(): void
    {
        $this->assertSame('2026a', SigningKey::checkKid('2026a'));
        $this->assertSame(16, strlen(SigningKey::fingerprintOf(Base64Url::encode(str_repeat('k', 32)))));
        foreach (['', '2026A', 'a-b', str_repeat('a', 17)] as $bad) {
            try {
                SigningKey::checkKid($bad);
                $this->fail('accepted kid ' . $bad);
            } catch (DomainError $e) {
                $this->assertSame('signing_key.kid_invalid', $e->errorCode);
            }
        }
        $this->expectException(DomainError::class);
        SigningKey::checkPublicKey('short');
    }
}
