<?php

namespace WfoHq\Platform\Audit;

/**
 * Where audit entries are kept. Append-only by design: there is no update or delete.
 */
interface AuditStore
{
    /**
     * @param array{actor_user_id: int, action: string, object_type: string, object_id: string, details: string|null, ip: string|null, at: string} $row
     * @return int the new entry's id
     */
    public function insert(array $row): int;
}
