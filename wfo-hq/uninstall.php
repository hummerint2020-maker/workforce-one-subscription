<?php
/**
 * Uninstall keeps every table, option and the wfohq_manage capability: HQ holds money records,
 * and removing the plugin never deletes them. Delete them by hand only after the accountant agrees.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
