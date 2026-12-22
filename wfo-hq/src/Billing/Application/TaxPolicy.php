<?php

namespace WfoHq\Billing\Application;

interface TaxPolicy
{
    /** Tax in minor units on a subtotal (0 until the accountant answers). */
    public function taxMinor(int $subtotalMinor, int $planVersionId): int;
}
