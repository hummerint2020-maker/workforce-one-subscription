<?php
/**
 * 0009: fixed-window counters for public endpoints (the licence check first). Buckets hold hashes, never raw values.
 */

use WfoHq\Platform\Db\Db;

if (!defined('ABSPATH')) {
    exit;
}

return static function (Db $db): void {
    $table = $db->table('rate_hits');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$table}` (
            bucket VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            window_start INT UNSIGNED NOT NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (bucket, window_start),
            KEY window_start (window_start)
        ) ENGINE=InnoDB " . $db->charsetCollate()
    );
};
