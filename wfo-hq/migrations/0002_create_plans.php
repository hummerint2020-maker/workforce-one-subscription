<?php
/**
 * 0002: the plan catalog. A plan is a name; its versions carry prices and entitlements.
 */

use WfoHq\Platform\Db\Db;

if (!defined('ABSPATH')) {
    exit;
}

return static function (Db $db): void {
    $collate = $db->charsetCollate();
    $plans = $db->table('plans');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$plans}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            code VARCHAR(32) NOT NULL,
            name_ar VARCHAR(100) NOT NULL,
            name_en VARCHAR(100) NOT NULL,
            is_public TINYINT(1) NOT NULL DEFAULT 0,
            sort INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY code (code),
            KEY sort (sort, id)
        ) ENGINE=InnoDB {$collate}"
    );
    $versions = $db->table('plan_versions');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$versions}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            plan_id BIGINT UNSIGNED NOT NULL,
            version INT UNSIGNED NOT NULL,
            price_monthly_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            price_yearly_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            currency CHAR(3) NOT NULL DEFAULT 'EGP',
            valid_from DATETIME NOT NULL,
            retired_at DATETIME NULL,
            first_used_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY plan_version (plan_id, version)
        ) ENGINE=InnoDB {$collate}"
    );
    $entitlements = $db->table('plan_entitlements');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS `{$entitlements}` (
            plan_version_id BIGINT UNSIGNED NOT NULL,
            ent_key VARCHAR(64) NOT NULL,
            ent_value VARCHAR(32) NOT NULL,
            PRIMARY KEY (plan_version_id, ent_key)
        ) ENGINE=InnoDB {$collate}"
    );
};
