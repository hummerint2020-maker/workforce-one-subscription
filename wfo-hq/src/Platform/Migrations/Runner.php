<?php

namespace WfoHq\Platform\Migrations;

use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Db;
use WfoHq\Platform\Db\Transaction;

/**
 * Applies the numbered migrations that the database has not had yet, one at a time, under a database lock.
 * The stored version moves after each migration, so a failure at N leaves it at N-1 and the next run retries N.
 * Every migration must be safe to run twice (MySQL commits each table change on its own).
 */
final class Runner
{
    public const CURRENT = 'current';
    public const MIGRATED = 'migrated';
    public const LOCKED = 'locked';
    public const WAITING = 'waiting';
    public const NEWER = 'newer';
    public const FAILED = 'failed';

    /** After a failure, normal requests wait this long before trying again (activation does not wait). */
    private const RETRY_AFTER = 300;

    /**
     * @param int $expected the highest migration the code expects (Migrations::LATEST); a folder that ends
     *                      anywhere else is an incomplete or mixed upload and runs nothing
     */
    public function __construct(
        private readonly Db $db,
        private readonly Clock $clock,
        private readonly Transaction $transaction,
        private readonly ?Audit $audit,
        private readonly string $dir,
        private readonly int $expected,
        private readonly string $versionOption = Migrations::VERSION_OPTION,
        private readonly string $errorOption = Migrations::ERROR_OPTION,
    ) {
    }

    /**
     * @param bool $force true on activation: ignore the retry wait and wait up to 10 s for the lock
     * @return string one of the constants above
     */
    public function run(bool $force = false): string
    {
        if (!$force) {
            $error = get_option($this->errorOption);
            if (is_array($error) && isset($error['failed_at'])
                && $this->clock->now()->getTimestamp() - (int) $error['failed_at'] < self::RETRY_AFTER) {
                return self::WAITING;
            }
        }

        try {
            $files = MigrationFiles::inFolder($this->dir);
        } catch (\Throwable $e) {
            return $this->fail(0, $e); // e.g. a stray .php file in migrations/
        }
        $latest = $files === [] ? 0 : max(array_keys($files));
        if ($latest !== $this->expected) {
            return $this->fail($this->expected, new \UnexpectedValueException(sprintf(
                'The plugin expects database updates up to %04d but its migrations folder ends at %04d. Upload the whole plugin again.',
                $this->expected,
                $latest
            )));
        }

        $lock = $this->lockName();
        if ($this->db->var('SELECT GET_LOCK(%s, %d)', $lock, $force ? 10 : 0) !== '1') {
            return self::LOCKED;
        }

        try {
            $current = $this->storedVersionFresh();
            if ($current > $latest) {
                return self::NEWER;
            }
            if ($current === $latest) {
                delete_option($this->errorOption);
                return self::CURRENT;
            }

            ignore_user_abort(true);
            foreach ($files as $number => $path) {
                if ($number <= $current) {
                    continue;
                }
                try {
                    $migration = require $path;
                    if (!is_callable($migration)) {
                        throw new \UnexpectedValueException(basename($path) . ' does not return a function.');
                    }
                    $migration($this->db);
                } catch (\Throwable $e) {
                    return $this->fail($number, $e);
                }
                // The version and its audit entry are saved together or not at all. If the entry cannot be written,
                // the version stays behind and the next run applies this (rerunnable) migration again.
                try {
                    $this->transaction->run(function () use ($number, $path): void {
                        update_option($this->versionOption, $number, true);
                        $this->audit?->record('schema.migrated', 'schema', $number, ['file' => basename($path)]);
                    });
                } catch (\Throwable $e) {
                    $this->forgetCachedVersion();
                    return $this->fail($number, new \RuntimeException('Applied, but it could not be recorded: ' . $e->getMessage(), 0, $e));
                }
                if ($this->storedVersionFresh() !== $number) {
                    return $this->fail($number, new \RuntimeException('The applied version could not be saved.'));
                }
            }
            delete_option($this->errorOption);
            return self::MIGRATED;
        } finally {
            $this->db->var('SELECT RELEASE_LOCK(%s)', $lock);
        }
    }

    private function fail(int $number, \Throwable $e): string
    {
        update_option($this->errorOption, [
            'number'    => $number,
            'message'   => substr($e->getMessage(), 0, 500),
            'failed_at' => $this->clock->now()->getTimestamp(),
        ], false);
        error_log(sprintf('Workforce One HQ: migration %04d failed: %s', $number, $e->getMessage())); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        return self::FAILED;
    }

    /** The database lock that keeps two requests from migrating at once (one per site and version option). */
    public function lockName(): string
    {
        return 'wfohq_migrate_' . substr(md5($this->db->siteKey() . '|' . $this->versionOption), 0, 16);
    }

    /** After a rolled-back save, the object cache may still hold the version that was never committed. */
    private function forgetCachedVersion(): void
    {
        wp_cache_delete($this->versionOption, 'options');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
    }

    /** The stored version read straight from the options table, past any object cache. */
    private function storedVersionFresh(): int
    {
        $this->forgetCachedVersion();
        $value = $this->db->var(
            'SELECT option_value FROM %i WHERE option_name = %s',
            $this->db->optionsTable(),
            $this->versionOption
        );
        return (int) $value;
    }
}
