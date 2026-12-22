<?php

namespace WfoHq\Billing\Domain;

/** INV-2027-00001: the Cairo year of issue and the next number of that year. */
final class InvoiceNumber
{
    public static function series(\DateTimeImmutable $issuedAt): string
    {
        return $issuedAt->setTimezone(new \DateTimeZone('Africa/Cairo'))->format('Y');
    }

    public static function format(string $series, int $n): string
    {
        if (!preg_match('/^\d{4}$/', $series) || $n < 1) {
            throw new \InvalidArgumentException('Bad invoice series or number.');
        }
        return sprintf('INV-%s-%05d', $series, $n);
    }
}
