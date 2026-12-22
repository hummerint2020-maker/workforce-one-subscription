<?php
/**
 * 0016: agent tokens (phase 7). An agent on the customers' server asks HQ for provisioning jobs with one of these.
 * Only the SHA-256 of the token is kept, and its first 8 characters to recognise it on screen.
 * (No ascii columns: wpdb refuses non-ASCII text in queries on tables that mix character sets.)
 */

use WfoHq\Platform\Db\Db;

if (!defined('ABSPATH')) {
    exit;
}

return static function (Db $db): void {
    $table = $db->table('agent_tokens');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$table}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            token_hash CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            token_prefix CHAR(13) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            server_code VARCHAR(32) NOT NULL DEFAULT '',
            allowed_ip VARCHAR(45) NOT NULL DEFAULT '',
            base_domain VARCHAR(190) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            last_used_at DATETIME NULL,
            last_ip VARCHAR(45) NOT NULL DEFAULT '',
            last_agent_version VARCHAR(20) NOT NULL DEFAULT '',
            revoked_at DATETIME NULL,
            revoked_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            revoke_reason VARCHAR(255) NOT NULL DEFAULT '',
            PRIMARY KEY (id),
            UNIQUE KEY token_hash (token_hash)
        ) ENGINE=InnoDB " . $db->charsetCollate()
    );
};
