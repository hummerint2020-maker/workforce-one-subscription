<?php
/**
 * Uninstall keeps every table, option and the wfohq_manage capability (it removes only the scheduled purge): HQ holds money records,
 * and removing the plugin never deletes them. Delete them by hand only after the accountant agrees.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Only the scheduled job goes (nothing would run it any more).
wp_clear_scheduled_hook('wfohq_licensing_purge');
