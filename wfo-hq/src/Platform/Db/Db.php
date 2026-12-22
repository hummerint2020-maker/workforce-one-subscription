<?php

namespace WfoHq\Platform\Db;

use WfoHq\Platform\Errors\StorageError;

/**
 * The one place that talks to $wpdb. Every method throws StorageError when the database refuses,
 * so a failed query can never pass unnoticed. Values always go through $wpdb->prepare().
 */
final class Db implements Connection
{
    /** WordPress's reconnect setting while a session is held; null when none is held. */
    private ?int $savedReconnectRetries = null;

    public function __construct(private readonly \wpdb $wpdb)
    {
    }

    /** The full name of an HQ table: {prefix}wfohq_{name}. */
    public function table(string $name): string
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,40}$/', $name)) {
            throw new \InvalidArgumentException('Bad table name: ' . $name);
        }
        return $this->wpdb->prefix . 'wfohq_' . $name;
    }

    /** The database name and table prefix: tells this site's locks apart from another site's on the same server. */
    public function siteKey(): string
    {
        return (defined('DB_NAME') ? (string) constant('DB_NAME') : '') . '|' . $this->wpdb->prefix;
    }

    public function connectionId(): string
    {
        return (string) $this->var('SELECT CONNECTION_ID()');
    }

    public function holdSession(): string
    {
        if ($this->savedReconnectRetries === null) {
            // wpdb keeps this property protected but lets it be read and set through its magic accessors.
            $this->savedReconnectRetries = (int) $this->wpdb->__get('reconnect_retries');
            $this->wpdb->__set('reconnect_retries', 0);
        }
        return $this->connectionId();
    }

    public function releaseSession(): void
    {
        if ($this->savedReconnectRetries !== null) {
            $this->wpdb->__set('reconnect_retries', $this->savedReconnectRetries);
            $this->savedReconnectRetries = null;
        }
    }

    /** Escapes % and _ for a LIKE pattern (the value still goes through prepare()). */
    public function escLike(string $text): string
    {
        return $this->wpdb->esc_like($text);
    }

    public function charsetCollate(): string
    {
        return $this->wpdb->get_charset_collate();
    }

    public function optionsTable(): string
    {
        return $this->wpdb->options;
    }

    /**
     * Runs a statement. With $args, $sql is a prepare() template (%d, %s, %i).
     *
     * @param mixed ...$args
     * @return int rows affected
     */
    public function exec(string $sql, mixed ...$args): int
    {
        $result = $this->wpdb->query($this->prepare($sql, $args)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared just above when there are values; DDL takes none.
        if ($result === false || $this->wpdb->last_error !== '') {
            throw new StorageError($this->wpdb->last_error !== '' ? $this->wpdb->last_error : 'Query failed.');
        }
        return (int) $result;
    }

    /**
     * Inserts one row and returns its id.
     *
     * @param array<string, scalar|null> $row
     * @param list<string> $formats one of %d, %s, %f per column
     */
    public function insert(string $table, array $row, array $formats): int
    {
        $result = $this->wpdb->insert($table, $row, $formats);
        if ($result === false || $this->wpdb->last_error !== '') {
            throw new StorageError($this->wpdb->last_error !== '' ? $this->wpdb->last_error : 'Insert failed.');
        }
        return (int) $this->wpdb->insert_id;
    }

    /**
     * Inserts one row unless a unique key already holds it: returns the new id, or null for a duplicate.
     * (INSERT IGNORE would also hide other errors, such as a value cut short.)
     *
     * @param array<string, scalar|null> $row
     */
    public function insertUnlessDuplicate(string $table, array $row): ?int
    {
        if ($row === []) {
            throw new \InvalidArgumentException('Nothing to insert.');
        }
        $columns = [];
        $values = [];
        $args = [$table];
        foreach ($row as $column => $value) {
            if (!preg_match('/^[a-z][a-z0-9_]{0,40}$/', (string) $column)) {
                throw new \InvalidArgumentException('Bad column name: ' . $column);
            }
            $columns[] = '`' . $column . '`';
            if ($value === null) {
                $values[] = 'NULL';
            } elseif (is_int($value) || is_bool($value)) {
                $values[] = '%d';
                $args[] = (int) $value;
            } else {
                $values[] = '%s';
                $args[] = (string) $value;
            }
        }
        $affected = $this->exec('INSERT INTO %i (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ') ON DUPLICATE KEY UPDATE id = id', ...$args);
        if ($affected === 0) {
            return null;
        }
        return (int) $this->wpdb->insert_id;
    }

    /** @param mixed ...$args */
    public function var(string $sql, mixed ...$args): ?string
    {
        $value = $this->wpdb->get_var($this->prepare($sql, $args)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared just above.
        $this->throwOnError();
        return $value === null ? null : (string) $value;
    }

    /**
     * @param mixed ...$args
     * @return array<string, string|null>|null
     */
    public function row(string $sql, mixed ...$args): ?array
    {
        $row = $this->wpdb->get_row($this->prepare($sql, $args), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared just above.
        $this->throwOnError();
        return is_array($row) ? $row : null;
    }

    /**
     * @param mixed ...$args
     * @return list<array<string, string|null>>
     */
    public function rows(string $sql, mixed ...$args): array
    {
        $rows = $this->wpdb->get_results($this->prepare($sql, $args), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared just above.
        $this->throwOnError();
        return is_array($rows) ? $rows : [];
    }

    /** @param array<int, mixed> $args */
    private function prepare(string $sql, array $args): string
    {
        if ($args === []) {
            return $sql;
        }
        $prepared = $this->wpdb->prepare($sql, ...$args); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- this is the prepare() call.
        if (!is_string($prepared) || $prepared === '') {
            throw new StorageError('Could not prepare the query.');
        }
        return $prepared;
    }

    private function throwOnError(): void
    {
        if ($this->wpdb->last_error !== '') {
            throw new StorageError($this->wpdb->last_error);
        }
    }
}
