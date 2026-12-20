<?php
/**
 * Before any signing key exists (CI runs this right after activation): HQ refuses to answer rather than guess.
 */

use WfoHq\Plugin;

require_once __DIR__ . '/lib.php';
echo "licence check without a signing key\n";
$problem = Plugin::instance()->signer()->problem();
wfohq_same('not_configured', $problem?->reason, 'the signer says the key file is not configured');
$response = wfohq_licence_request('Bearer ' . str_repeat('A', 43), wfohq_licence_body('acme.example.com'));
wfohq_same(503, $response->get_status(), 'the check answers 503');
wfohq_same('unavailable', $response->get_data()['code'] ?? null, 'with the code unavailable');
wfohq_same('300', $response->get_headers()['Retry-After'] ?? null, 'and Retry-After');
wfohq_same('no-store', $response->get_headers()['Cache-Control'] ?? null, 'never cached');
wfohq_finish();
