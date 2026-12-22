<?php
/**
 * 0015: billing columns on subscriptions (phase 6). Safe to run twice: each column and index is checked first.
 * Existing subscriptions stay "manual" (no billing, no automatic status change); only pending_setup ones,
 * which have never run, are handed to billing.
 */

use WfoHq\Platform\Db\Db;

if (!defined('ABSPATH')) {
    exit;
}

return static function (Db $db): void {
    $table = $db->table('subscriptions');
    $columns = [
        'status_source'        => "VARCHAR(8) NOT NULL DEFAULT 'manual'",
        'anchor_day'           => 'TINYINT UNSIGNED NULL',
        'trial_started_at'     => 'DATETIME NULL',
        'next_plan_version_id' => 'BIGINT UNSIGNED NULL',
        'next_billing_cycle'   => 'VARCHAR(8) NULL',
    ];
    foreach ($columns as $name => $definition) {
        $exists = (int) $db->var('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', $table, $name);
        if ($exists === 0) {
            $db->exec("ALTER TABLE `{$table}` ADD COLUMN `{$name}` {$definition}");
        }
    }
    $indexes = ['billing' => '(status_source, status, period_end)', 'trial' => '(status_source, trial_ends_at)'];
    foreach ($indexes as $name => $columnsList) {
        $exists = (int) $db->var('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = %s', $table, $name);
        if ($exists === 0) {
            $db->exec("ALTER TABLE `{$table}` ADD KEY `{$name}` {$columnsList}");
        }
    }
    $db->exec("UPDATE `{$table}` SET status_source = 'billing' WHERE status = 'pending_setup' AND status_source = 'manual'");
};
