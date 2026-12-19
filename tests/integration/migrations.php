<?php
/**
 * The runner on fixture folders with their own options: run once, failure at N, retry wait, fix, newer database, lock.
 */

use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Audit\AuditStore;
use WfoHq\Platform\Audit\SystemContext;
use WfoHq\Platform\Clock\FrozenClock;
use WfoHq\Platform\Db\Db;
use WfoHq\Platform\Migrations\Runner;
use WfoHq\Plugin;

require_once __DIR__ . '/lib.php';
global $wpdb;
echo "migrations\n";

$db = Plugin::instance()->db();
$clock = new FrozenClock('2027-01-01 10:00:00');
$fixtures = __DIR__ . '/fixtures';
$tx = Plugin::instance()->transaction();
$runner = static fn (string $dir, int $expected, ?Audit $audit = null): Runner
    => new Runner($db, $clock, $tx, $audit, "{$fixtures}/{$dir}", $expected, 'wfohq_test_version', 'wfohq_test_error');
$reset = static function () use ($wpdb): void {
    delete_option('wfohq_test_version');
    delete_option('wfohq_test_error');
    delete_option('wfohq_test_runs_0001');
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}wfohq_fixture_a, {$wpdb->prefix}wfohq_fixture_b"); // phpcs:ignore
};
$reset();

// Run once, then nothing to do.
wfohq_same(Runner::MIGRATED, $runner('good', 1)->run(), 'good folder: migrated');
wfohq_same('1', (string) get_option('wfohq_test_version'), 'good folder: version 1');
wfohq_same(Runner::CURRENT, $runner('good', 1)->run(), 'second run: nothing to do');
wfohq_same(1, (int) get_option('wfohq_test_runs_0001'), 'the migration ran exactly once');

// Failure at 0002: version stays at 1, error stored, normal requests wait, activation retries.
$reset();
wfohq_same(Runner::FAILED, $runner('failing', 2)->run(), 'failing folder: failed');
wfohq_same('1', (string) get_option('wfohq_test_version'), 'version stays at the last good migration');
$error = get_option('wfohq_test_error');
wfohq_same(2, is_array($error) ? $error['number'] : null, 'the error names migration 0002');
wfohq_check(is_array($error) && str_contains($error['message'], 'boom'), 'the error keeps the message');
wfohq_same(Runner::WAITING, $runner('failing', 2)->run(), 'a normal request waits after a failure');
$clock->set('2027-01-01 10:06:00');
wfohq_same(Runner::FAILED, $runner('failing', 2)->run(), 'after 5 minutes it tries again');
wfohq_same(Runner::FAILED, $runner('failing', 2)->run(true), 'activation does not wait');

// Fixed: only 0002 runs.
$runsBeforeFix = (int) get_option('wfohq_test_runs_0001');
wfohq_same(Runner::MIGRATED, $runner('fixed', 2)->run(true), 'fixed folder: migrated');
wfohq_same('2', (string) get_option('wfohq_test_version'), 'version 2');
wfohq_same(false, get_option('wfohq_test_error'), 'the error is cleared');
wfohq_same($runsBeforeFix, (int) get_option('wfohq_test_runs_0001'), '0001 was not run again');

// Database newer than the code: nothing runs.
update_option('wfohq_test_version', 5);
wfohq_same(Runner::NEWER, $runner('fixed', 2)->run(true), 'database newer than the code: nothing runs');
wfohq_same('5', (string) get_option('wfohq_test_version'), 'the version is left alone');

// Lock held by another connection: the runner returns without running anything.
$reset();
$other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$name = $runner('good', 1)->lockName();
wfohq_same('1', (string) $other->get_var($other->prepare('SELECT GET_LOCK(%s, 0)', $name)), 'another connection takes the lock');
wfohq_same(Runner::LOCKED, $runner('good', 1)->run(), 'locked: the runner steps aside');
wfohq_same(false, get_option('wfohq_test_version'), 'locked: nothing ran');
$other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)', $name));
$other->close();
wfohq_same(Runner::MIGRATED, $runner('good', 1)->run(), 'after the lock is released it runs');

// Codex review: an incomplete upload (no files, or the last file missing) runs nothing and says so.
$reset();
wfohq_same(Runner::FAILED, $runner('empty', 1)->run(true), 'empty migrations folder: failed, not "current"');
$error = get_option('wfohq_test_error');
wfohq_check(is_array($error) && str_contains($error['message'], 'ends at 0000'), 'the error says the folder is incomplete');
wfohq_same(false, get_option('wfohq_test_version'), 'nothing ran');
wfohq_same(Runner::FAILED, $runner('good', 2)->run(true), 'last migration missing: failed');
wfohq_same(false, get_option('wfohq_test_version'), 'nothing ran (not even 0001)');
wfohq_same(Runner::MIGRATED, $runner('fixed', 2)->run(true), 'file restored: migrated');
wfohq_same('2', (string) get_option('wfohq_test_version'), 'version 2');
wfohq_same(1, (int) get_option('wfohq_test_runs_0001'), 'each migration ran once');

// Codex review: the audit entry cannot be written once. The version must not move without it; the retry writes one entry.
$reset();
$store = new class implements AuditStore {
    public int $failuresLeft = 1;
    /** @var list<array<string, mixed>> */
    public array $rows = [];

    public function insert(array $row): int
    {
        if ($this->failuresLeft-- > 0) {
            throw new \WfoHq\Platform\Errors\StorageError('audit store down');
        }
        $this->rows[] = $row;
        return count($this->rows);
    }
};
$audit = new Audit($store, $clock, new SystemContext());
wfohq_same(Runner::FAILED, $runner('good', 1, $audit)->run(true), 'audit write fails: the run fails');
wfohq_same(0, (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", 'wfohq_test_version')), 'the version was rolled back with it'); // phpcs:ignore
wfohq_same(false, get_option('wfohq_test_version'), 'and the object cache does not remember it');
$error = get_option('wfohq_test_error');
wfohq_check(is_array($error) && str_contains($error['message'], 'could not be recorded'), 'the error says it could not be recorded');
wfohq_same(Runner::MIGRATED, $runner('good', 1, $audit)->run(true), 'the retry succeeds');
wfohq_same(1, count($store->rows), 'exactly one schema.migrated entry');
wfohq_same('1', (string) ($store->rows[0]['object_id'] ?? ''), 'for migration 0001');
wfohq_same('1', (string) get_option('wfohq_test_version'), 'version 1');
wfohq_same(2, (int) get_option('wfohq_test_runs_0001'), '0001 ran again on the retry (that is why migrations must be rerunnable)');
wfohq_same(1, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}wfohq_fixture_a"), 'and the rerun changed nothing'); // phpcs:ignore

// Transactions hold one database session: WordPress's reconnect is off inside and back on after.
$retries = static fn (): int => (int) $wpdb->__get('reconnect_retries');
$outside = $retries();
$inside = $tx->run(static fn (): int => $retries());
wfohq_same(0, $inside, 'no automatic reconnect inside a transaction');
wfohq_same($outside, $retries(), 'reconnect setting restored after it');
wfohq_throws(static fn () => $tx->run(static function (): void {
    throw new \RuntimeException('x');
}));
wfohq_same($outside, $retries(), 'and restored after a failed one');

// A query the database refuses throws.
$suppressed = $wpdb->suppress_errors(true);
$e = wfohq_throws(static fn () => $db->exec('SELECT * FROM wfohq_no_such_table_x'));
$wpdb->suppress_errors($suppressed);
wfohq_check($e instanceof \WfoHq\Platform\Errors\StorageError, 'Db::exec throws StorageError on a refused query');
$wpdb->last_error = '';

$reset();
wfohq_finish();
