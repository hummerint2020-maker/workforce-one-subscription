<?php

namespace WfoHq\Billing\Domain;

enum InvoiceKind: string
{
    /** The first period of a new company (or the first paid period after a trial). */
    case Initial = 'initial';
    /** The next period of a running subscription. */
    case Renewal = 'renewal';
}
