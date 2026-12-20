<?php
/**
 * A tiny assert helper for the integration scripts (run with wp eval-file on WordPress + MySQL).
 */

$GLOBALS['wfohq_failures'] = $GLOBALS['wfohq_failures'] ?? 0;
$GLOBALS['wfohq_checks'] = $GLOBALS['wfohq_checks'] ?? 0;

function wfohq_check(bool $ok, string $what): void
{
    $GLOBALS['wfohq_checks']++;
    if ($ok) {
        echo "  ok   {$what}\n";
        return;
    }
    $GLOBALS['wfohq_failures']++;
    echo "  FAIL {$what}\n";
}

function wfohq_same(mixed $expected, mixed $actual, string $what): void
{
    wfohq_check($expected === $actual, $what . ($expected === $actual ? '' : ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')'));
}

/** Runs $fn and returns the exception it threw, or null. */
function wfohq_throws(callable $fn): ?\Throwable
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return $e;
    }
    return null;
}

function wfohq_finish(): void
{
    $failures = $GLOBALS['wfohq_failures'];
    echo sprintf("%d checks, %d failed\n", $GLOBALS['wfohq_checks'], $failures);
    if ($failures > 0) {
        exit(1);
    }
}

/** wp_die() throws instead of ending the script, so a 403 can be checked. */
function wfohq_die_throws(): void
{
    add_filter('wp_die_handler', static fn () => static function ($message): void {
        throw new \RuntimeException('wp_die: ' . (is_string($message) ? $message : 'error'));
    });
}

/** A fresh company on the first selectable plan version; returns [company id, plan version id]. @return array{int, int} */
function wfohq_new_company(string $prefix = 'it'): array
{
    $plugin = \WfoHq\Plugin::instance();
    $choices = $plugin->plans()->selectableVersions();
    $versionId = $choices[0]['version']->id;
    $slug = $prefix . '-' . strtolower(wp_generate_password(8, false));
    $id = $plugin->companies()->add(\WfoHq\Companies\Domain\NewCompany::from($slug, 'Test ' . $slug, $slug . '@example.com', '', '', ''), $versionId, 'monthly');
    return [$id, $versionId];
}

function wfohq_audit_count(string $action, string $objectType, int|string $objectId): int
{
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}wfohq_audit_log WHERE action = %s AND object_type = %s AND object_id = %s", $action, $objectType, (string) $objectId)); // phpcs:ignore
}

/** The DomainError code a callable throws, or ''. */
function wfohq_error_code(callable $fn): string
{
    $e = wfohq_throws($fn);
    return $e instanceof \WfoHq\Platform\Errors\DomainError ? $e->errorCode : ($e !== null ? get_class($e) . ': ' . $e->getMessage() : '');
}

/**
 * A licence check through the REST server (as a company site would send it).
 *
 * @param array<string, mixed>|string $body
 */
function wfohq_licence_request(?string $authorization, array|string $body, string $ip = '203.0.113.10', bool $https = true): \WP_REST_Response
{
    $_SERVER['REMOTE_ADDR'] = $ip;
    if ($https) {
        $_SERVER['HTTPS'] = 'on';
    } else {
        unset($_SERVER['HTTPS']);
    }
    $request = new \WP_REST_Request('POST', '/wfo-hq/v1/license/check');
    if ($authorization !== null) {
        $request->set_header('Authorization', $authorization);
    }
    $request->set_header('Content-Type', 'application/json');
    $request->set_body(is_string($body) ? $body : (string) wp_json_encode($body));
    $response = rest_ensure_response(rest_do_request($request));
    unset($_SERVER['HTTPS']);
    return $response;
}

/** A check body for $site with a fresh nonce. @return array<string, mixed> */
function wfohq_licence_body(string $site, string $applied = 'none'): array
{
    return ['site' => $site, 'nonce' => \WfoHq\Licensing\Domain\Base64Url::encode(random_bytes(16)), 'plugin_version' => '3.31.196', 'employees' => 7, 'daily_workers' => 2, 'mode_applied' => $applied, 'wp' => '6.9', 'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION];
}

/** The registered public keys, kid => raw bytes. @return array<string, string> */
function wfohq_public_keys(): array
{
    $keys = [];
    foreach (\WfoHq\Plugin::instance()->signingKeys()->all() as $key) {
        $keys[$key->kid] = (string) \WfoHq\Licensing\Domain\Base64Url::decode($key->publicKey);
    }
    return $keys;
}
