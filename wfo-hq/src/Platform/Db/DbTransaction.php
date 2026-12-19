<?php

namespace WfoHq\Platform\Db;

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

        $this->connection->exec('START TRANSACTION');
        $this->depth = 1;
        $this->rollbackOnly = false;
        try {
            $session = $this->connection->connectionId();
            $result = $work();
            $this->refuseIfAnInnerStepFailed();
            // A lost connection is reopened by WordPress in autocommit mode: the steps before it were rolled back
            // by the server and the steps after it were saved on their own. Refuse to report that as one success.
            if ($this->connection->connectionId() !== $session) {
                throw new StorageError('The database connection was lost during the transaction.');
            }
            $this->connection->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->rollbackQuietly();
            throw $e;
        } finally {
            $this->depth = 0;
            $this->rollbackOnly = false;
        }
        return $result;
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
