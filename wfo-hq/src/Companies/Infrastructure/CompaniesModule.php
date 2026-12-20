<?php

namespace WfoHq\Companies\Infrastructure;

use WfoHq\Platform\Admin\Menu;
use WfoHq\Platform\Security\Capabilities;
use WfoHq\Plugin;

final class CompaniesModule
{
    public const PAGE = 'wfo-hq-companies';

    public static function register(Plugin $plugin): void
    {
        $page = new CompaniesPage($plugin->companies(), $plugin->subscriptions(), $plugin->plans());
        $actions = new CompaniesActions($plugin->companies());
        add_action('admin_menu', static function () use ($page): void {
            add_submenu_page(Menu::SLUG, __('Companies', 'wfo-hq'), __('Companies', 'wfo-hq'), Capabilities::MANAGE, self::PAGE, [$page, 'render']);
        }, 20);
        add_action('admin_post_wfohq_company_add', [$actions, 'companyAdd']);
        add_action('admin_post_wfohq_company_status', [$actions, 'companyStatus']);
    }
}
