<?php

namespace WfoHq\Tests;

use PHPUnit\Framework\TestCase;
use WfoHq\Platform\Db\Connection;
use WfoHq\Platform\Db\DbTransaction;
use WfoHq\Platform\Errors\StorageError;

final class DbTransactionTest extends TestCase
{
    /** @var list<string> */
    private array $sql = [];

    private function transaction(?string $failOn = null): DbTransaction
    {
        $connection = new class ($this->sql, $failOn) implements Connection {
            /** @param list<string> $sql */
            public function __construct(private array &$sql, private ?string $failOn)
            {
            }

            public function exec(string $sql, mixed ...$args): int
            {
                $this->sql[] = $sql;
                if ($sql === $this->failOn) {
                    throw new StorageError('refused ' . $sql);
                }
                return 0;
            }

            public function connectionId(): string
            {
                return $this->failOn === 'RECONNECT' && count($this->sql) > 1 ? '2' : '1';
            }
        };
        return new DbTransaction($connection);
    }

    public function testCommitsAndReturnsTheResult(): void
    {
        $this->assertSame(42, $this->transaction()->run(fn () => 42));
        $this->assertSame(['START TRANSACTION', 'COMMIT'], $this->sql);
    }

    public function testRollsBackAndRethrows(): void
    {
        try {
            $this->transaction()->run(function () {
                throw new \DomainException('no');
            });
            $this->fail('expected an exception');
        } catch (\DomainException $e) {
            $this->assertSame('no', $e->getMessage());
        }
        $this->assertSame(['START TRANSACTION', 'ROLLBACK'], $this->sql);
    }

    public function testNestedCallsJoinTheOuterOne(): void
    {
        $tx = $this->transaction();
        $tx->run(fn () => $tx->run(fn () => $tx->run(fn () => 1)));
        $this->assertSame(['START TRANSACTION', 'COMMIT'], $this->sql);
    }

    public function testACaughtInnerFailureStillPreventsTheCommit(): void
    {
        $tx = $this->transaction();
        try {
            $tx->run(function () use ($tx) {
                try {
                    $tx->run(function () {
                        throw new \RuntimeException('inner');
                    });
                } catch (\RuntimeException) {
                    // A careless caller swallows it.
                }
                return 'saved?';
            });
            $this->fail('expected a StorageError');
        } catch (StorageError) {
            $this->assertSame(['START TRANSACTION', 'ROLLBACK'], $this->sql);
        }
    }

    public function testAFailedCommitRollsBackAndThrows(): void
    {
        $this->expectException(StorageError::class);
        try {
            $this->transaction('COMMIT')->run(fn () => 1);
        } finally {
            $this->assertSame(['START TRANSACTION', 'COMMIT', 'ROLLBACK'], $this->sql);
        }
    }

    public function testALostConnectionIsNotReportedAsSaved(): void
    {
        $this->expectException(StorageError::class);
        $this->expectExceptionMessage('connection was lost');
        $this->transaction('RECONNECT')->run(function () {
            $this->sql[] = 'INSERT …';
            return 1;
        });
    }

    public function testUsableAgainAfterAFailure(): void
    {
        $tx = $this->transaction();
        try {
            $tx->run(function () {
                throw new \RuntimeException('x');
            });
        } catch (\RuntimeException) {
        }
        $this->sql = [];
        $tx->run(fn () => 1);
        $this->assertSame(['START TRANSACTION', 'COMMIT'], $this->sql);
    }
}
