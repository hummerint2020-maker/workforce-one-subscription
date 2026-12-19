<?php
/**
 * After `wp plugin activate wfo-hq --user=<owner>`: schema current, table shape, migrations logged once, capability.
 * Run again after deactivate + activate: nothing ran twice.
 */

use WfoHq\Platform\Migrations\Migrations;
use WfoHq\Platform\Security\Capabilities;

require_once __DIR__ . '/lib.php';
global $wpdb;
echo "activation\n";

$table = $wpdb->prefix . 'wfohq_audit_log';
wfohq_same((string) Migrations::LATEST, (string) get_option(Migrations::VERSION_OPTION), 'stored schema version equals LATEST');
wfohq_same(false, get_option(Migrations::ERROR_OPTION), 'no migration error stored');

$status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $table), ARRAY_A);
wfohq_check(is_array($status), 'audit_log table exists');
wfohq_same('InnoDB', $status['Engine'] ?? null, 'audit_log is InnoDB');
wfohq_check(str_starts_with((string) ($status['Collation'] ?? ''), 'utf8mb4'), 'audit_log is utf8mb4');

$columns = $wpdb->get_col("SHOW COLUMNS FROM `{$table}`"); // phpcs:ignore
wfohq_same(['id', 'actor_user_id', 'action', 'object_type', 'object_id', 'details', 'ip', 'at'], $columns, 'audit_log columns');
$indexes = array_values(array_unique($wpdb->get_col("SHOW INDEX FROM `{$table}`", 2))); // phpcs:ignore
sort($indexes);
wfohq_same(['PRIMARY', 'actor', 'at', 'object'], $indexes, 'audit_log indexes');

$migrated = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$table}` WHERE action = %s", 'schema.migrated')); // phpcs:ignore
wfohq_same(Migrations::LATEST, $migrated, 'one schema.migrated entry per migration (nothing ran twice)');

$owner = get_user_by('login', getenv('WFOHQ_OWNER') ?: 'admin');
$other = get_user_by('login', getenv('WFOHQ_OTHER_ADMIN') ?: 'admin2');
wfohq_check($owner && user_can($owner, Capabilities::MANAGE), 'the activating admin holds wfohq_manage');
wfohq_check($other && user_can($other, 'manage_options') && !user_can($other, Capabilities::MANAGE), 'another administrator does not');
wfohq_check(!get_role('administrator')->has_cap(Capabilities::MANAGE), 'the administrator role does not');
wfohq_check(Capabilities::anyoneHolds(), 'anyoneHolds() sees the owner');

wfohq_finish();
