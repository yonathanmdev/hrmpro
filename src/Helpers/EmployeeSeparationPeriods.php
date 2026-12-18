<?php
// Central Ethiopian fiscal periods, date buckets and display helpers for separation reports, annual leave and date-aware salary calculations.

namespace App\Helpers;

use DateTimeImmutable;
use DateTimeZone;

class EmployeeSeparationPeriods
{
    // Use the shared application date for fiscal-year and effective-date calculations.
    public static function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('today', new DateTimeZone(EthiopianDateHelper::TIME_ZONE));
    }

    // Map the supplied date to its Ethiopian fiscal year.
    public static function fiscalYear(DateTimeImmutable $date): int
    {
        return (int) $date->format('Y') - ($date->format('m-d') < '07-08' ? 8 : 7);
    }

    // Return the Gregorian start and end dates of the selected Ethiopian fiscal year.
    public static function fiscalRange(int $year): array
    {
        $start = self::today()->setDate($year + 7, 7, 8);
        return [$start, $start->modify('+1 year -1 day')];
    }

    // Convert the selected reporting period and anchor into its date range.
    public static function range(string $period, DateTimeImmutable $anchor): array
    {
        if ($period === 'week') {
            $firstDay = $anchor->modify('-' . ((int) $anchor->format('N') - 1) . ' days');
            return [$firstDay, $firstDay->modify('+6 days')];
        }

        if ($period === 'month') {
            $from = self::monthStart($anchor);
            return [$from, self::nextMonth($from)->modify('-1 day')];
        }

        $date = self::ethiopianDate($anchor);
        $yearStart = $anchor->modify('-' . (($date['month'] - 1) * 30 + $date['day'] - 1) . ' days');
        $months = match ($period) {
            'quarter' => 3,
            'half' => 6,
            default => 12,
        };
        $startMonth = intdiv(min($date['month'], 12) - 1, $months) * $months;
        $endMonth = $startMonth + $months;
        $from = $yearStart->modify('+' . ($startMonth * 30) . ' days');
        $next = $endMonth === 12 ? self::monthStart($yearStart->modify('+367 days')) : $yearStart->modify('+' . ($endMonth * 30) . ' days');
        return [$from, $next->modify('-1 day')];
    }

    // Create chronological report buckets for graph aggregation.
    public static function buckets(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $span = (int) $from->diff($to)->days + 1;
        $cursor = $span <= 31 ? $from : self::monthStart($from);
        $buckets = [];
        while ($cursor <= $to) {
            $date = self::ethiopianDate($cursor);
            if ($span <= 31) {
                $next = $cursor->modify('+1 day');
                $label = sprintf('%02d/%02d', $date['day'], $date['month']);
            } elseif ($span <= 370) {
                $next = self::nextMonth($cursor);
                $label = EthiopianDateHelper::getMonthName($date['month']) . ' ' . $date['year'];
            } else {
                $yearStart = $cursor->modify('-' . (($date['month'] - 1) * 30 + $date['day'] - 1) . ' days');
                $yearStep = max(1, (int) ceil($span / (365 * 20)));
                $next = $yearStart;
                for ($offset = 0; $offset < $yearStep; $offset++) {
                    $next = self::monthStart($next->modify('+367 days'));
                }
                $endYear = self::ethiopianDate($next->modify('-1 day'))['year'];
                $label = $date['year'] === $endYear ? (string) $endYear : $date['year'] . '–' . $endYear;
            }
            $buckets[] = [
                'from' => max($cursor, $from)->format('Y-m-d'),
                'to' => min($next->modify('-1 day'), $to)->format('Y-m-d'),
                'label' => $label,
            ];
            $cursor = $next;
        }
        return $buckets;
    }

    public static function formatInputDate(?string $value): string
    {
        $date = EthiopianDateHelper::parseGregorianDate($value);
        if (!$date) {
            return '';
        }
        $eth = self::ethiopianDate($date);
        return sprintf('%02d/%02d/%04d', $eth['day'], $eth['month'], $eth['year']);
    }

    public static function formatDate(?string $value): string
    {
        $label = self::formatInputDate($value);
        return $label !== '' ? $label . ' ዓ.ም.' : '—';
    }

    private static function ethiopianDate(DateTimeImmutable $date): array
    {
        return EthiopianDateHelper::toEthCalendar($date->format('j'), $date->format('n'), $date->format('Y'));
    }

    private static function monthStart(DateTimeImmutable $date): DateTimeImmutable
    {
        return $date->modify('-' . (self::ethiopianDate($date)['day'] - 1) . ' days');
    }

    private static function nextMonth(DateTimeImmutable $start): DateTimeImmutable
    {
        return self::ethiopianDate($start)['month'] === 13
            ? self::monthStart($start->modify('+7 days')) : $start->modify('+30 days');
    }
}
