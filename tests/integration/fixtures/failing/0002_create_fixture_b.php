<?php

use WfoHq\Platform\Db\Db;

return static function (Db $db): void {
    throw new \RuntimeException('boom');
};
