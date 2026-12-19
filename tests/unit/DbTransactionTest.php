<?php

namespace WfoHq\Tests;

use PHPUnit\Framework\TestCase;
use WfoHq\Platform\Db\Connection;
use WfoHq\Platform\Db\DbTransaction;
use WfoHq\Platform\Errors\CommitUncertain;
use WfoHq\Platform\Errors\StorageError;

final class DbTransactionTest extends TestCase
{
    /** @var list<string> what reached the database, plus HOLD and RELEASE for the session */
    private array $sql = [];

    /**
     * A fake connection. A statement named in $failOn is refused. A statement starting with "RECONNECT" stands for
     * a query after which the session changed (the connection was lost and reopened).
     */
    private function transaction(?string $failOn = null): DbTransaction
    {
        $connection = new class ($this->sql, $failOn) implements Connection {
            private int $session = 1;

            /** @param list<string> $sql */
            public function __construct(private array &$sql, private ?string $failOn)
            {
            }

            public function exec(string $sql, mixed ...$args): int
            {
                $this->sql[] = $sql;
                if (str_starts_with($sql, 'RECONNECT')) {
                    $this->session++;
                }
                if ($sql === $this->failOn) {
                    throw new StorageError('refused ' . $sql);
                }
                return 0;
            }

            public function connectionId(): string
            {
                return (string) $this->session;
            }

            public function holdSession(): string
            {
                $this->sql[] = 'HOLD';
                return $this->connectionId();
            }

            public function releaseSession(): void
            {
                $this->sql[] = 'RELEASE';
            }
        };
        return new DbTransaction($connection);
    }

    public function testCommitsAndReturnsTheResult(): void
    {
        $this->assertSame(42, $this->transaction()->run(fn () => 42));
        $this->assertSame(['HOLD', 'START TRANSACTION', 'COMMIT', 'RELEASE'], $this->sql);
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
        $this->assertSame(['HOLD', 'START TRANSACTION', 'ROLLBACK', 'RELEASE'], $this->sql);
    }

    public function testNestedCallsJoinTheOuterOne(): void
    {
        $tx = $this->transaction();
        $tx->run(fn () => $tx->run(fn () => $tx->run(fn () => 1)));
        $this->assertSame(['HOLD', 'START TRANSACTION', 'COMMIT', 'RELEASE'], $this->sql);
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
            $this->assertSame(['HOLD', 'START TRANSACTION', 'ROLLBACK', 'RELEASE'], $this->sql);
        }
    }

    /** Codex review: the session changes while the audit entry is written. Nothing may report success. */
    public function testASessionChangeDuringAWriteIsNotReportedAsSaved(): void
    {
        $tx = $this->transaction();
        $connection = (new \ReflectionProperty($tx, 'connection'))->getValue($tx);
        try {
            $tx->run(function () use ($connection) {
                $connection->exec('INSERT change');
                $connection->exec('RECONNECT INSERT audit');
                return 'saved';
            });
            $this->fail('expected a StorageError');
        } catch (StorageError $e) {
            $this->assertStringContainsString('connection was lost', $e->getMessage());
        }
        $this->assertNotContains('COMMIT', $this->sql);
        $this->assertSame('RELEASE', end($this->sql));
    }

    /** Codex review: COMMIT itself fails (e.g. the connection drops during it). The result is unknown, never success. */
    public function testAFailedCommitIsReportedAsUncertain(): void
    {
        try {
            $this->transaction('COMMIT')->run(fn () => 1);
            $this->fail('expected CommitUncertain');
        } catch (CommitUncertain $e) {
            $this->assertInstanceOf(StorageError::class, $e);
        }
        $this->assertSame(['HOLD', 'START TRANSACTION', 'COMMIT', 'ROLLBACK', 'RELEASE'], $this->sql);
    }

    public function testTheSessionIsReleasedWhenStartFails(): void
    {
        try {
            $this->transaction('START TRANSACTION')->run(fn () => 1);
            $this->fail('expected a StorageError');
        } catch (StorageError) {
        }
        $this->assertSame('RELEASE', end($this->sql));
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
        $this->assertSame(['HOLD', 'START TRANSACTION', 'COMMIT', 'RELEASE'], $this->sql);
    }
}
