<?php
/**
 * Audit on MySQL: the row as written (UTC, actor, IP, Arabic JSON), and the transaction rule.
 */

use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Audit\RequestContext;
use WfoHq\Platform\Audit\WpdbAuditStore;
use WfoHq\Platform\Clock\FrozenClock;
use WfoHq\Plugin;

require_once __DIR__ . '/lib.php';
global $wpdb;
echo "audit\n";

$plugin = Plugin::instance();
$table = $wpdb->prefix . 'wfohq_audit_log';
$row = static fn (int $id): ?array => $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$table}` WHERE id = %d", $id), ARRAY_A); // phpcs:ignore
$count = static fn (string $action): int => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$table}` WHERE action = %s", $action)); // phpcs:ignore

// The real service, as the owner, from WP-CLI (no IP).
$owner = get_user_by('login', getenv('WFOHQ_OWNER') ?: 'admin');
wp_set_current_user($owner->ID);
$id = $plugin->transaction()->run(static fn () => $plugin->audit()->record('test.recorded', 'test', 'a1', ['name' => 'شركة النور', 'licence_key' => 'secret']));
$saved = $row($id);
wfohq_same((string) $owner->ID, $saved['actor_user_id'] ?? null, 'actor is the current user');
wfohq_check(is_array($saved) && array_key_exists('ip', $saved) && $saved['ip'] === null, 'no IP from WP-CLI');
wfohq_same('{"name":"شركة النور","licence_key":"[redacted]"}', $saved['details'] ?? null, 'Arabic kept, secret redacted');
$drift = abs(strtotime($saved['at'] . ' UTC') - (int) $wpdb->get_var('SELECT UNIX_TIMESTAMP(UTC_TIMESTAMP())'));
wfohq_check($drift < 120, 'at is UTC (within 2 minutes of the database UTC clock)');

// A fixed clock and an IP, through the real store.
$context = new class implements RequestContext {
    public function actorUserId(): int
    {
        return 0;
    }

    public function ip(): ?string
    {
        return '2001:db8::7';
    }
};
$audit = new Audit(new WpdbAuditStore($plugin->db()), new FrozenClock('2027-05-06 07:08:09'), $context);
$saved = $row($audit->record('test.recorded', 'test', 7));
wfohq_same('2027-05-06 07:08:09', $saved['at'] ?? null, 'at stored as given (UTC)');
wfohq_same('2001:db8::7', $saved['ip'] ?? null, 'IPv6 stored');
wfohq_same('0', $saved['actor_user_id'] ?? null, 'system actor is 0');

// Rolled back: no row. Committed: one row.
$before = $count('test.rolled_back');
$e = wfohq_throws(static function () use ($plugin): void {
    $plugin->transaction()->run(static function () use ($plugin): void {
        $plugin->audit()->record('test.rolled_back', 'test', 1);
        throw new \RuntimeException('change failed');
    });
});
wfohq_check($e instanceof \RuntimeException, 'the failure reaches the caller');
wfohq_same($before, $count('test.rolled_back'), 'a rolled-back change leaves no audit row');
$before = $count('test.committed');
$plugin->transaction()->run(static fn () => $plugin->audit()->record('test.committed', 'test', 1));
wfohq_same($before + 1, $count('test.committed'), 'a committed change leaves one row');

wp_set_current_user(0);
wfohq_finish();
