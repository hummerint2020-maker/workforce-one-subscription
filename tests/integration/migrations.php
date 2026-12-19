<?php
/**
 * The runner on fixture folders with their own options: run once, failure at N, retry wait, fix, newer database, lock.
 */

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
$runner = static fn (string $dir): Runner => new Runner($db, $clock, null, "{$fixtures}/{$dir}", 'wfohq_test_version', 'wfohq_test_error');
$reset = static function () use ($wpdb): void {
    delete_option('wfohq_test_version');
    delete_option('wfohq_test_error');
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}wfohq_fixture_a, {$wpdb->prefix}wfohq_fixture_b"); // phpcs:ignore
};
$reset();

// Run once, then nothing to do.
wfohq_same(Runner::MIGRATED, $runner('good')->run(), 'good folder: migrated');
wfohq_same('1', (string) get_option('wfohq_test_version'), 'good folder: version 1');
wfohq_same(Runner::CURRENT, $runner('good')->run(), 'second run: nothing to do');
wfohq_same(1, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}wfohq_fixture_a"), 'the migration ran exactly once (one seed row)'); // phpcs:ignore

// Failure at 0002: version stays at 1, error stored, normal requests wait, activation retries.
$reset();
wfohq_same(Runner::FAILED, $runner('failing')->run(), 'failing folder: failed');
wfohq_same('1', (string) get_option('wfohq_test_version'), 'version stays at the last good migration');
$error = get_option('wfohq_test_error');
wfohq_same(2, is_array($error) ? $error['number'] : null, 'the error names migration 0002');
wfohq_check(is_array($error) && str_contains($error['message'], 'boom'), 'the error keeps the message');
wfohq_same(Runner::WAITING, $runner('failing')->run(), 'a normal request waits after a failure');
$clock->set('2027-01-01 10:06:00');
wfohq_same(Runner::FAILED, $runner('failing')->run(), 'after 5 minutes it tries again');
wfohq_same(Runner::FAILED, $runner('failing')->run(true), 'activation does not wait');

// Fixed: only 0002 runs.
wfohq_same(Runner::MIGRATED, $runner('fixed')->run(true), 'fixed folder: migrated');
wfohq_same('2', (string) get_option('wfohq_test_version'), 'version 2');
wfohq_same(false, get_option('wfohq_test_error'), 'the error is cleared');
wfohq_same(1, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}wfohq_fixture_a"), '0001 was not run again'); // phpcs:ignore

// Database newer than the code: nothing runs.
update_option('wfohq_test_version', 5);
wfohq_same(Runner::NEWER, $runner('fixed')->run(true), 'database newer than the code: nothing runs');
wfohq_same('5', (string) get_option('wfohq_test_version'), 'the version is left alone');

// Lock held by another connection: the runner returns without running anything.
$reset();
$other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$name = $runner('good')->lockName();
wfohq_same('1', (string) $other->get_var($other->prepare('SELECT GET_LOCK(%s, 0)', $name)), 'another connection takes the lock');
wfohq_same(Runner::LOCKED, $runner('good')->run(), 'locked: the runner steps aside');
wfohq_same(false, get_option('wfohq_test_version'), 'locked: nothing ran');
$other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)', $name));
$other->close();
wfohq_same(Runner::MIGRATED, $runner('good')->run(), 'after the lock is released it runs');

// A query the database refuses throws.
$suppressed = $wpdb->suppress_errors(true);
$e = wfohq_throws(static fn () => $db->exec('SELECT * FROM wfohq_no_such_table_x'));
$wpdb->suppress_errors($suppressed);
wfohq_check($e instanceof \WfoHq\Platform\Errors\StorageError, 'Db::exec throws StorageError on a refused query');
$wpdb->last_error = '';

$reset();
wfohq_finish();
