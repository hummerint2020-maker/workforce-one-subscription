<?php

namespace WfoHq\Companies\Domain;

enum CompanyStatus: string
{
    case Pending = 'pending';
    case Provisioning = 'provisioning';
    case Live = 'live';
    case Failed = 'failed';
    case Archived = 'archived';

    /**
     * Moves Ahmed may make by hand (provisioning moves them automatically from phase 7).
     * @return list<self>
     */
    public function manualTargets(): array
    {
        return match ($this) {
            self::Pending => [self::Provisioning, self::Live, self::Failed, self::Archived],
            self::Provisioning => [self::Live, self::Failed],
            self::Failed => [self::Pending, self::Archived],
            self::Live => [self::Archived],
            self::Archived => [],
        };
    }

    public function canMoveTo(self $to): bool
    {
        return in_array($to, $this->manualTargets(), true);
    }
}
