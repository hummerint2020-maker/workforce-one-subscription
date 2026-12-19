<?php
/**
 * The HQ menu and page: the owner sees it, another administrator gets 403, notices render without warnings.
 */

use WfoHq\Platform\Admin\Menu;
use WfoHq\Platform\Admin\Notices;

require_once __DIR__ . '/lib.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
echo "admin page\n";

$owner = get_user_by('login', getenv('WFOHQ_OWNER') ?: 'admin');
$other = get_user_by('login', getenv('WFOHQ_OTHER_ADMIN') ?: 'admin2');

wp_set_current_user($owner->ID);
Menu::register();
global $menu;
$item = null;
foreach ((array) $menu as $entry) {
    if (($entry[2] ?? '') === Menu::SLUG) {
        $item = $entry;
    }
}
wfohq_check($item !== null, 'the HQ menu is registered');
wfohq_same('wfohq_manage', $item[1] ?? null, 'the menu needs wfohq_manage (WordPress hides it from everyone else)');
ob_start();
Menu::render();
Notices::render();
$html = (string) ob_get_clean();
wfohq_check(str_contains($html, 'Workforce One HQ') && str_contains($html, 'Database version'), 'the page renders the database version');
wfohq_check(!str_contains($html, 'notice-error'), 'no error notice when healthy');

wp_set_current_user($other->ID);
wfohq_check(!current_user_can($item[1] ?? 'wfohq_manage'), 'another administrator lacks the menu capability');
wfohq_die_throws();
$e = wfohq_throws(static function (): void {
    ob_start();
    try {
        Menu::render();
    } finally {
        ob_end_clean();
    }
});
wfohq_check($e !== null && str_contains($e->getMessage(), 'wp_die'), 'opening the page directly is refused');
ob_start();
Notices::render();
wfohq_same('', trim((string) ob_get_clean()), 'no "nobody can open HQ" notice while the owner holds the capability');

wp_set_current_user(0);
wfohq_finish();
