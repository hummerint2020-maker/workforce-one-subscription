<?php

namespace WfoHq\Provisioning\Domain;

enum JobStatus: string
{
    case Queued = 'queued';
    case Claimed = 'claimed';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case NeedsReview = 'needs_review';
    case Cancelled = 'cancelled';

    /** Open jobs hold the company's slot for their type. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Queued, self::Claimed, self::Running], true);
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Succeeded, self::Failed, self::Cancelled], true);
    }
}
