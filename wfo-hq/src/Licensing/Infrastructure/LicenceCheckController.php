<?php

namespace WfoHq\Licensing\Infrastructure;

use WfoHq\Licensing\Application\CheckRefused;
use WfoHq\Licensing\Application\CheckService;
use WfoHq\Licensing\Application\SigningUnavailable;
use WfoHq\Licensing\Domain\LicenceKey;
use WfoHq\Platform\Migrations\Migrations;
use WfoHq\Platform\RateLimit\RateLimiter;

/**
 * POST /wp-json/wfo-hq/v1/license/check: public (no WordPress login), protected by its own guards in this order:
 * HQ ready, HTTPS, per-IP limit, body size, key format, per-IP failures, per-key limit, then the key itself.
 * Every refusal of a key looks the same (401), so the answer never tells a wrong key from a revoked one.
 */
final class LicenceCheckController
{
    public const NAMESPACE = 'wfo-hq/v1';
    public const ROUTE = '/license/check';

    public const MAX_BODY = 2048;
    public const IP_LIMIT = 120;
    public const IP_WINDOW = 600;
    public const FAIL_LIMIT = 20;
    public const FAIL_WINDOW = 3600;
    public const KEY_LIMIT = 12;
    public const KEY_WINDOW = 600;

    public function __construct(
        private readonly CheckService $checks,
        private readonly FileSigner $signer,
        private readonly RateLimiter $limits,
    ) {
    }

    public function registerRoute(): void
    {
        register_rest_route(self::NAMESPACE, self::ROUTE, [
            'methods'             => 'POST',
            'callback'            => [$this, 'handle'],
            'permission_callback' => '__return_true',
        ]);
    }

    public function handle(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            return $this->guarded($request);
        } catch (SigningUnavailable $e) {
            return self::unavailable();
        } catch (\Throwable $e) {
            error_log('Workforce One HQ: licence check failed: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return self::unavailable();
        }
    }

    private function guarded(\WP_REST_Request $request): \WP_REST_Response
    {
        if (!Migrations::isCurrent() || $this->signer->problem() !== null) {
            return self::unavailable();
        }
        if (!is_ssl() && !(defined('WFOHQ_LICENCE_ALLOW_HTTP') && constant('WFOHQ_LICENCE_ALLOW_HTTP') === true)) {
            return self::error(403, 'https_required', 'HTTPS is required.');
        }
        $ip = self::clientIp();
        $ipBucket = 'ip:' . self::digest($ip['group']);
        if ($this->limits->hit($ipBucket, self::IP_WINDOW) > self::IP_LIMIT) {
            return self::error(429, 'rate_limited', 'Too many requests.', ['Retry-After' => (string) self::IP_WINDOW]);
        }
        $body = $request->get_body();
        if (strlen($body) > self::MAX_BODY) {
            return self::error(400, 'request_invalid', 'The request body is too large.');
        }
        $failBucket = 'ipfail:' . self::digest($ip['group']);
        $key = LicenceKey::parseBearer(self::authorization($request));
        if ($key === null) {
            $this->limits->hit($failBucket, self::FAIL_WINDOW);
            return self::unauthorized();
        }
        if ($this->limits->count($failBucket, self::FAIL_WINDOW) >= self::FAIL_LIMIT) {
            return self::error(429, 'rate_limited', 'Too many requests.', ['Retry-After' => (string) self::FAIL_WINDOW]);
        }
        if ($this->limits->hit('key:' . substr($key->hash(), 0, 40), self::KEY_WINDOW) > self::KEY_LIMIT) {
            return self::error(429, 'rate_limited', 'Too many requests.', ['Retry-After' => (string) self::KEY_WINDOW]);
        }
        $decoded = json_decode($body, true, 4);
        try {
            $result = $this->checks->check($key, is_array($decoded) ? $decoded : [], $ip['address']);
        } catch (CheckRefused $e) {
            if ($e->refusal === 'unauthorized') {
                $this->limits->hit($failBucket, self::FAIL_WINDOW);
                return self::unauthorized();
            }
            return self::error($e->httpStatus, $e->refusal, $e->getMessage());
        }
        $response = new \WP_REST_Response($result->token, 200);
        self::secure($response);
        $response->header('Content-Type', 'text/plain; charset=utf-8');
        return $response;
    }

    /**
     * rest_pre_serve_request: sends the token as plain text (not a JSON string), so it is exactly the signed bytes.
     *
     * @param bool $served
     * @param mixed $result
     */
    public static function serveRaw($served, $result, \WP_REST_Request $request, \WP_REST_Server $server): bool
    {
        if ($served || !$result instanceof \WP_REST_Response || $request->get_route() !== '/' . self::NAMESPACE . self::ROUTE
            || $result->get_status() !== 200 || !is_string($result->get_data())) {
            return (bool) $served;
        }
        $server->send_header('Content-Type', 'text/plain; charset=utf-8');
        echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a base64url token (A-Z a-z 0-9 _ - .), sent as text/plain.
        return true;
    }

    private static function unauthorized(): \WP_REST_Response
    {
        return self::error(401, 'unauthorized', 'Unauthorized.', ['WWW-Authenticate' => 'Bearer']);
    }

    private static function unavailable(): \WP_REST_Response
    {
        return self::error(503, 'unavailable', 'The licence service is not available right now.', ['Retry-After' => '300']);
    }

    /** @param array<string, string> $headers */
    private static function error(int $status, string $code, string $message, array $headers = []): \WP_REST_Response
    {
        $response = new \WP_REST_Response(['code' => $code, 'message' => $message, 'data' => ['status' => $status]], $status);
        self::secure($response);
        foreach ($headers as $name => $value) {
            $response->header($name, $value);
        }
        return $response;
    }

    private static function secure(\WP_REST_Response $response): void
    {
        $response->header('Cache-Control', 'no-store');
        $response->header('Pragma', 'no-cache');
        $response->header('X-Content-Type-Options', 'nosniff');
    }

    private static function authorization(\WP_REST_Request $request): string
    {
        $header = (string) $request->get_header('authorization');
        if ($header === '' && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            // Some Apache setups pass the header only under this name.
            $header = sanitize_text_field(wp_unslash($_SERVER['REDIRECT_HTTP_AUTHORIZATION']));
        }
        return $header;
    }

    /**
     * REMOTE_ADDR only (no forwarded headers: anyone can write those). IPv6 addresses count per /64.
     *
     * @return array{address: string, group: string}
     */
    private static function clientIp(): array
    {
        $raw = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $ip = filter_var($raw, FILTER_VALIDATE_IP);
        if (!is_string($ip)) {
            return ['address' => '', 'group' => 'unknown'];
        }
        if (str_contains($ip, ':')) {
            $packed = inet_pton($ip);
            return ['address' => $ip, 'group' => $packed !== false ? bin2hex(substr($packed, 0, 8)) . '::/64' : $ip];
        }
        return ['address' => $ip, 'group' => $ip];
    }

    private static function digest(string $value): string
    {
        return substr(hash_hmac('sha256', $value, wp_salt('nonce')), 0, 40);
    }
}
