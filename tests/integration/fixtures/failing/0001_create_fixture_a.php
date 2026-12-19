<?php

use WfoHq\Platform\Db\Db;

// Safe to run twice, like every migration. The option counts runs so the tests can see a rerun.
return static function (Db $db): void {
    $t = $db->table('fixture_a');
    $db->exec("CREATE TABLE IF NOT EXISTS `{$t}` (id INT UNSIGNED NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB");
    $db->exec("INSERT IGNORE INTO `{$t}` (id) VALUES (1)");
    update_option('wfohq_test_runs_0001', (int) get_option('wfohq_test_runs_0001', 0) + 1, false);
};
