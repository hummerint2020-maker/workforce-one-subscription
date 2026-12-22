<?php
/**
 * 0011: payments (phase 6). A ledger: rows are never updated or deleted. Refunds and credit moved out are negative.
 * (source, source_ref) is unique, so the same transfer recorded twice, or a repeated notification, is one row.
 */

use WfoHq\Platform\Db\Db;

if (!defined('ABSPATH')) {
    exit;
}

return static function (Db $db): void {
    $table = $db->table('payments');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$table}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            invoice_id BIGINT UNSIGNED NOT NULL,
            subscription_id BIGINT UNSIGNED NOT NULL,
            company_id BIGINT UNSIGNED NOT NULL,
            kind VARCHAR(12) NOT NULL,
            amount_minor BIGINT NOT NULL,
            currency CHAR(3) NOT NULL DEFAULT 'EGP',
            method VARCHAR(16) NOT NULL,
            source VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            source_ref VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            refund_of_payment_id BIGINT UNSIGNED NULL,
            received_at DATETIME NOT NULL,
            note VARCHAR(255) NOT NULL DEFAULT '',
            recorded_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY source_ref (source, source_ref),
            KEY invoice (invoice_id, id),
            KEY subscription (subscription_id, id),
            KEY refund_of (refund_of_payment_id),
            KEY received (received_at)
        ) ENGINE=InnoDB " . $db->charsetCollate()
    );
};
