<?php

namespace WfoHq\Tests;

use PHPUnit\Framework\TestCase;
use WfoHq\Platform\Migrations\MigrationFiles;
use WfoHq\Platform\Migrations\Migrations;

final class MigrationFilesTest extends TestCase
{
    public function testOrdersByNumberAndSkipsDots(): void
    {
        $files = MigrationFiles::fromNames(['0002_b.php', '.', '..', '0001_a.php', 'index.php']);
        $this->assertSame([1 => '0001_a.php', 2 => '0002_b.php'], $files);
    }

    public function testSkipsDotfilesAndNonPhpFiles(): void
    {
        $files = MigrationFiles::fromNames(['.DS_Store', '0001_a.php', '0001_a.php~', '0002_b.php.bak', 'README.md', '._0001_a.php']);
        $this->assertSame([1 => '0001_a.php'], $files);
    }

    public function testEmptyFolderIsFine(): void
    {
        $this->assertSame([], MigrationFiles::fromNames(['.', '..']));
    }

    public function testRefusesAGap(): void
    {
        $this->expectExceptionMessage('Migration 0002 is missing.');
        MigrationFiles::fromNames(['0001_a.php', '0003_c.php']);
    }

    public function testRefusesADuplicateNumber(): void
    {
        $this->expectExceptionMessage('Two migrations numbered 0001');
        MigrationFiles::fromNames(['0001_a.php', '0001_b.php']);
    }

    /** @return list<array{string}> */
    public static function badNames(): array
    {
        return [['001_a.php'], ['0001-a.php'], ['0001_A.php'], ['notes.php'], ['0000_zero.php']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badNames')]
    public function testRefusesBadNames(string $name): void
    {
        $this->expectException(\UnexpectedValueException::class);
        MigrationFiles::fromNames([$name]);
    }

    public function testLatestMatchesTheShippedFiles(): void
    {
        $files = MigrationFiles::inFolder(__DIR__ . '/../../wfo-hq/migrations');
        $this->assertSame(Migrations::LATEST, max(array_keys($files)));
    }
}
