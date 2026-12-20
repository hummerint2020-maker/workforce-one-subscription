<?php
/**
 * Plugin Name:       Workforce One HQ
 * Description:       The Workforce One SaaS head office: plans, subscriptions, invoices, licences and new company sites.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Agility
 * License:           Proprietary
 * Text Domain:       wfo-hq
 */

if (!defined('ABSPATH')) {
    exit;
}

// Old syntax only above this check, so an older PHP shows a notice instead of a fatal error.
if (version_compare(PHP_VERSION, '8.1', '<')) {
    add_action('admin_notices', function () {
        echo '<div class="notice notice-error"><p>' . esc_html__('Workforce One HQ needs PHP 8.1 or newer.', 'wfo-hq') . '</p></div>';
    });
    return;
}

define('WFOHQ_VERSION', '0.1.0');
define('WFOHQ_FILE', __FILE__);
define('WFOHQ_DIR', __DIR__);

require_once __DIR__ . '/src/autoload.php';

register_activation_hook(__FILE__, [\WfoHq\Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [\WfoHq\Plugin::class, 'deactivate']);

\WfoHq\Plugin::boot();
