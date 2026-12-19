<?php

namespace WfoHq\Tests;

use PHPUnit\Framework\TestCase;
use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Audit\AuditStore;
use WfoHq\Platform\Audit\RequestContext;
use WfoHq\Platform\Clock\FrozenClock;

final class AuditTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $rows = [];

    private function audit(int $actor = 7, ?string $ip = '203.0.113.9'): Audit
    {
        $store = new class ($this->rows) implements AuditStore {
            /** @param list<array<string, mixed>> $rows */
            public function __construct(private array &$rows)
            {
            }

            public function insert(array $row): int
            {
                $this->rows[] = $row;
                return count($this->rows);
            }
        };
        $context = new class ($actor, $ip) implements RequestContext {
            public function __construct(private int $actor, private ?string $ip)
            {
            }

            public function actorUserId(): int
            {
                return $this->actor;
            }

            public function ip(): ?string
            {
                return $this->ip;
            }
        };
        return new Audit($store, new FrozenClock('2027-03-04 05:06:07'), $context);
    }

    public function testWritesOneRowWithActorIpAndUtcTime(): void
    {
        $id = $this->audit()->record('company.suspended', 'company', 12, ['reason' => 'unpaid']);
        $this->assertSame(1, $id);
        $this->assertSame([
            'actor_user_id' => 7,
            'action'        => 'company.suspended',
            'object_type'   => 'company',
            'object_id'     => '12',
            'details'       => '{"reason":"unpaid"}',
            'ip'            => '203.0.113.9',
            'at'            => '2027-03-04 05:06:07',
        ], $this->rows[0]);
    }

    public function testSystemActorAndNoDetails(): void
    {
        $this->audit(0, null)->record('schema.migrated', 'schema', 1);
        $this->assertSame(0, $this->rows[0]['actor_user_id']);
        $this->assertNull($this->rows[0]['ip']);
        $this->assertNull($this->rows[0]['details']);
    }

    public function testRedactsSecretsAtAnyDepth(): void
    {
        $this->audit()->record('licence.rotated', 'licence', 'abc', [
            'licence_key' => 'k', 'nested' => ['agent_token' => 't', 'note' => 'ok'], 'Password' => 'p', 'signature' => 's',
        ]);
        $this->assertSame(
            '{"licence_key":"[redacted]","nested":{"agent_token":"[redacted]","note":"ok"},"Password":"[redacted]","signature":"[redacted]"}',
            $this->rows[0]['details']
        );
    }

    public function testRedactsSecretsInsideObjects(): void
    {
        $this->audit()->record('licence.rotated', 'licence', 1, [
            'licence' => (object) ['private_key' => 'S1', 'kid' => 'k1'],
            'req'     => new \ArrayObject(['api_token' => 'S2']),
        ]);
        $details = (string) $this->rows[0]['details'];
        $this->assertStringNotContainsString('S1', $details);
        $this->assertStringNotContainsString('S2', $details);
        $this->assertStringContainsString('"kid":"k1"', $details);
    }

    public function testKeepsArabicAndSurvivesBadUtf8(): void
    {
        $this->audit()->record('company.created', 'company', 1, ['name' => 'شركة النور', 'raw' => "\xB1\x31"]);
        $details = json_decode((string) $this->rows[0]['details'], true);
        $this->assertSame('شركة النور', $details['name']);
        $this->assertStringContainsString('1', $details['raw']);
    }

    public function testTruncatesHugeDetails(): void
    {
        $this->audit()->record('import.done', 'import', 1, ['a' => 'small', 'b' => str_repeat('x', 70000), 'c' => 'after']);
        $details = (string) $this->rows[0]['details'];
        $this->assertLessThanOrEqual(65535, strlen($details));
        $this->assertSame(['_truncated' => true, 'a' => 'small'], json_decode($details, true));
    }

    /** @return list<array{string, string, string}> */
    public static function badInput(): array
    {
        return [
            ['suspended', 'company', '1'],
            ['Company.Suspended', 'company', '1'],
            ['company.suspended', 'Company', '1'],
            ['company.suspended', 'company', str_repeat('9', 65)],
            ['company.' . str_repeat('x', 60), 'company', '1'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badInput')]
    public function testRefusesBadInput(string $action, string $type, string $id): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->audit()->record($action, $type, $id);
    }
}
