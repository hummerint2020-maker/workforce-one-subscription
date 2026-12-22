<?php
/**
 * 0014: the billing email outbox (phase 6). A row is written in the same transaction as the change it reports;
 * the cron sends it afterwards. dedupe keeps a reminder from being queued twice.
 */

use WfoHq\Platform\Db\Db;

if (!defined('ABSPATH')) {
    exit;
}

return static function (Db $db): void {
    $table = $db->table('billing_emails');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$table}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            company_id BIGINT UNSIGNED NULL,
            invoice_id BIGINT UNSIGNED NULL,
            kind VARCHAR(24) NOT NULL,
            dedupe VARCHAR(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            recipient VARCHAR(190) NOT NULL,
            subject VARCHAR(190) NOT NULL,
            body MEDIUMTEXT NOT NULL,
            status VARCHAR(10) NOT NULL,
            to_customer TINYINT(1) NOT NULL DEFAULT 1,
            claimed_at DATETIME NULL,
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            last_error VARCHAR(255) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            sent_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY dedupe (dedupe),
            KEY status (status, id)
        ) ENGINE=InnoDB " . $db->charsetCollate()
    );
};
