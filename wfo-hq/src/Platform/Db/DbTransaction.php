<?php

namespace WfoHq\Platform\Db;

use WfoHq\Platform\Errors\CommitUncertain;
use WfoHq\Platform\Errors\StorageError;

final class DbTransaction implements Transaction
{
    private int $depth = 0;

    /** Set when a joined (inner) call threw: the outer call must not commit even if the error was caught. */
    private bool $rollbackOnly = false;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function run(callable $work): mixed
    {
        if ($this->depth > 0) {
            $this->depth++;
            try {
                return $work();
            } catch (\Throwable $e) {
                $this->rollbackOnly = true;
                throw $e;
            } finally {
                $this->depth--;
            }
        }

        // Every statement of the transaction stays on one database session. If WordPress were allowed to reconnect,
        // the steps before the cut would be rolled back by the server and a step after it saved on its own.
        // With the session held, a lost connection ends in an error (or WordPress's database error page), never
        // in a half-saved change reported as a success.
        $session = $this->connection->holdSession();
        $this->depth = 1;
        $this->rollbackOnly = false;
        try {
            $this->connection->exec('START TRANSACTION');
            $result = $work();
            $this->refuseIfAnInnerStepFailed();
            if ($this->connection->connectionId() !== $session) {
                throw new StorageError('The database connection was lost during the transaction.');
            }
            try {
                $this->connection->exec('COMMIT');
            } catch (\Throwable $e) {
                throw new CommitUncertain('Saving could not be confirmed: check whether the change was saved before trying again.', 0, $e);
            }
        } catch (\Throwable $e) {
            $this->rollbackQuietly();
            throw $e;
        } finally {
            $this->depth = 0;
            $this->rollbackOnly = false;
            $this->connection->releaseSession();
        }
        return $result;
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }

    private function refuseIfAnInnerStepFailed(): void
    {
        if ($this->rollbackOnly) {
            throw new StorageError('A step inside the transaction failed; nothing was saved.');
        }
    }

    private function rollbackQuietly(): void
    {
        try {
            $this->connection->exec('ROLLBACK');
        } catch (\Throwable) {
            // The first error is the one the caller needs to see.
        }
    }
}
