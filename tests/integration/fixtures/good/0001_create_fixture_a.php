<?php

use WfoHq\Platform\Db\Db;

return static function (Db $db): void {
    $t = $db->table('fixture_a');
    $db->exec("CREATE TABLE IF NOT EXISTS `{$t}` (id INT UNSIGNED NOT NULL AUTO_INCREMENT, PRIMARY KEY (id)) ENGINE=InnoDB");
    $db->exec("INSERT INTO `{$t}` (id) VALUES (1)");
};
