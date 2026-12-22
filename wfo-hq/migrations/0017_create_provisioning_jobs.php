<?php
/**
 * 0017: provisioning jobs (phase 7). One row per piece of work for the agent: create a company site, or send the
 * company admin's invitation. open_slot holds "create:<company>" or "invite:<company>" while the job is open and
 * NULL after, so a company never has two open jobs of one type.
 */

use WfoHq\Platform\Db\Db;

if (!defined('ABSPATH')) {
    exit;
}

return static function (Db $db): void {
    $table = $db->table('provisioning_jobs');
    $bin = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$table}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            company_id BIGINT UNSIGNED NOT NULL,
            type VARCHAR(16) NOT NULL,
            status VARCHAR(16) NOT NULL,
            open_slot VARCHAR(48) {$bin} NULL,
            server_code VARCHAR(32) NOT NULL DEFAULT '',
            payload TEXT NOT NULL,
            agent_id BIGINT UNSIGNED NULL,
            claim_token_hash CHAR(64) {$bin} NULL,
            claim_request_id VARCHAR(64) {$bin} NULL,
            trace_id CHAR(32) {$bin} NULL,
            claimed_at DATETIME NULL,
            claim_expires_at DATETIME NULL,
            started_at DATETIME NULL,
            stage VARCHAR(16) NOT NULL DEFAULT '',
            licence_prefix VARCHAR(8) NOT NULL DEFAULT '',
            licence_delivered_at DATETIME NULL,
            licence_revoked_at DATETIME NULL,
            attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            result_code VARCHAR(32) NOT NULL DEFAULT '',
            failed_step VARCHAR(32) NOT NULL DEFAULT '',
            site_url VARCHAR(255) NOT NULL DEFAULT '',
            result_hash CHAR(64) {$bin} NOT NULL DEFAULT '',
            result_at DATETIME NULL,
            finished_at DATETIME NULL,
            review_reason VARCHAR(32) NOT NULL DEFAULT '',
            reviewed_at DATETIME NULL,
            reviewed_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            retry_of BIGINT UNSIGNED NULL,
            queued_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY open_slot (open_slot),
            KEY queue (status, type, id),
            KEY company (company_id, id),
            KEY expiry (status, claim_expires_at)
        ) ENGINE=InnoDB " . $db->charsetCollate()
    );
};
