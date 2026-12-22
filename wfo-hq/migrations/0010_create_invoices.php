<?php
/**
 * 0010: invoices (phase 6). One live renewal invoice per period and one live initial invoice per subscription,
 * kept by the database through generated keys that are NULL once an invoice is void.
 */

use WfoHq\Platform\Db\Db;

if (!defined('ABSPATH')) {
    exit;
}

return static function (Db $db): void {
    $table = $db->table('invoices');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$table}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            number VARCHAR(24) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            company_id BIGINT UNSIGNED NOT NULL,
            subscription_id BIGINT UNSIGNED NOT NULL,
            kind VARCHAR(16) NOT NULL,
            plan_version_id BIGINT UNSIGNED NOT NULL,
            billing_cycle VARCHAR(8) NOT NULL,
            covers_start DATETIME NULL,
            covers_end DATETIME NULL,
            subtotal_minor BIGINT UNSIGNED NOT NULL,
            tax_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            amount_minor BIGINT UNSIGNED NOT NULL,
            currency CHAR(3) NOT NULL DEFAULT 'EGP',
            status VARCHAR(8) NOT NULL,
            issued_at DATETIME NOT NULL,
            due_at DATETIME NOT NULL,
            paid_at DATETIME NULL,
            voided_at DATETIME NULL,
            void_reason VARCHAR(255) NOT NULL DEFAULT '',
            renewal_key VARCHAR(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
            renewal_live VARCHAR(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin GENERATED ALWAYS AS (IF(status = 'void', NULL, renewal_key)) STORED,
            initial_live BIGINT UNSIGNED GENERATED ALWAYS AS (IF(kind = 'initial' AND status <> 'void', subscription_id, NULL)) STORED,
            created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY number (number),
            UNIQUE KEY renewal_live (renewal_live),
            UNIQUE KEY initial_live (initial_live),
            KEY renewal_key (renewal_key),
            KEY subscription (subscription_id, id),
            KEY company (company_id, id),
            KEY status_due (status, due_at)
        ) ENGINE=InnoDB " . $db->charsetCollate()
    );
};
