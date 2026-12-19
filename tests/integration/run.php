<?php
/**
 * wp eval-file tests/integration/run.php: every integration script in order, one exit code.
 */

foreach (['activation.php', 'migrations.php', 'audit.php', 'admin_page.php'] as $script) {
    require __DIR__ . '/' . $script;
}
