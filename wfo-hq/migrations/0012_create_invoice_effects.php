<?php
/**
 * 0012: what each paid invoice did to its subscription (phase 6). The primary key makes the effect happen once.
 */

use WfoHq\Platform\Db\Db;

if (!defined('ABSPATH')) {
    exit;
}

return static function (Db $db): void {
    $table = $db->table('invoice_effects');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$table}` (
            invoice_id BIGINT UNSIGNED NOT NULL,
            subscription_id BIGINT UNSIGNED NOT NULL,
            effect VARCHAR(16) NOT NULL,
            before_json TEXT NOT NULL,
            after_json TEXT NOT NULL,
            applied_at DATETIME NOT NULL,
            applied_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (invoice_id),
            KEY subscription (subscription_id)
        ) ENGINE=InnoDB " . $db->charsetCollate()
    );
};
