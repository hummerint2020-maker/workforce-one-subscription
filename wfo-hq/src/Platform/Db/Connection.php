<?php

namespace WfoHq\Platform\Db;

/**
 * Runs one SQL statement and throws StorageError when the database refuses it.
 */
interface Connection
{
    /**
     * @param mixed ...$args prepare() values for %d, %s, %i placeholders
     * @return int rows affected
     */
    public function exec(string $sql, mixed ...$args): int;

    /** The database session's id: it changes when the connection was lost and reopened. */
    public function connectionId(): string;
}
