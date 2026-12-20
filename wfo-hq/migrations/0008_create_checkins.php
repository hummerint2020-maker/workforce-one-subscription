<?php
/**
 * 0008: one row per successful licence check (what the company site reported and the mode HQ signed).
 * Kept 90 days (daily purge).
 */

use WfoHq\Platform\Db\Db;

if (!defined('ABSPATH')) {
    exit;
}

return static function (Db $db): void {
    $table = $db->table('checkins');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$table}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            licence_id BIGINT UNSIGNED NOT NULL,
            at DATETIME NOT NULL,
            ip VARCHAR(45) NOT NULL DEFAULT '',
            plugin_version VARCHAR(40) NOT NULL DEFAULT '',
            employees INT UNSIGNED NOT NULL DEFAULT 0,
            daily_workers INT UNSIGNED NOT NULL DEFAULT 0,
            mode_applied VARCHAR(8) NOT NULL DEFAULT '',
            mode_sent VARCHAR(8) NOT NULL DEFAULT '',
            PRIMARY KEY (id),
            KEY licence (licence_id, id),
            KEY at (at)
        ) ENGINE=InnoDB " . $db->charsetCollate()
    );
};
