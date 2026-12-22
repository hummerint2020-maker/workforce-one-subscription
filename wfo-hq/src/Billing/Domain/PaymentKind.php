<?php

namespace WfoHq\Billing\Domain;

enum PaymentKind: string
{
    case Payment = 'payment';
    case Refund = 'refund';
    /** Overpaid money moved off this invoice (negative). */
    case CreditOut = 'credit_out';
    /** Overpaid money from an older invoice used on this one (positive). */
    case CreditIn = 'credit_in';
}
