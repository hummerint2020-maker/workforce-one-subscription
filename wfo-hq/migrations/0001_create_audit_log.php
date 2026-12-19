<?php
/**
 * 0001: the audit log. Append-only: nothing in HQ updates or deletes its rows.
 */

use WfoHq\Platform\Db\Db;

if (!defined('ABSPATH')) {
    exit;
}

return static function (Db $db): void {
    $table = $db->table('audit_log');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$table}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            actor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            action VARCHAR(64) NOT NULL,
            object_type VARCHAR(32) NOT NULL,
            object_id VARCHAR(64) NOT NULL DEFAULT '',
            details LONGTEXT NULL,
            ip VARCHAR(45) NULL,
            `at` DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY object (object_type, object_id, id),
            KEY actor (actor_user_id, id),
            KEY at (`at`)
        ) ENGINE=InnoDB " . $db->charsetCollate()
    );
};
