<?php
/**
 * POST /wfo-hq/v1/license/check: the signed answer, site binding, refusals and rate limits.
 * Needs a signing key (CI creates one with WP-CLI and sets WFOHQ_SIGNING_KEY_FILE first).
 */

use WfoHq\Licensing\Domain\Base64Url;
use WfoHq\Licensing\Domain\Token;
use WfoHq\Licensing\Infrastructure\LicenceCheckController;
use WfoHq\Platform\Clock\FrozenClock;
use WfoHq\Platform\Migrations\Migrations;
use WfoHq\Platform\RateLimit\WpdbRateLimiter;
use WfoHq\Plugin;

require_once __DIR__ . '/lib.php';
global $wpdb;
echo "licence check\n";
$plugin = Plugin::instance();
$owner = (int) get_user_by('login', getenv('WFOHQ_OWNER') ?: 'admin')->ID;
wp_set_current_user($owner);
$p = $wpdb->prefix . 'wfohq_';
$problem = $plugin->signer()->problem();
wfohq_check($problem === null, 'HQ can sign' . ($problem !== null ? ' (' . $problem->reason . ')' : ''));
if ($problem !== null) {
    wfohq_finish();
    return;
}
$keys = wfohq_public_keys();

// A new company: pending_setup subscription, no site address yet.
[$company] = wfohq_new_company('chk');
$slug = $plugin->companies()->get($company)->slug;
$key = $plugin->licences()->issue($company, 'integration test');
$auth = 'Bearer ' . $key;
$site = $slug . '.example.com';
$body = wfohq_licence_body($site);
$r = wfohq_licence_request($auth, $body, '198.51.100.1');
wfohq_same(200, $r->get_status(), 'a good check answers 200');
wfohq_same('text/plain; charset=utf-8', $r->get_headers()['Content-Type'] ?? null, 'as plain text');
wfohq_same('no-store', $r->get_headers()['Cache-Control'] ?? null, 'never cached');
$token = (string) $r->get_data();
$verified = Token::verify($token, $keys, $site, $body['nonce'], time());
wfohq_check($verified['ok'], 'the token verifies with the registered public key' . ($verified['ok'] ? '' : ' (' . $verified['reason'] . ')'));
$payload = $verified['payload'];
wfohq_same([$plugin->signer()->kid(), $slug, $site, 'setup', 'pending_setup', 'basic'], [$payload['kid'] ?? null, $payload['sub'] ?? null, $payload['site'] ?? null, $payload['mode'] ?? null, $payload['status'] ?? null, $payload['plan'] ?? null], 'kid, company, site, mode setup, status, plan');
wfohq_same(['max_employees' => 25, 'max_daily_workers' => 10], $payload['limits'] ?? null, 'the plan limits');
wfohq_same(35, count(array_filter($payload['features'] ?? [], static fn ($v): bool => $v === true)), 'the 35 features, as booleans');
wfohq_same(7 * 86400, ($payload['exp'] ?? 0) - ($payload['iat'] ?? 0), 'valid for 7 days');
wfohq_same(7 * 86400, \WfoHq\Licensing\Infrastructure\StagingLicence::seconds(), 'not a staging HQ: 7 days, whatever WFOHQ_STAGING_LICENCE_MINUTES says');
$licence = $plugin->licences()->forCompany($company);
wfohq_same($site, $licence?->siteHost, 'the first check binds the licence to its site');
wfohq_same(1, wfohq_audit_count('licence.site_bound', 'licence', (int) $licence?->id), 'licence.site_bound logged');
wfohq_same(['none', 'setup', 7, 2, '198.51.100.1'], [$licence?->lastModeApplied, $licence?->lastModeSent, $licence?->lastEmployees, $licence?->lastDailyWorkers, $licence?->lastIp], 'the licence keeps the last check');
$checks = $plugin->licences()->recentCheckins((int) $licence?->id);
wfohq_same(1, count($checks), 'one checkin row');
wfohq_same(0, (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}audit_log WHERE action LIKE %s AND object_id = %s", 'licence.check%', (string) $licence?->id)), 'checks are not in the audit log'); // phpcs:ignore

// last_mode_applied_at moves only when the reported mode changes.
wfohq_licence_request($auth, wfohq_licence_body($site, 'setup'), '198.51.100.1');
$wpdb->query($wpdb->prepare("UPDATE {$p}licences SET last_mode_applied_at = '2020-01-01 00:00:00' WHERE id = %d", (int) $licence?->id)); // phpcs:ignore
wfohq_licence_request($auth, wfohq_licence_body($site, 'setup'), '198.51.100.1');
wfohq_same('2020-01-01 00:00:00', $wpdb->get_var($wpdb->prepare("SELECT last_mode_applied_at FROM {$p}licences WHERE id = %d", (int) $licence?->id)), 'same mode reported: last_mode_applied_at unchanged'); // phpcs:ignore
wfohq_licence_request($auth, wfohq_licence_body($site, 'full'), '198.51.100.1');
wfohq_check('2020-01-01 00:00:00' !== $wpdb->get_var($wpdb->prepare("SELECT last_mode_applied_at FROM {$p}licences WHERE id = %d", (int) $licence?->id)), 'a new mode reported: it moves'); // phpcs:ignore
wfohq_same(1, wfohq_audit_count('licence.site_bound', 'licence', (int) $licence?->id), 'binding is logged once');

// Another host with the same key: refused, and the panel shows the host.
$before = count($plugin->licences()->recentCheckins((int) $licence?->id, 100));
$r = wfohq_licence_request($auth, wfohq_licence_body('copy.example.net'), '198.51.100.1');
wfohq_same([403, 'site_mismatch'], [$r->get_status(), $r->get_data()['code'] ?? null], 'another site gets 403 site_mismatch');
wfohq_same('copy.example.net', $plugin->licences()->forCompany($company)?->refusedHost, 'the refused host is kept for the panel');
wfohq_same($before, count($plugin->licences()->recentCheckins((int) $licence?->id, 100)), 'a refused check adds no checkin');

// Trial: full now, limited at the trial end.
$sub = $plugin->subscriptions()->liveForCompany($company);
$trialEnds = new DateTimeImmutable('+14 days', new DateTimeZone('UTC'));
$plugin->subscriptions()->changeStatus((int) $sub?->id, 'trial', 'trial for the test', $trialEnds);
$body = wfohq_licence_body($site, 'setup');
$payload = Token::verify((string) wfohq_licence_request($auth, $body, '198.51.100.1')->get_data(), $keys, $site, $body['nonce'], time())['payload'];
wfohq_same(['full', 'trial', 'limited'], [$payload['mode'] ?? null, $payload['status'] ?? null, $payload['next_mode'] ?? null], 'trial: full, then limited');
wfohq_same(intdiv($trialEnds->getTimestamp(), 60), intdiv((int) ($payload['next_at'] ?? 0), 60), 'next_at is the trial end');

// Every refused key looks the same.
$other = wfohq_new_company('chk2')[0];
$revokedKey = $plugin->licences()->issue($other, 'to revoke');
$plugin->licences()->revoke($other, substr($revokedKey, 0, 8), 'revoked for the test');
$answers = [];
$failIp = sprintf('2001:db8:%x:%x::2', random_int(1, 0xffff), random_int(1, 0xfffe)); // its own /64 each run
foreach (['unknown' => 'Bearer ' . Base64Url::encode(random_bytes(32)), 'revoked' => 'Bearer ' . $revokedKey, 'malformed' => 'Bearer abc', 'basic' => 'Basic dXNlcjpwYXNz', 'missing' => null] as $case => $header) {
    $r = wfohq_licence_request($header, wfohq_licence_body($site), $failIp);
    $answers[$case] = $r->get_status() . ' ' . wp_json_encode($r->get_data()) . ' ' . ($r->get_headers()['WWW-Authenticate'] ?? '');
}
wfohq_same(['401 {"code":"unauthorized","message":"Unauthorized.","data":{"status":401}} Bearer'], array_values(array_unique($answers)), 'unknown, revoked, malformed, wrong scheme and missing keys get the same 401');

// Bad requests.
$bad = wfohq_licence_body($site);
$bad['employees'] = '7';
$r = wfohq_licence_request($auth, $bad, '198.51.100.3');
wfohq_same([400, 'request_invalid'], [$r->get_status(), $r->get_data()['code'] ?? null], 'a bad field gets 400 request_invalid');
$r = wfohq_licence_request($auth, 'not json', '198.51.100.3');
wfohq_same([400, 'rest_invalid_json'], [$r->get_status(), $r->get_data()['code'] ?? null], 'a body that is not JSON gets 400 (from WordPress, before the check runs)');
$big = wfohq_licence_body($site);
$big['padding'] = str_repeat('x', 2048);
$r = wfohq_licence_request($auth, $big, '198.51.100.3');
wfohq_same([400, 'request_invalid', 'The request body is too large.'], [$r->get_status(), $r->get_data()['code'] ?? null, $r->get_data()['message'] ?? null], 'valid JSON over 2 KB gets 400 request_invalid');
if (defined('WFOHQ_LICENCE_ALLOW_HTTP')) {
    wfohq_check(false, 'WFOHQ_LICENCE_ALLOW_HTTP must not be set while the integration tests run');
} else {
    $r = wfohq_licence_request($auth, wfohq_licence_body($site), '198.51.100.3', false);
    wfohq_same([403, 'https_required'], [$r->get_status(), $r->get_data()['code'] ?? null], 'plain HTTP gets 403 https_required');
}
update_option(Migrations::VERSION_OPTION, Migrations::LATEST - 1);
$r = wfohq_licence_request($auth, wfohq_licence_body($site), '198.51.100.3');
update_option(Migrations::VERSION_OPTION, Migrations::LATEST);
wfohq_same(503, $r->get_status(), 'a database behind the code gets 503');

// A company with a site address: the licence follows that host without binding.
[$live] = wfohq_new_company('live');
$plugin->companies()->changeStatus($live, 'live', 'site is up', 'https://Live-Site.example.org/');
$liveKey = $plugin->licences()->issue($live, 'live site');
wfohq_same(403, wfohq_licence_request('Bearer ' . $liveKey, wfohq_licence_body('other.example.org'), '198.51.100.4')->get_status(), 'a host other than the company site is refused');
wfohq_same(200, wfohq_licence_request('Bearer ' . $liveKey, wfohq_licence_body('live-site.example.org'), '198.51.100.4')->get_status(), 'the company site host is accepted');
wfohq_same('', $plugin->licences()->forCompany($live)?->siteHost, 'and nothing is bound (it follows the company address)');

// An archived company still gets a signed answer: blocked.
$plugin->companies()->changeStatus($live, 'archived', 'customer left');
$body = wfohq_licence_body('live-site.example.org');
$payload = Token::verify((string) wfohq_licence_request('Bearer ' . $liveKey, $body, '198.51.100.4')->get_data(), $keys, 'live-site.example.org', $body['nonce'], time())['payload'];
wfohq_same(['blocked', 'none'], [$payload['mode'] ?? null, $payload['status'] ?? null], 'archived company: signed blocked');

// The raw body: the token itself, not a JSON string (a server that sends no real headers from the command line).
$server = new class () extends WP_REST_Server {
    public function send_header($key, $value) // phpcs:ignore
    {
    }
};
$response = new WP_REST_Response('aaa.bbb', 200);
ob_start();
$served = LicenceCheckController::serveRaw(false, $response, new WP_REST_Request('POST', '/wfo-hq/v1/license/check'), $server);
$out = ob_get_clean();
wfohq_same([true, 'aaa.bbb'], [$served, $out], 'a 200 is sent as the bare token');
wfohq_same(false, LicenceCheckController::serveRaw(false, new WP_REST_Response(['code' => 'x'], 401), new WP_REST_Request('POST', '/wfo-hq/v1/license/check'), $server), 'errors stay JSON');
wfohq_same(false, LicenceCheckController::serveRaw(false, $response, new WP_REST_Request('GET', '/wp/v2/posts'), $server), 'other routes are untouched');

// Rate limits, on a clock the test holds still (a real window could end mid-test).
$clock = new FrozenClock(gmdate('Y-m-d H:i:s'));
$controller = new LicenceCheckController($plugin->licenceCheck(), $plugin->signer(), new WpdbRateLimiter($plugin->db(), $clock));
$call = static function (?string $authorization, array|string $body, string $ip) use ($controller): WP_REST_Response {
    $_SERVER['REMOTE_ADDR'] = $ip;
    $_SERVER['HTTPS'] = 'on';
    $request = new WP_REST_Request('POST', '/wfo-hq/v1/license/check');
    if ($authorization !== null) {
        $request->set_header('Authorization', $authorization);
    }
    $request->set_body(is_string($body) ? $body : (string) wp_json_encode($body));
    $response = $controller->handle($request);
    unset($_SERVER['HTTPS']);
    return $response;
};
[$limited] = wfohq_new_company('rate');
$rateKey = 'Bearer ' . $plugin->licences()->issue($limited, 'rate test');
$codes = [];
for ($i = 0; $i < 13; $i++) {
    $codes[] = $call($rateKey, wfohq_licence_body('rate.example.com'), '192.0.2.10')->get_status();
}
wfohq_same(array_merge(array_fill(0, 12, 200), [429]), $codes, 'one key: 12 checks in 10 minutes, then 429');
wfohq_same('600', $call($rateKey, wfohq_licence_body('rate.example.com'), '192.0.2.10')->get_headers()['Retry-After'] ?? null, 'with Retry-After');

// A /64 of its own for each run (an earlier run in the same hour must not count).
$net = sprintf('2001:db8:%x:%x', random_int(1, 0xffff), random_int(1, 0xfffe));
$fails = [];
for ($i = 0; $i < 20; $i++) {
    $fails[] = $call('Bearer ' . Base64Url::encode(random_bytes(32)), wfohq_licence_body('x.example.com'), $i % 2 === 0 ? $net . '::1' : $net . ':ffff::9')->get_status();
}
wfohq_same(array_fill(0, 20, 401), $fails, '20 wrong keys from one IPv6 /64 get 401');
wfohq_same(429, $call('Bearer ' . Base64Url::encode(random_bytes(32)), wfohq_licence_body('x.example.com'), $net . '::abcd')->get_status(), 'the 21st wrong key from that /64 gets 429');
wfohq_same(429, $call('Bearer abc', '{}', $net . '::abcd')->get_status(), 'so does a malformed key');
$hitsBefore = (int) $wpdb->get_var("SELECT COALESCE(SUM(hits), 0) FROM {$p}rate_hits"); // phpcs:ignore
$call('Bearer ' . Base64Url::encode(random_bytes(32)), '{}', $net . '::abcd');
wfohq_same($hitsBefore, (int) $wpdb->get_var("SELECT COALESCE(SUM(hits), 0) FROM {$p}rate_hits"), 'a refused IP writes nothing more'); // phpcs:ignore
wfohq_same(200, $call('Bearer ' . $key, wfohq_licence_body($site), $net . '::abcd')->get_status(), 'a good key from that /64 still works (sites share one server address)');
wfohq_same(401, $call('Bearer ' . Base64Url::encode(random_bytes(32)), wfohq_licence_body('x.example.com'), '2001:db8:0:ffff::1')->get_status(), 'the next /64 is not affected');
$clock->set($clock->now()->modify('+61 minutes')->format('Y-m-d H:i:s'));
wfohq_same(401, $call('Bearer abc', '{}', $net . '::1')->get_status(), 'an hour later the /64 may try again');

$_SERVER['REMOTE_ADDR'] = '::ffff:192.0.2.7';
$mapped = LicenceCheckController::clientIp();
$_SERVER['REMOTE_ADDR'] = '::ffff:198.51.100.7';
wfohq_same(['192.0.2.7', '192.0.2.7', '198.51.100.7'], [$mapped['address'], $mapped['group'], LicenceCheckController::clientIp()['group']], 'IPv4 clients seen as ::ffff:a.b.c.d count as their own IPv4 address');

// A rotate or revoke that commits while a check runs wins: the check re-reads the row under lock.
$repo = new \WfoHq\Licensing\Infrastructure\WpdbLicenceRepository($plugin->db());
$rateLicence = $plugin->licences()->forCompany($limited);
$rateHash = \WfoHq\Licensing\Domain\LicenceKey::parseBearer($rateKey)?->hash();
wfohq_same(true, $plugin->transaction()->run(static fn (): bool => $repo->lockActive((int) $rateLicence?->id, (string) $rateHash)), 'the current key passes the locked re-read');
$plugin->licences()->rotate($limited, (string) $rateLicence?->keyPrefix, 'rotated during a check');
wfohq_same(false, $plugin->transaction()->run(static fn (): bool => $repo->lockActive((int) $rateLicence?->id, (string) $rateHash)), 'the old key fails it after a rotate');

// Every bucket is a prefix and a 40-character hash (a hash can contain "db8" by chance, so match the shape, not words).
$raw = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}rate_hits WHERE bucket NOT REGEXP '^[a-z]+:[0-9a-f]{40}$'"); // phpcs:ignore
wfohq_same(0, $raw, 'rate buckets hold hashes, not addresses');

unset($_SERVER['REMOTE_ADDR']);
wp_set_current_user(0);
// A staging HQ with short licences (PLAN.md 9.3): the same check, signed for 10 minutes.
$short = new \WfoHq\Licensing\Application\CheckService(new \WfoHq\Licensing\Infrastructure\WpdbLicenceRepository($plugin->db()), $plugin->companies(), $plugin->licenceStates(), $plugin->signer(), $plugin->transaction(), $plugin->audit(), $plugin->clock(), 600);
[$shortCompany] = wfohq_new_company('chkshort');
$shortSite = $plugin->companies()->get($shortCompany)->slug . '.example.com';
$shortKey = 'Bearer ' . $plugin->licences()->issue($shortCompany, 'integration test');
$shortBody = wfohq_licence_body($shortSite);
$shortResult = $short->check(\WfoHq\Licensing\Domain\LicenceKey::parseBearer($shortKey), $shortBody, '198.51.100.1');
$shortVerified = Token::verify($shortResult->token, $keys, $shortSite, $shortBody['nonce'], time());
wfohq_same(600, $shortVerified['ok'] ? ($shortVerified['payload']['exp'] - $shortVerified['payload']['iat']) : null, 'a staging HQ with short licences signs them for its minutes');
wfohq_finish();
