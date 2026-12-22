<?php
/**
 * 0013: invoice number counters, one row per Cairo year (phase 6). Locked while an invoice is issued, so numbers have no gaps.
 */

use WfoHq\Platform\Db\Db;

if (!defined('ABSPATH')) {
    exit;
}

return static function (Db $db): void {
    $table = $db->table('invoice_counters');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$table}` (
            series VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            last_number BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (series)
        ) ENGINE=InnoDB " . $db->charsetCollate()
    );
};
