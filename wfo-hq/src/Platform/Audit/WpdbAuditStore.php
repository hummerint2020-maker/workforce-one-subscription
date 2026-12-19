<?php

namespace WfoHq\Platform\Audit;

use WfoHq\Platform\Db\Db;

final class WpdbAuditStore implements AuditStore
{
    public function __construct(private readonly Db $db)
    {
    }

    public function insert(array $row): int
    {
        return $this->db->insert(
            $this->db->table('audit_log'),
            $row,
            ['%d', '%s', '%s', '%s', '%s', '%s', '%s']
        );
    }
}
