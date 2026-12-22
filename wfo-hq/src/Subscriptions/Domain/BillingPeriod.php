<?php

namespace WfoHq\Subscriptions\Domain;

/**
 * Billing periods in Cairo time (docs/tasks/phase-6-invoices.md §2). A period starts at 00:00 Cairo on its day and ends,
 * exclusive, at 00:00 Cairo on the same day of the next month (or year). The day of the month (the anchor) is kept,
 * so a period that starts on the 31st ends on the 28th in February and on the 31st again in March.
 * Times go in and come out in UTC.
 */
final class BillingPeriod
{
    public const ZONE = 'Africa/Cairo';

    /**
     * The first period starting on the Cairo day of $instant.
     *
     * @return array{start: \DateTimeImmutable, end: \DateTimeImmutable, anchor: int}
     */
    public static function first(\DateTimeImmutable $instant, BillingCycle $cycle): array
    {
        $local = $instant->setTimezone(new \DateTimeZone(self::ZONE));
        $anchor = (int) $local->format('j');
        $start = self::at((int) $local->format('Y'), (int) $local->format('n'), $anchor);
        return ['start' => $start, 'end' => self::next($start, $anchor, $cycle), 'anchor' => $anchor];
    }

    /** The end of the period that starts at $boundary. */
    public static function next(\DateTimeImmutable $boundary, int $anchor, BillingCycle $cycle): \DateTimeImmutable
    {
        if ($anchor < 1 || $anchor > 31) {
            throw new \InvalidArgumentException('The anchor day must be 1 to 31.');
        }
        $local = $boundary->setTimezone(new \DateTimeZone(self::ZONE));
        $year = (int) $local->format('Y');
        $month = (int) $local->format('n') + ($cycle === BillingCycle::Yearly ? 12 : 1);
        $year += intdiv($month - 1, 12);
        $month = (($month - 1) % 12) + 1;
        return self::at($year, $month, $anchor);
    }

    /** 00:00 Cairo on $day of the month (or its last day), in UTC. */
    private static function at(int $year, int $month, int $day): \DateTimeImmutable
    {
        $zone = new \DateTimeZone(self::ZONE);
        $first = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month), $zone);
        $day = min($day, (int) $first->format('t'));
        // On the day summer time starts, 00:00 does not exist in Cairo: PHP moves it to 01:00, which is still that day.
        $local = new \DateTimeImmutable(sprintf('%04d-%02d-%02d 00:00:00', $year, $month, $day), $zone);
        return $local->setTimezone(new \DateTimeZone('UTC'));
    }
}
