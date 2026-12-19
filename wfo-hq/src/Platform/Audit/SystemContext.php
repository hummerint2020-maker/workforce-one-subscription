<?php

namespace WfoHq\Platform\Audit;

/**
 * The system acting on its own (migrations, cron): actor 0, no IP, whoever's request happened to trigger it.
 */
final class SystemContext implements RequestContext
{
    public function actorUserId(): int
    {
        return 0;
    }

    public function ip(): ?string
    {
        return null;
    }
}
