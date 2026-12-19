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
