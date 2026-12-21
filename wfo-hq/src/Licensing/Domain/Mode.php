<?php

namespace WfoHq\Licensing\Domain;

/**
 * What the company site may do (PLAN.md): full; limited (attendance keeps working, admin changes locked);
 * blocked; setup (the site is being prepared).
 */
enum Mode: string
{
    case Full = 'full';
    case Limited = 'limited';
    case Blocked = 'blocked';
    case Setup = 'setup';
}
