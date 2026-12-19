<?php
/**
 * Codex review, on MySQL: the transaction's database session is killed between two writes.
 * Expected: the script never prints SAVED (WordPress stops with its database error, or the transaction throws),
 * and session_lost_check.php then finds no row from it. Run: wp eval-file tests/integration/session_lost.php (must fail).
 */

use WfoHq\Plugin;

global $wpdb;
$plugin = Plugin::instance();
$other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);

try {
    $plugin->transaction()->run(static function () use ($plugin, $other, $wpdb): void {
        $plugin->audit()->record('test.session_lost', 'test', 1);
        $other->query('KILL ' . (int) $wpdb->get_var('SELECT CONNECTION_ID()'));
        $plugin->audit()->record('test.session_lost', 'test', 2);
    });
} catch (\Throwable $e) {
    echo 'REFUSED: ' . get_class($e) . ': ' . $e->getMessage() . "\n";
    exit(3);
}
echo "SAVED\n";
