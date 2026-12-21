<?php
/**
 * For tests/http_check.sh: a fresh company with a licence key. Prints KEY=, KID= and PUB= lines (test values only).
 */

require_once __DIR__ . '/lib.php';
$plugin = \WfoHq\Plugin::instance();
[$company] = wfohq_new_company('http');
$key = $plugin->licences()->issue($company, 'HTTP test');
$kid = $plugin->signer()->kid();
echo 'KEY=' . $key . "\n";
echo 'KID=' . $kid . "\n";
echo 'PUB=' . $plugin->signingKeys()->find($kid)?->publicKey . "\n";
