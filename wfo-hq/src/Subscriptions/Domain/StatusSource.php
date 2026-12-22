<?php

namespace WfoHq\Subscriptions\Domain;

/** Who moves a subscription's status: billing (from its coverage) or Ahmed by hand. */
enum StatusSource: string
{
    case Billing = 'billing';
    case Manual = 'manual';
}
