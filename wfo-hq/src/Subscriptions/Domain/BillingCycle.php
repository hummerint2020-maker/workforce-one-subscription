<?php

namespace WfoHq\Subscriptions\Domain;

enum BillingCycle: string
{
    case Monthly = 'monthly';
    case Yearly = 'yearly';
}
