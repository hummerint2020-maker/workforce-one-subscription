<?php

namespace WfoHq\Licensing\Application;

interface LicensingSettings
{
    /** Days a paid period may stay unpaid before the site turns limited (default 7). */
    public function graceDays(): int;

    /** Days after the period end before a limited site turns blocked (default 30). */
    public function suspendDays(): int;
}
