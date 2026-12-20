<?php

namespace WfoHq\Plans\Infrastructure;

use WfoHq\Platform\Admin\Menu;
use WfoHq\Platform\Security\Capabilities;
use WfoHq\Plugin;

final class PlansModule
{
    public const PAGE = 'wfo-hq-plans';

    public static function register(Plugin $plugin): void
    {
        $page = new PlansPage($plugin->plans());
        $actions = new PlansActions($plugin->plans());
        add_action('admin_menu', static function () use ($page): void {
            add_submenu_page(Menu::SLUG, __('Plans', 'wfo-hq'), __('Plans', 'wfo-hq'), Capabilities::MANAGE, self::PAGE, [$page, 'render']);
        }, 30);
        foreach (['plan_add', 'plan_update', 'version_add', 'version_update', 'version_retire'] as $action) {
            add_action('admin_post_wfohq_' . $action, [$actions, lcfirst(str_replace('_', '', ucwords($action, '_')))]);
        }
    }
}
