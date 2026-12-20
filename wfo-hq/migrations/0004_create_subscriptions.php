<?php
/**
 * 0004: subscriptions and temporary exceptions (overrides).
 * live_company_id is generated from status: the unique key on it lets a company have one live
 * (not cancelled) subscription at most, enforced by the database itself.
 */

use WfoHq\Platform\Db\Db;

if (!defined('ABSPATH')) {
    exit;
}

return static function (Db $db): void {
    $collate = $db->charsetCollate();
    $subscriptions = $db->table('subscriptions');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$subscriptions}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            company_id BIGINT UNSIGNED NOT NULL,
            plan_version_id BIGINT UNSIGNED NOT NULL,
            status VARCHAR(16) NOT NULL,
            billing_cycle VARCHAR(8) NOT NULL,
            period_start DATETIME NULL,
            period_end DATETIME NULL,
            activated_at DATETIME NULL,
            trial_ends_at DATETIME NULL,
            cancel_at_period_end TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            live_company_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(status = 'cancelled', NULL, company_id)) STORED,
            PRIMARY KEY (id),
            UNIQUE KEY one_live (live_company_id),
            KEY company (company_id, id),
            KEY plan_version (plan_version_id),
            KEY status (status)
        ) ENGINE=InnoDB {$collate}"
    );
    $overrides = $db->table('company_overrides');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$overrides}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            company_id BIGINT UNSIGNED NOT NULL,
            ent_key VARCHAR(64) NOT NULL,
            ent_value VARCHAR(32) NOT NULL,
            reason VARCHAR(255) NOT NULL,
            expires_at DATETIME NOT NULL,
            created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            ended_at DATETIME NULL,
            ended_by BIGINT UNSIGNED NULL,
            PRIMARY KEY (id),
            KEY company_active (company_id, ended_at, expires_at)
        ) ENGINE=InnoDB {$collate}"
    );
};
