<?php
/**
 * 0006: the public halves of HQ's licence signing keys. The secret half lives in a file outside WordPress
 * (WFOHQ_SIGNING_KEY_FILE), never in the database.
 */

use WfoHq\Platform\Db\Db;

if (!defined('ABSPATH')) {
    exit;
}

return static function (Db $db): void {
    $table = $db->table('signing_keys');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$table}` (
            kid VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            public_key CHAR(43) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            created_at DATETIME NOT NULL,
            retired_at DATETIME NULL,
            PRIMARY KEY (kid),
            UNIQUE KEY public_key (public_key)
        ) ENGINE=InnoDB " . $db->charsetCollate()
    );
};
