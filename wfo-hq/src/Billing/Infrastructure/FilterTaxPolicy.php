<?php

namespace WfoHq\Billing\Infrastructure;

use WfoHq\Billing\Application\TaxPolicy;

/** No tax until the accountant answers; a filter can add it later (wfohq_invoice_tax_minor). */
final class FilterTaxPolicy implements TaxPolicy
{
    public function taxMinor(int $subtotalMinor, int $planVersionId): int
    {
        $tax = apply_filters('wfohq_invoice_tax_minor', 0, $subtotalMinor, $planVersionId);
        return is_numeric($tax) ? max(0, min($subtotalMinor, (int) $tax)) : 0;
    }
}
