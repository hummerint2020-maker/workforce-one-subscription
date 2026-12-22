<?php

namespace WfoHq\Provisioning\Infrastructure;

use WfoHq\Platform\Http\ClientIp;
use WfoHq\Platform\Migrations\Migrations;
use WfoHq\Platform\RateLimit\RateLimiter;
use WfoHq\Provisioning\Application\AgentApiService;
use WfoHq\Provisioning\Application\AgentRefused;
use WfoHq\Provisioning\Application\AgentTokenService;
use WfoHq\Provisioning\Application\ProvisioningSettings;
use WfoHq\Provisioning\Domain\AgentToken;

/**
 * The agent's endpoints (docs/tasks/phase-7-provisioning.md §2). Public (no WordPress login), with their own guards in
 * this order: HQ ready and provisioning on, HTTPS, no envelope, body size, the agent token (every refusal looks the
 * same: 401; failures counted per IP, 429 after too many), then a limit per token.
 */
final class AgentController
{
    public const NAMESPACE = 'wfo-hq/v1';
    public const MAX_BODY = 4096;
    public const FAIL_LIMIT = 20;
    public const FAIL_WINDOW = 3600;
    public const TOKEN_LIMIT = 300;
    public const TOKEN_WINDOW = 3600;

    public function __construct(
        private readonly AgentApiService $api,
        private readonly AgentTokenService $tokens,
        private readonly ProvisioningSettings $settings,
        private readonly RateLimiter $limits,
    ) {
    }

    public function registerRoutes(): void
    {
        register_rest_route('wfo-hq/v1', '/agent/jobs', [
            'methods' => 'GET', 'callback' => [$this, 'jobs'], 'permission_callback' => '__return_true',
        ]);
        register_rest_route('wfo-hq/v1', '/agent/jobs/(?P<id>\d+)/claim', [
            'methods' => 'POST', 'callback' => [$this, 'claim'], 'permission_callback' => '__return_true',
        ]);
        register_rest_route('wfo-hq/v1', '/agent/jobs/(?P<id>\d+)/renew', [
            'methods' => 'POST', 'callback' => [$this, 'renew'], 'permission_callback' => '__return_true',
        ]);
        register_rest_route('wfo-hq/v1', '/agent/jobs/(?P<id>\d+)/result', [
            'methods' => 'POST', 'callback' => [$this, 'result'], 'permission_callback' => '__return_true',
        ]);
    }

    public function jobs(\WP_REST_Request $request): \WP_REST_Response
    {
        return $this->guarded($request, function (AgentToken $agent) use ($request): \WP_REST_Response {
            $types = array_values(array_filter(array_map('trim', explode(',', (string) $request->get_param('types')))));
            $job = $this->api->poll($agent, $types === [] ? ['create', 'resend_invite'] : $types);
            return self::ok(['jobs' => $job === null ? [] : [$job]]);
        });
    }

    public function claim(\WP_REST_Request $request): \WP_REST_Response
    {
        return $this->guarded($request, function (AgentToken $agent, array $body) use ($request): \WP_REST_Response {
            return self::ok($this->api->claim($agent, (int) $request->get_param('id'), self::string($body, 'request_id')));
        });
    }

    public function renew(\WP_REST_Request $request): \WP_REST_Response
    {
        return $this->guarded($request, function (AgentToken $agent, array $body) use ($request): \WP_REST_Response {
            return self::ok($this->api->renew($agent, (int) $request->get_param('id'), self::string($body, 'claim_token'), self::string($body, 'trace_id'), self::string($body, 'stage')));
        });
    }

    public function result(\WP_REST_Request $request): \WP_REST_Response
    {
        return $this->guarded($request, function (AgentToken $agent, array $body) use ($request): \WP_REST_Response {
            $outcome = $this->api->report($agent, (int) $request->get_param('id'), $body);
            if (!$outcome['repeat']) {
                // Phase 7.3 listens (the invitation after a site is made); runs after the result's transaction.
                do_action('wfohq_provisioning_finished', $outcome['job']->id, $outcome['job']->companyId);
            }
            return self::ok(['accepted' => true, 'repeat' => $outcome['repeat']]);
        });
    }

    /** @param callable(AgentToken, array<string, mixed>): \WP_REST_Response $work */
    private function guarded(\WP_REST_Request $request, callable $work): \WP_REST_Response
    {
        try {
            if (!Migrations::isCurrent() || !$this->settings->enabled()) {
                return self::error(503, 'provisioning_off', 'Provisioning is not on in HQ.', ['Retry-After' => '300']);
            }
            if (!is_ssl() && !(defined('WFOHQ_AGENT_ALLOW_HTTP') && constant('WFOHQ_AGENT_ALLOW_HTTP') === true)) {
                return self::error(403, 'https_required', 'HTTPS is required.');
            }
            if ($request->get_param('_envelope') !== null || $request->get_param('_method') !== null) {
                return self::error(400, 'request_invalid', 'Envelopes are not supported on this route.');
            }
            $raw = (string) $request->get_body();
            if (strlen($raw) > self::MAX_BODY) {
                return self::error(400, 'request_invalid', 'The request body is too large.');
            }
            $body = [];
            if ($request->get_method() === 'POST') {
                $decoded = json_decode($raw, true, 4);
                if (!is_array($decoded)) {
                    return self::error(400, 'request_invalid', 'The body must be a JSON object.');
                }
                $body = $decoded;
            }
            $ip = ClientIp::get();
            $failBucket = 'agentfail:' . ClientIp::digest($ip['group']);
            $agent = $this->tokens->authenticate(ClientIp::authorization($request), $ip['address']);
            if ($agent === null) {
                if ($this->limits->count($failBucket, self::FAIL_WINDOW) >= self::FAIL_LIMIT) {
                    return self::error(429, 'rate_limited', 'Too many requests.', ['Retry-After' => (string) self::FAIL_WINDOW]);
                }
                $this->limits->hit($failBucket, self::FAIL_WINDOW);
                return self::error(401, 'unauthorized', 'Unauthorized.', ['WWW-Authenticate' => 'Bearer']);
            }
            if ($this->limits->hit('agent:' . substr(hash('sha256', 'agent-token-' . $agent->id), 0, 40), self::TOKEN_WINDOW) > self::TOKEN_LIMIT) {
                return self::error(429, 'rate_limited', 'Too many requests.', ['Retry-After' => '600']);
            }
            $version = substr((string) preg_replace('/[^0-9A-Za-z.+-]/', '', (string) $request->get_header('x_wfo_agent')), 0, 20);
            $this->tokens->touch($agent, $ip['address'], $version);
            return $work($agent, $body);
        } catch (AgentRefused $e) {
            return self::error($e->httpStatus, $e->refusal, $e->getMessage());
        } catch (\Throwable $e) {
            error_log('Workforce One HQ: agent request failed: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return self::error(503, 'unavailable', 'HQ cannot answer right now.', ['Retry-After' => '120']);
        }
    }

    /** @param array<string, mixed> $body */
    private static function string(array $body, string $key): string
    {
        return is_string($body[$key] ?? null) ? (string) $body[$key] : '';
    }

    /** @param array<string, mixed> $data */
    private static function ok(array $data): \WP_REST_Response
    {
        $response = new \WP_REST_Response(['api' => 1] + $data, 200);
        self::secure($response);
        return $response;
    }

    /** @param array<string, string> $headers */
    private static function error(int $status, string $code, string $message, array $headers = []): \WP_REST_Response
    {
        $response = new \WP_REST_Response(['api' => 1, 'code' => $code, 'message' => $message], $status);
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
}
