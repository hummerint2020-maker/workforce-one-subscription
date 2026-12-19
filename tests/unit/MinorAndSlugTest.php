<?php

namespace WfoHq\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WfoHq\Companies\Domain\NewCompany;
use WfoHq\Companies\Domain\Slug;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Money\Minor;

final class MinorAndSlugTest extends TestCase
{
    public function testParsesPoundsToPiastres(): void
    {
        $this->assertSame(15050, Minor::parse('150.50'));
        $this->assertSame(15050, Minor::parse('150.5'));
        $this->assertSame(15000, Minor::parse(' 150 '));
        $this->assertSame(0, Minor::parse('0'));
        $this->assertSame(999999999 * 100 + 99, Minor::parse('999999999.99'));
    }

    /** @return list<array{string}> */
    public static function badMoney(): array
    {
        return [[''], ['-1'], ['1.234'], ['1,5'], ['abc'], ['1e3'], ['1234567890']];
    }

    #[DataProvider('badMoney')]
    public function testRefusesBadMoney(string $text): void
    {
        $this->expectException(DomainError::class);
        Minor::parse($text);
    }

    public function testFormats(): void
    {
        $this->assertSame('150.50', Minor::format(15050));
        $this->assertSame('0.05', Minor::format(5));
        $this->assertSame('-1.00', Minor::format(-100));
    }

    public function testSlugAcceptsUpTo28(): void
    {
        $this->assertSame('ab', Slug::check('ab'));
        $this->assertSame('acme-trading-2', Slug::check('acme-trading-2'));
        $this->assertSame('a' . str_repeat('b', 27), Slug::check('a' . str_repeat('b', 27)));
    }

    /** @return list<array{string, string}> */
    public static function badSlugs(): array
    {
        return [
            ['a', 'company.slug_invalid'],
            ['a' . str_repeat('b', 28), 'company.slug_invalid'],
            ['acme-', 'company.slug_invalid'],
            ['ac--me', 'company.slug_invalid'],
            ['Acme', 'company.slug_invalid'],
            ['1acme', 'company.slug_invalid'],
            ['ac_me', 'company.slug_invalid'],
            ['admin', 'company.slug_reserved'],
            ['www', 'company.slug_reserved'],
        ];
    }

    #[DataProvider('badSlugs')]
    public function testRefusesBadSlugs(string $slug, string $code): void
    {
        try {
            Slug::check($slug);
            $this->fail('expected ' . $code);
        } catch (DomainError $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }

    public function testNewCompanyChecksEachField(): void
    {
        $ok = NewCompany::from(' acme ', ' شركة النور ', 'a@example.com', '+20 (2) 123-45', 'srv-1', 'note');
        $this->assertSame('acme', $ok->slug);
        $this->assertSame('شركة النور', $ok->name);
        $cases = [
            ['company.name_invalid', ['acme', '', 'a@example.com', '', '', '']],
            ['company.email_invalid', ['acme', 'A', 'not-an-email', '', '', '']],
            ['company.phone_invalid', ['acme', 'A', 'a@example.com', 'call me', '', '']],
            ['company.server_code_invalid', ['acme', 'A', 'a@example.com', '', 'Server 1', '']],
            ['company.notes_invalid', ['acme', 'A', 'a@example.com', '', '', str_repeat('x', 2001)]],
        ];
        foreach ($cases as [$code, $args]) {
            try {
                NewCompany::from(...$args);
                $this->fail('expected ' . $code);
            } catch (DomainError $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
    }
}
