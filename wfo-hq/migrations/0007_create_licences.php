<?php
/**
 * 0007: one licence per company. Only the SHA-256 of the key is kept; rotating replaces it in place,
 * so the check history stays with the company.
 */

use WfoHq\Platform\Db\Db;

if (!defined('ABSPATH')) {
    exit;
}

return static function (Db $db): void {
    $table = $db->table('licences');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$table}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            company_id BIGINT UNSIGNED NOT NULL,
            key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            key_prefix CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            site_host VARCHAR(253) NOT NULL DEFAULT '',
            status VARCHAR(16) NOT NULL DEFAULT 'active',
            issued_at DATETIME NOT NULL,
            rotated_at DATETIME NULL,
            revoked_at DATETIME NULL,
            last_check_at DATETIME NULL,
            last_ip VARCHAR(45) NOT NULL DEFAULT '',
            last_plugin_version VARCHAR(40) NOT NULL DEFAULT '',
            last_employees INT UNSIGNED NULL,
            last_daily_workers INT UNSIGNED NULL,
            last_mode_applied VARCHAR(8) NOT NULL DEFAULT '',
            last_mode_applied_at DATETIME NULL,
            last_mode_sent VARCHAR(8) NOT NULL DEFAULT '',
            refused_host VARCHAR(253) NOT NULL DEFAULT '',
            refused_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY company (company_id),
            UNIQUE KEY key_hash (key_hash),
            KEY last_check (last_check_at)
        ) ENGINE=InnoDB " . $db->charsetCollate()
    );
};
