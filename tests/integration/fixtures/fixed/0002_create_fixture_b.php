<?php

use WfoHq\Platform\Db\Db;

return static function (Db $db): void {
    $t = $db->table('fixture_b');
    $db->exec("CREATE TABLE IF NOT EXISTS `{$t}` (id INT UNSIGNED NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB");
};
