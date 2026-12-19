<?php
/**
 * The forms: no capability or a bad nonce changes nothing; a good request saves and redirects.
 * The pages render for the owner without PHP notices.
 */

use WfoHq\Companies\Infrastructure\CompaniesModule;
use WfoHq\Plans\Infrastructure\PlansModule;
use WfoHq\Plugin;

require_once __DIR__ . '/lib.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
global $wpdb;
echo "admin actions\n";

final class WfohqRedirected extends RuntimeException
{
}
add_filter('wp_redirect', static function (string $location): string {
    throw new WfohqRedirected($location);
}, 1);
wfohq_die_throws();

$owner = (int) get_user_by('login', getenv('WFOHQ_OWNER') ?: 'admin')->ID;
$other = (int) get_user_by('login', getenv('WFOHQ_OTHER_ADMIN') ?: 'admin2')->ID;
$companies = $wpdb->prefix . 'wfohq_companies';
$count = static fn (): int => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$companies}"); // phpcs:ignore

$post = static function (string $action, array $fields, string $nonceAction, ?string $nonce = null): ?Throwable {
    $_POST = $fields + ['action' => $action, '_wpnonce' => $nonce ?? wp_create_nonce($nonceAction), '_wp_http_referer' => '/wp-admin/'];
    $_REQUEST = $_POST;
    $result = wfohq_throws(static fn () => do_action('admin_post_' . $action));
    $_POST = $_REQUEST = [];
    return $result;
};
$version = Plugin::instance()->plans()->selectableVersions()[0]['version']->id;
$fields = static fn (string $slug): array => ['name' => 'Form Co', 'slug' => $slug, 'contact_email' => 'form@example.com', 'plan_version_id' => (string) $version, 'billing_cycle' => 'monthly'];

$before = $count();
wp_set_current_user($other);
$e = $post('wfohq_company_add', $fields('form-' . strtolower(wp_generate_password(6, false))), 'wfohq_company_add');
wfohq_check($e !== null && str_contains($e->getMessage(), 'wp_die'), 'another administrator is refused');
wfohq_same($before, $count(), 'and nothing was saved');

wp_set_current_user($owner);
$e = $post('wfohq_company_add', $fields('form-' . strtolower(wp_generate_password(6, false))), 'wfohq_company_add', 'bad-nonce');
wfohq_check($e !== null && str_contains($e->getMessage(), 'wp_die'), 'a bad nonce is refused');
wfohq_same($before, $count(), 'and nothing was saved');

$slug = 'form-' . strtolower(wp_generate_password(6, false));
$e = $post('wfohq_company_add', $fields($slug), 'wfohq_company_add');
wfohq_check($e instanceof WfohqRedirected && str_contains($e->getMessage(), 'page=' . CompaniesModule::PAGE), 'a good request redirects to the companies list');
wfohq_same($before + 1, $count(), 'and saves the company');
$flash = \WfoHq\Platform\Admin\Flash::take();
wfohq_same('success', $flash['type'] ?? null, 'with a success notice');

$e = $post('wfohq_company_add', $fields($slug), 'wfohq_company_add');
wfohq_check($e instanceof WfohqRedirected && str_contains($e->getMessage(), 'action=add'), 'a refused add goes back to the form');
$flash = \WfoHq\Platform\Admin\Flash::take();
wfohq_check(($flash['type'] ?? '') === 'error' && str_contains($flash['message'] ?? '', $slug) && ($flash['old']['slug'] ?? '') === $slug, 'with the reason and the typed fields');
wfohq_same($before + 1, $count(), 'and saves nothing');

// A refused version form comes back with the owner's ticks, not the defaults.
$planId = Plugin::instance()->plans()->plans()[0]->id;
$e = $post('wfohq_version_add', [
    'plan_id' => (string) $planId, 'copied_from' => '1', 'price_monthly' => '1,500', 'price_yearly' => '0', 'currency' => 'EGP',
    'valid_from' => '2027-01-01T10:00', 'max_employees' => '10', 'max_daily_workers' => '5', 'features_submitted' => '1', 'features' => ['breaks', 'tasks'],
], 'wfohq_version_add_' . $planId);
wfohq_check($e instanceof WfohqRedirected && str_contains($e->getMessage(), 'from=1'), 'a refused version form goes back to the copy it came from');
$flash = \WfoHq\Platform\Admin\Flash::take();
wfohq_same(['error', 'breaks,tasks', '1'], [$flash['type'] ?? null, $flash['old']['features'] ?? null, $flash['old']['features_submitted'] ?? null], 'with the ticked features kept');

// A nonce made for one company does not work for another.
$id = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$companies} WHERE slug = %s", $slug)); // phpcs:ignore
$e = $post('wfohq_company_status', ['company_id' => (string) $id, 'status' => 'failed', 'reason' => 'test'], 'wfohq_company_status_' . ($id + 1000));
wfohq_check($e !== null && str_contains($e->getMessage(), 'wp_die'), "another company's nonce is refused");
wfohq_same('pending', Plugin::instance()->companies()->get($id)?->status->value, 'and the status is unchanged');

// Pages render for the owner.
foreach ([
    [CompaniesModule::PAGE, []],
    [CompaniesModule::PAGE, ['action' => 'add']],
    [CompaniesModule::PAGE, ['company' => $id]],
    [PlansModule::PAGE, []],
    [PlansModule::PAGE, ['plan' => 1]],
    [PlansModule::PAGE, ['plan' => 1, 'action' => 'new-version', 'from' => 1]],
] as [$page, $args]) {
    $_GET = $args + ['page' => $page];
    ob_start();
    $plugin = Plugin::instance();
    if ($page === CompaniesModule::PAGE) {
        (new \WfoHq\Companies\Infrastructure\CompaniesPage($plugin->companies(), $plugin->subscriptions(), $plugin->plans()))->render();
    } else {
        (new \WfoHq\Plans\Infrastructure\PlansPage($plugin->plans()))->render();
    }
    $html = (string) ob_get_clean();
    wfohq_check(str_contains($html, '<div class="wrap">') && !str_contains($html, 'Fatal'), 'page renders: ' . $page . ' ' . http_build_query($args));
}
$_GET = [];

// Another administrator gets 403 on the pages.
wp_set_current_user($other);
$e = wfohq_throws(static function (): void {
    ob_start();
    try {
        $plugin = Plugin::instance();
        (new \WfoHq\Plans\Infrastructure\PlansPage($plugin->plans()))->render();
    } finally {
        ob_end_clean();
    }
});
wfohq_check($e !== null && str_contains($e->getMessage(), 'wp_die'), 'another administrator cannot open the plans page');

wp_set_current_user(0);
wfohq_finish();
