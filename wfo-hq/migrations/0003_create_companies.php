<?php
/**
 * 0003: companies (one WordPress site each, on the customers' server).
 */

use WfoHq\Platform\Db\Db;

if (!defined('ABSPATH')) {
    exit;
}

return static function (Db $db): void {
    $table = $db->table('companies');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$table}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            slug VARCHAR(31) NOT NULL,
            name VARCHAR(190) NOT NULL,
            contact_email VARCHAR(190) NOT NULL,
            contact_phone VARCHAR(32) NOT NULL DEFAULT '',
            status VARCHAR(16) NOT NULL DEFAULT 'pending',
            site_url VARCHAR(255) NOT NULL DEFAULT '',
            server_code VARCHAR(32) NOT NULL DEFAULT '',
            admin_invite_status VARCHAR(16) NOT NULL DEFAULT 'not_sent',
            admin_invite_sent_at DATETIME NULL,
            notes TEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY slug (slug),
            KEY status (status, id)
        ) ENGINE=InnoDB " . $db->charsetCollate()
    );
};
