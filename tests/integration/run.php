<?php
/**
 * wp eval-file tests/integration/run.php: every integration script in order, one exit code.
 */

foreach (['activation.php', 'migrations.php', 'audit.php', 'admin_page.php', 'schema_phase2.php', 'companies.php', 'plan_versions.php', 'overrides.php', 'admin_actions.php', 'schema_phase3.php', 'signing_keys.php', 'licences.php', 'licence_check.php', 'licence_purge.php', 'schema_phase6.php', 'billing.php', 'provisioning.php'] as $script) {
    require __DIR__ . '/' . $script;
}
