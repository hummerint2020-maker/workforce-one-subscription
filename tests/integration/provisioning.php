<?php
/**
 * Phase 7.1: agent tokens, provisioning jobs and the agent endpoints (claim, renew, result), with the recovery rules.
 */

use WfoHq\Plugin;
use WfoHq\Provisioning\Infrastructure\ProvisioningSettingsReader;

require_once __DIR__ . '/lib.php';
global $wpdb;
echo "provisioning\n";
$plugin = Plugin::instance();
$owner = (int) get_user_by('login', getenv('WFOHQ_OWNER') ?: 'admin')->ID;
wp_set_current_user($owner);
$p = $wpdb->prefix . 'wfohq_';

// Schema.
foreach (['agent_tokens', 'provisioning_jobs'] as $table) {
    $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $p . $table), ARRAY_A);
    wfohq_same('InnoDB', $status['Engine'] ?? null, "{$table} exists and is InnoDB");
}
$unique = static fn (string $table): array => array_values(array_unique($wpdb->get_col("SHOW INDEX FROM {$p}{$table} WHERE Non_unique = 0", 2))); // phpcs:ignore
wfohq_same(['PRIMARY', 'token_hash'], $unique('agent_tokens'), 'agent_tokens: one row per token hash');
wfohq_same(['PRIMARY', 'open_slot'], $unique('provisioning_jobs'), 'provisioning_jobs: one open job per company and type');
foreach (['0016_create_agent_tokens', '0017_create_provisioning_jobs'] as $file) {
    $migration = require WFOHQ_DIR . '/migrations/' . $file . '.php';
    wfohq_check(wfohq_throws(static fn () => $migration($plugin->db())) === null, $file . ' runs twice');
}

// Leftovers from an earlier run must not be the oldest queued job.
$wpdb->query("UPDATE {$p}provisioning_jobs SET status = 'cancelled', open_slot = NULL WHERE status IN ('queued', 'claimed', 'running')"); // phpcs:ignore

/** @param array<string, mixed>|null $body */
$call = static function (string $method, string $route, ?string $token, ?array $body = null, string $ip = '198.51.100.40'): WP_REST_Response {
    $_SERVER['REMOTE_ADDR'] = $ip;
    $_SERVER['HTTPS'] = 'on';
    $request = new WP_REST_Request($method, '/wfo-hq/v1' . $route);
    if ($token !== null) {
        $request->set_header('Authorization', 'Bearer ' . $token);
    }
    $request->set_header('X-WFO-Agent', '1.0.0-test');
    if ($body !== null) {
        $request->set_header('Content-Type', 'application/json');
        $request->set_body((string) wp_json_encode($body));
    }
    if (str_contains($route, '?')) {
        [, $query] = explode('?', $route, 2);
        parse_str($query, $params);
        $request = new WP_REST_Request($method, '/wfo-hq/v1' . strtok($route, '?'));
        $request->set_query_params($params);
        if ($token !== null) {
            $request->set_header('Authorization', 'Bearer ' . $token);
        }
    }
    $response = rest_ensure_response(rest_do_request($request));
    unset($_SERVER['HTTPS']);
    return $response;
};
$code = static fn (WP_REST_Response $r): array => [$r->get_status(), $r->get_data()['code'] ?? 'ok'];

// Off by default: every agent call gets 503, nothing is written.
delete_option(ProvisioningSettingsReader::ENABLED);
$made = $plugin->agentTokens()->create('IT agent', '', '', 'wfo.example.com');
$token = $made['token'];
wfohq_same([503, 'provisioning_off'], $code($call('GET', '/agent/jobs', $token)), 'provisioning off: 503');
wfohq_same('provisioning.off', wfohq_error_code(static fn () => $plugin->provisioning()->queueCreate(1, 'test')), 'and nothing can be queued');
update_option(ProvisioningSettingsReader::ENABLED, '1');

// Tokens: unknown and revoked look the same.
wfohq_same([401, 'unauthorized'], $code($call('GET', '/agent/jobs', 'wfoa_' . str_repeat('A', 43))), 'an unknown token gets 401');
$old = $plugin->agentTokens()->create('Old agent', '', '', '');
$oldPrefix = substr($old['token'], 0, 13);
$plugin->agentTokens()->revoke($old['id'], $oldPrefix, 'replaced');
wfohq_same([401, 'unauthorized'], $code($call('GET', '/agent/jobs', $old['token'])), 'a revoked token gets 401');
$ipOnly = $plugin->agentTokens()->create('IP agent', '', '203.0.113.99', '');
wfohq_same([401, 'unauthorized'], $code($call('GET', '/agent/jobs', $ipOnly['token'])), 'a token used from another address gets 401');
wfohq_same([200, 'ok'], $code($call('GET', '/agent/jobs', $ipOnly['token'], null, '203.0.113.99')), 'and works from its own address');
wfohq_same(1, wfohq_audit_count('agent.created', 'agent', $made['id']), 'agent.created logged');

// A company and its site job.
[$company] = wfohq_new_company('prov');
$slug = $plugin->companies()->get($company)->slug;
$jobId = $plugin->provisioning()->queueCreate($company, 'integration test');
wfohq_same('provisioning.job_open', wfohq_error_code(static fn () => $plugin->provisioning()->queueCreate($company, 'twice')), 'a second open site job is refused');
$r = $call('GET', '/agent/jobs?types=create,resend_invite', $token);
wfohq_same([$jobId, 'create'], [$r->get_data()['jobs'][0]['id'] ?? null, $r->get_data()['jobs'][0]['type'] ?? null], 'the agent sees the job (id and type only)');
wfohq_check(!isset($r->get_data()['jobs'][0]['payload']), 'with no payload before the claim');

// Claim.
$claim = $call('POST', "/agent/jobs/{$jobId}/claim", $token, ['request_id' => 'req-0001-aaaa']);
$c = $claim->get_data();
wfohq_same(200, $claim->get_status(), 'the claim answers 200');
wfohq_same([$slug, $slug . '@example.com', 'basic'], [$c['payload']['slug'] ?? null, $c['payload']['admin_email'] ?? null, $c['payload']['plan_code'] ?? null], 'with the company data');
wfohq_check(is_string($c['claim_token'] ?? null) && strlen((string) $c['trace_id']) === 32 && is_string($c['licence']['key'] ?? null), 'a claim token, a trace id and a licence key');
wfohq_same('provisioning', $plugin->companies()->get($company)->status->value, 'the company is being provisioned');
$key1 = (string) $c['licence']['key'];
wfohq_check($plugin->licenceCheck()->isActive(\WfoHq\Licensing\Domain\LicenceKey::parseBearer('Bearer ' . $key1)), 'the key given to the agent works');
wfohq_same([409, 'job_taken'], $code($call('POST', "/agent/jobs/{$jobId}/claim", $token, ['request_id' => 'req-0002-bbbb'])), 'a second claim is refused');
$replay = $call('POST', "/agent/jobs/{$jobId}/claim", $token, ['request_id' => 'req-0001-aaaa'])->get_data();
wfohq_same($c['trace_id'], $replay['trace_id'] ?? null, 'a replay of the same claim keeps the trace id');
wfohq_check(!$plugin->licenceCheck()->isActive(\WfoHq\Licensing\Domain\LicenceKey::parseBearer('Bearer ' . $key1)), 'and the first key, which may be lost, stops working');
$claimToken = (string) $replay['claim_token'];
$trace = (string) $replay['trace_id'];

// Renew and result.
wfohq_same([409, 'claim_lost'], $code($call('POST', "/agent/jobs/{$jobId}/renew", $token, ['claim_token' => (string) $c['claim_token'], 'trace_id' => $trace, 'stage' => 'running'])), 'the replaced claim token is refused');
wfohq_same(200, $call('POST', "/agent/jobs/{$jobId}/renew", $token, ['claim_token' => $claimToken, 'trace_id' => $trace, 'stage' => 'running'])->get_status(), 'renew with stage running');
wfohq_same([409, 'job_taken'], $code($call('POST', "/agent/jobs/{$jobId}/claim", $token, ['request_id' => 'req-0001-aaaa'])), 'once started, even a replay cannot claim again');
$result = ['claim_token' => $claimToken, 'trace_id' => $trace, 'result_code' => 'ok', 'failed_step' => '', 'site_url' => 'https://evil.example.com/'];
wfohq_same([422, 'result_invalid'], $code($call('POST', "/agent/jobs/{$jobId}/result", $token, $result)), 'a site address outside the company\'s host is refused');
$result['site_url'] = 'https://' . $slug . '.wfo.example.com/app/?x=1';
wfohq_same([422, 'result_invalid'], $code($call('POST', "/agent/jobs/{$jobId}/result", $token, $result)), 'a site address with a path or query is refused');
$result['site_url'] = 'https://' . strtoupper($slug) . '.wfo.example.com/';
wfohq_same([200, false], [$call('POST', "/agent/jobs/{$jobId}/result", $token, $result)->get_status(), false], 'the result is accepted');
$company1 = $plugin->companies()->get($company);
wfohq_same(['live', 'https://' . $slug . '.wfo.example.com'], [$company1->status->value, $company1->siteUrl], 'the company is live at its address, in one form');
wfohq_same('succeeded', $plugin->provisioning()->find($jobId)->status->value, 'the job succeeded');
wfohq_same(true, $call('POST', "/agent/jobs/{$jobId}/result", $token, $result)->get_data()['repeat'] ?? null, 'the same result again is accepted as a repeat');
$events = wfohq_audit_count('provisioning_job.finished', 'provisioning_job', $jobId);
wfohq_same(1, $events, 'and recorded once');
wfohq_same([409, 'result_conflict'], $code($call('POST', "/agent/jobs/{$jobId}/result", $token, ['result_code' => 'checks_failed', 'failed_step' => 'certificate'] + $result)), 'a different result is refused');

// 7.3: the invitation. Auto-invite off: nothing is queued by itself.
wfohq_same(null, $plugin->provisioning()->autoInviteIfDue($company), 'auto-invite off: no invitation by itself');
update_option(ProvisioningSettingsReader::AUTO_INVITE, '1');
$wpdb->query($wpdb->prepare("UPDATE {$p}licences SET last_check_at = NULL WHERE company_id = %d", $company)); // phpcs:ignore
wfohq_same(null, $plugin->provisioning()->autoInviteIfDue($company), 'auto-invite on, but the site has not checked in yet: none');
$wpdb->query($wpdb->prepare("UPDATE {$p}licences SET last_check_at = %s WHERE company_id = %d", gmdate('Y-m-d H:i:s'), $company)); // phpcs:ignore
$invite = $plugin->provisioning()->autoInviteIfDue($company);
wfohq_check(is_int($invite), 'live and checked in: the invitation is queued by itself');
wfohq_same(null, $plugin->provisioning()->autoInviteIfDue($company), 'and only once');
wfohq_same('provisioning.invite_open', wfohq_error_code(static fn () => $plugin->provisioning()->queueInvite($company, 'twice')), 'a second open invitation is refused');
$ci = $call('POST', "/agent/jobs/{$invite}/claim", $token, ['request_id' => 'req-inv-0001'])->get_data();
wfohq_same([['slug' => $slug], false], [$ci['payload'] ?? null, isset($ci['licence'])], 'the invite claim carries the slug only, and no licence key');
$inv = ['claim_token' => $ci['claim_token'], 'trace_id' => $ci['trace_id'], 'result_code' => 'site_exists', 'failed_step' => '', 'site_url' => ''];
wfohq_same([422, 'result_invalid'], $code($call('POST', "/agent/jobs/{$invite}/result", $token, $inv)), 'a create result code on an invite job is refused');
$inv['result_code'] = 'ok';
wfohq_same(200, $call('POST', "/agent/jobs/{$invite}/result", $token, $inv)->get_status(), 'the invite result is accepted');
wfohq_same(['succeeded', 'sent'], [$plugin->provisioning()->find($invite)->status->value, $plugin->companies()->get($company)->adminInviteStatus], 'invite sent: the company admin now has access');
wfohq_same(1, wfohq_audit_count('company.admin_invited', 'company', $company), 'company.admin_invited logged');
$again = $plugin->provisioning()->queueInvite($company, 'the admin asked for a new link');
$ca = $call('POST', "/agent/jobs/{$again}/claim", $token, ['request_id' => 'req-inv-0002'])->get_data();
$call('POST', "/agent/jobs/{$again}/result", $token, ['claim_token' => $ca['claim_token'], 'trace_id' => $ca['trace_id'], 'result_code' => 'mail_failed', 'failed_step' => 'mail', 'site_url' => '']);
wfohq_same(['failed', 'sent', 'live'], [$plugin->provisioning()->find($again)->status->value, $plugin->companies()->get($company)->adminInviteStatus, $plugin->companies()->get($company)->status->value], 'a failed resend: the job failed, nothing else changes');
wfohq_same(null, $plugin->provisioning()->autoInviteIfDue($company), 'access known: no automatic invitation after that');
[$cp] = wfohq_new_company('prov');
wfohq_same('provisioning.company_not_live', wfohq_error_code(static fn () => $plugin->provisioning()->queueInvite($cp, 'too early')), 'a company without a live site cannot be invited');
$plugin->companies()->changeStatus($cp, 'archived', 'test company');
delete_option(ProvisioningSettingsReader::AUTO_INVITE);

// A claim that runs out before the agent started: back to the queue, the key stops working.
[$c2] = wfohq_new_company('prov');
$job2 = $plugin->provisioning()->queueCreate($c2, 'expiry test');
$k2 = (string) ($call('POST', "/agent/jobs/{$job2}/claim", $token, ['request_id' => 'req-exp-0001'])->get_data()['licence']['key'] ?? '');
$wpdb->query($wpdb->prepare("UPDATE {$p}provisioning_jobs SET claim_expires_at = %s WHERE id = %d", gmdate('Y-m-d H:i:s', time() - 60), $job2)); // phpcs:ignore
$call('GET', '/agent/jobs', $token);
$j2 = $plugin->provisioning()->find($job2);
wfohq_same(['queued', 1, null], [$j2->status->value, $j2->attempts, $j2->agentId], 'not started: the job is queued again');
wfohq_check(!$plugin->licenceCheck()->isActive(\WfoHq\Licensing\Domain\LicenceKey::parseBearer('Bearer ' . $k2)), 'and the key given out was revoked');

// A claim that runs out while running: review; a late result is still taken; then clean up and retry.
$cl = $call('POST', "/agent/jobs/{$job2}/claim", $token, ['request_id' => 'req-exp-0002'])->get_data();
$call('POST', "/agent/jobs/{$job2}/renew", $token, ['claim_token' => $cl['claim_token'], 'trace_id' => $cl['trace_id'], 'stage' => 'running']);
$wpdb->query($wpdb->prepare("UPDATE {$p}provisioning_jobs SET claim_expires_at = %s WHERE id = %d", gmdate('Y-m-d H:i:s', time() - 60), $job2)); // phpcs:ignore
$plugin->agentApi()->sweepExpired(50);
$j2 = $plugin->provisioning()->find($job2);
wfohq_same(['needs_review', 'claim_expired'], [$j2->status->value, $j2->reviewReason], 'started and silent: the job goes to review');
$late = ['claim_token' => $cl['claim_token'], 'trace_id' => $cl['trace_id'], 'result_code' => 'interrupted', 'failed_step' => 'database', 'site_url' => ''];
wfohq_same(200, $call('POST', "/agent/jobs/{$job2}/result", $token, $late)->get_status(), 'the late result of the same claim is accepted');
wfohq_same(['needs_review', 'interrupted', 'failed'], [$plugin->provisioning()->find($job2)->status->value, $plugin->provisioning()->find($job2)->reviewReason, $plugin->companies()->get($c2)->status->value], 'interrupted: review, company failed');
$plugin->companies()->changeStatus($c2, 'pending', 'moved back by hand');
wfohq_same('provisioning.review_first', wfohq_error_code(static fn () => $plugin->provisioning()->queueCreate($c2, 'stale tab')), 'a new site job waits until the stopped one is dealt with');
$retry = $plugin->provisioning()->retryAfterCleanup($job2, 'cleaned on the server');

wfohq_same(['failed', 'pending', 'queued'], [$plugin->provisioning()->find($job2)->status->value, $plugin->companies()->get($c2)->status->value, $plugin->provisioning()->find($retry)->status->value], 'retry: old job closed, company pending, new job queued');
wfohq_same([409, 'result_conflict'], $code($call('POST', "/agent/jobs/{$job2}/result", $token, ['result_code' => 'ok', 'site_url' => 'https://' . $plugin->companies()->get($c2)->slug . '.wfo.example.com'] + $late)), 'the old claim cannot report success afterwards');

// Checks failed: Ahmed looks and marks the site OK.
[$c3] = wfohq_new_company('prov');
$job3 = $plugin->provisioning()->queueCreate($c3, 'review test');
$cl3 = $call('POST', "/agent/jobs/{$job3}/claim", $token, ['request_id' => 'req-rev-0001'])->get_data();
$site3 = 'https://' . $plugin->companies()->get($c3)->slug . '.wfo.example.com';
$call('POST', "/agent/jobs/{$job3}/renew", $token, ['claim_token' => $cl3['claim_token'], 'trace_id' => $cl3['trace_id'], 'stage' => 'running']);
$call('POST', "/agent/jobs/{$job3}/result", $token, ['claim_token' => $cl3['claim_token'], 'trace_id' => $cl3['trace_id'], 'result_code' => 'checks_failed', 'failed_step' => 'certificate', 'site_url' => $site3]);
$plugin->provisioning()->markSiteOk($job3, '', 'certificate fixed by hand');
wfohq_same(['succeeded', 'live'], [$plugin->provisioning()->find($job3)->status->value, $plugin->companies()->get($c3)->status->value], 'marked OK: job done, company live');

// 7.3 through the hooks: a licence check queues the first invitation of a site the agent made (auto-invite on).
update_option(ProvisioningSettingsReader::AUTO_INVITE, '1');
$wpdb->query($wpdb->prepare("UPDATE {$p}licences SET last_check_at = %s WHERE company_id = %d", gmdate('Y-m-d H:i:s'), $c3)); // phpcs:ignore
do_action('wfohq_licence_checked', $c3);
$inv3 = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}provisioning_jobs WHERE company_id = %d AND type = 'resend_invite' AND status = 'queued'", $c3)); // phpcs:ignore
wfohq_check($inv3 > 0, 'a licence check queues the first invitation by itself');
// Suspended or archived after the claim: the renew stops the agent before any email goes out.
$ci3 = $call('POST', "/agent/jobs/{$inv3}/claim", $token, ['request_id' => 'req-inv-0003'])->get_data();
$plugin->companies()->changeStatus($c3, 'archived', 'customer left');
wfohq_same([409, 'claim_lost'], $code($call('POST', "/agent/jobs/{$inv3}/renew", $token, ['claim_token' => $ci3['claim_token'], 'trace_id' => $ci3['trace_id'], 'stage' => 'running'])), 'archived after the claim: the invitation is stopped');
wfohq_same(['cancelled', 'not_sent'], [$plugin->provisioning()->find($inv3)->status->value, $plugin->companies()->get($c3)->adminInviteStatus], 'the job is cancelled, nothing was sent');
// A site made by hand (no site job succeeded): no automatic invitation, its password was handed over another way.
[$ch] = wfohq_new_company('prov');
$plugin->companies()->changeStatus($ch, 'live', 'made by hand', 'https://' . $plugin->companies()->get($ch)->slug . '.wfo.example.com');
$wpdb->query($wpdb->prepare("UPDATE {$p}licences SET last_check_at = %s WHERE company_id = %d", gmdate('Y-m-d H:i:s'), $ch)); // phpcs:ignore
wfohq_same(null, $plugin->provisioning()->autoInviteIfDue($ch), 'a site made by hand gets no automatic invitation');
// Access already confirmed by Ahmed: an invitation sent later changes nothing and logs nothing.
$plugin->companies()->confirmAdminAccess($ch, 'gave the password on the phone');
$ih = $plugin->provisioning()->queueInvite($ch, 'the admin asked for a link');
$cih = $call('POST', "/agent/jobs/{$ih}/claim", $token, ['request_id' => 'req-inv-0004'])->get_data();
$call('POST', "/agent/jobs/{$ih}/result", $token, ['claim_token' => $cih['claim_token'], 'trace_id' => $cih['trace_id'], 'result_code' => 'ok', 'failed_step' => '', 'site_url' => '']);
wfohq_same(['succeeded', 'confirmed', 0], [$plugin->provisioning()->find($ih)->status->value, $plugin->companies()->get($ch)->adminInviteStatus, wfohq_audit_count('company.admin_invited', 'company', $ch)], 'confirmed stays confirmed, no admin_invited row');
$plugin->companies()->changeStatus($ch, 'archived', 'test company');
delete_option(ProvisioningSettingsReader::AUTO_INVITE);

// Cancel before start frees the slot; a company changed by hand cancels its job at claim.
[$c4] = wfohq_new_company('prov');
$job4 = $plugin->provisioning()->queueCreate($c4, 'cancel test');
$plugin->provisioning()->cancel($job4, 'wrong company');
wfohq_check(wfohq_throws(static fn () => $plugin->provisioning()->queueCreate($c4, 'again')) === null, 'after a cancel the site can be queued again');
$open4 = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}provisioning_jobs WHERE company_id = %d AND status = 'queued'", $c4)); // phpcs:ignore
$plugin->companies()->changeStatus($c4, 'archived', 'customer left');
wfohq_same([409, 'company_changed'], $code($call('POST', "/agent/jobs/{$open4}/claim", $token, ['request_id' => 'req-chg-0001'])), 'an archived company\'s job is not handed out');
wfohq_same('cancelled', $plugin->provisioning()->find((int) $open4)->status->value, 'and is cancelled');

// A company changed by hand before the site starts: the renew stops the agent and the key stops working.
[$c5] = wfohq_new_company('prov');
$job5 = $plugin->provisioning()->queueCreate($c5, 'change test');
$cl5 = $call('POST', "/agent/jobs/{$job5}/claim", $token, ['request_id' => 'req-chg-0005'])->get_data();
$plugin->companies()->changeStatus($c5, 'failed', 'customer cancelled');
wfohq_same([409, 'claim_lost'], $code($call('POST', "/agent/jobs/{$job5}/renew", $token, ['claim_token' => $cl5['claim_token'], 'trace_id' => $cl5['trace_id'], 'stage' => 'running'])), 'renew refused: nothing runs');
wfohq_check(!$plugin->licenceCheck()->isActive(\WfoHq\Licensing\Domain\LicenceKey::parseBearer('Bearer ' . $cl5['licence']['key'])), 'and the key given out stops working');

// A job that never started: Close puts the company back to pending; Mark OK is refused.
[$c6] = wfohq_new_company('prov');
$job6 = $plugin->provisioning()->queueCreate($c6, 'retries test');
update_option(ProvisioningSettingsReader::MAX_ATTEMPTS, 1);
$call('POST', "/agent/jobs/{$job6}/claim", $token, ['request_id' => 'req-ret-0006']);
$wpdb->query($wpdb->prepare("UPDATE {$p}provisioning_jobs SET claim_expires_at = %s WHERE id = %d", gmdate('Y-m-d H:i:s', time() - 60), $job6)); // phpcs:ignore
$plugin->agentApi()->sweepExpired(50);
delete_option(ProvisioningSettingsReader::MAX_ATTEMPTS);
wfohq_same(['needs_review', 'claim_retries'], [$plugin->provisioning()->find($job6)->status->value, $plugin->provisioning()->find($job6)->reviewReason], 'too many unused claims: review');
wfohq_same('provisioning.never_started', wfohq_error_code(static fn () => $plugin->provisioning()->markSiteOk($job6, 'https://x.example.com', 'test')), 'a site never started cannot be marked OK');
$plugin->provisioning()->close($job6, 'agent was down');
wfohq_same('pending', $plugin->companies()->get($c6)->status->value, 'closing it puts the company back to pending');

// An agent holding a job is not revoked by accident; an allowed IPv6 is stored in the request's form.
[$c7] = wfohq_new_company('prov');
$job7 = $plugin->provisioning()->queueCreate($c7, 'busy test');
$call('POST', "/agent/jobs/{$job7}/claim", $token, ['request_id' => 'req-busy-007']);
wfohq_same('agent.busy', wfohq_error_code(static fn () => $plugin->agentTokens()->revoke($made['id'], substr($token, 0, 13), 'swap')), 'revoking an agent that holds a job needs "revoke anyway"');
$plugin->provisioning()->cancel($job7, 'done testing');
$v6 = $plugin->agentTokens()->create('IPv6 agent', '', '2001:0DB8:0000::0001', '');
wfohq_same([200, 'ok'], $code($call('GET', '/agent/jobs', $v6['token'], null, '2001:db8::1')), 'an IPv6 address typed in full matches the compressed request address');

// Secrets never reach the audit log.
$details = (string) $wpdb->get_var("SELECT GROUP_CONCAT(details SEPARATOR ' ') FROM (SELECT details FROM {$p}audit_log ORDER BY id DESC LIMIT 200) t"); // phpcs:ignore
wfohq_check(!str_contains($details, $token) && !str_contains($details, $claimToken) && !str_contains($details, $key1), 'tokens and keys are not in the audit log');

// Failures from one address are limited.
for ($i = 0; $i < 21; $i++) {
    $last = $call('GET', '/agent/jobs', 'wfoa_' . str_repeat('B', 43), null, '192.0.2.77');
}
wfohq_same(429, $last->get_status(), 'after 20 failures an address gets 429');

// Only HQ managers reach the forms.
wfohq_die_throws();
$subscriber = wp_insert_user(['user_login' => 'provsub' . wp_generate_password(5, false), 'user_pass' => wp_generate_password(20), 'role' => 'subscriber']);
wp_set_current_user((int) $subscriber);
$_POST = ['name' => 'x', '_wpnonce' => wp_create_nonce('wfohq_agent_create')];
$_REQUEST = $_POST;
$denied = wfohq_throws(static fn () => do_action('admin_post_wfohq_agent_create'));
wfohq_check($denied !== null && str_contains($denied->getMessage(), 'wp_die'), 'a user without wfohq_manage cannot make an agent token');
$_POST = [];
$_REQUEST = [];
wp_delete_user((int) $subscriber);
wp_set_current_user($owner);
delete_option(ProvisioningSettingsReader::ENABLED);
wfohq_finish();
