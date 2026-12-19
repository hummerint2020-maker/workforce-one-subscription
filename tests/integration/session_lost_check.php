<?php
/**
 * After session_lost.php: read from a fresh connection that none of its writes were saved.
 */

require_once __DIR__ . '/lib.php';
global $wpdb;
echo "session lost\n";
$count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}wfohq_audit_log WHERE action = %s", 'test.session_lost')); // phpcs:ignore
wfohq_same(0, $count, 'nothing from the killed transaction was saved');
wfohq_finish();
