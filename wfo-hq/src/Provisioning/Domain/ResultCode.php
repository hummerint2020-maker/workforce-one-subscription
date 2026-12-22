<?php

namespace WfoHq\Provisioning\Domain;

/** What a result from the agent does (docs/tasks/phase-7-provisioning.md §1). */
final class ResultCode
{
    /** @return JobStatus the job's status after this result */
    public static function jobStatus(JobType $type, string $code): JobStatus
    {
        if ($code === 'ok') {
            return JobStatus::Succeeded;
        }
        if ($type === JobType::Create && in_array($code, ['site_exists', 'script_failed', 'checks_failed', 'interrupted'], true)) {
            return JobStatus::NeedsReview; // a site may be half made: Ahmed looks before anything else happens
        }
        return JobStatus::Failed;
    }

    /** @return string live | failed | '' (leave the company as it is) */
    public static function companyMove(JobType $type, string $code): string
    {
        if ($type !== JobType::Create) {
            return '';
        }
        return $code === 'ok' ? 'live' : 'failed';
    }
}
