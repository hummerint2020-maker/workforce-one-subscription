<?php
/**
 * The daily purge: checkins older than 90 days and rate windows older than a day; nothing newer.
 */

use WfoHq\Licensing\Application\CheckinsPurgeService;
use WfoHq\Licensing\Infrastructure\PurgeCron;
use WfoHq\Licensing\Infrastructure\WpdbLicenceRepository;
use WfoHq\Platform\Clock\FrozenClock;
use WfoHq\Platform\RateLimit\WpdbRateLimiter;
use WfoHq\Plugin;

require_once __DIR__ . '/lib.php';
global $wpdb;
echo "licence purge\n";
$plugin = Plugin::instance();
$p = $wpdb->prefix . 'wfohq_';
$clock = new FrozenClock('2030-06-01 00:00:00');
$licenceId = 900000 + random_int(1, 99999);
foreach (['2030-02-01 00:00:00', '2030-03-04 00:00:01', '2030-05-31 00:00:00'] as $at) {
    $wpdb->insert($p . 'checkins', ['licence_id' => $licenceId, 'at' => $at, 'mode_sent' => 'full']);
}
$wpdb->insert($p . 'rate_hits', ['bucket' => 'test:old', 'window_start' => strtotime('2030-05-30 00:00:00 UTC'), 'hits' => 3]);
$wpdb->insert($p . 'rate_hits', ['bucket' => 'test:new', 'window_start' => strtotime('2030-05-31 12:00:00 UTC'), 'hits' => 3]);
$result = (new CheckinsPurgeService(new WpdbLicenceRepository($plugin->db()), new WpdbRateLimiter($plugin->db(), $clock), $clock))->purge();
$left = $wpdb->get_col($wpdb->prepare("SELECT at FROM {$p}checkins WHERE licence_id = %d ORDER BY at", $licenceId)); // phpcs:ignore
wfohq_same(['2030-03-04 00:00:01', '2030-05-31 00:00:00'], $left, 'checkins over 90 days old are gone, newer ones stay');
wfohq_check($result['checkins'] >= 1, 'the purge reports what it deleted');
wfohq_same(['test:new'], $wpdb->get_col("SELECT bucket FROM {$p}rate_hits WHERE bucket LIKE 'test:%'"), 'rate windows over a day old are gone'); // phpcs:ignore
$wpdb->query($wpdb->prepare("DELETE FROM {$p}checkins WHERE licence_id = %d", $licenceId)); // phpcs:ignore
$wpdb->query("DELETE FROM {$p}rate_hits WHERE bucket LIKE 'test:%'"); // phpcs:ignore
wfohq_check(wp_next_scheduled(PurgeCron::HOOK) !== false, 'the daily purge is scheduled');
wfohq_finish();
