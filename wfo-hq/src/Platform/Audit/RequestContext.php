<?php

namespace WfoHq\Platform\Audit;

/**
 * Who is acting and from where. 0 and null mean the system (cron, WP-CLI).
 */
interface RequestContext
{
    public function actorUserId(): int;

    public function ip(): ?string;
}
