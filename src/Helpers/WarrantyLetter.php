<?php
// Formats Ethiopian dates, numerical salaries and Amharic money words for printed warranty and benefits letters.

namespace App\Helpers;

final class WarrantyLetter
{
    private const UNITS = ['', 'አንድ', 'ሁለት', 'ሦስት', 'አራት', 'አምስት', 'ስድስት', 'ሰባት', 'ስምንት', 'ዘጠኝ'];
    private const TENS = ['', 'አሥር', 'ሃያ', 'ሠላሳ', 'አርባ', 'ሃምሳ', 'ስልሳ', 'ሰባ', 'ሰማንያ', 'ዘጠና'];

    // Format a Gregorian record date for Ethiopian-calendar printing.
    public static function date(?string $value): string
    {
        $date = EthiopianDateHelper::parseGregorianDate(substr($value ?? '', 0, 10));
        if (!$date) {
            return '';
        }
        $ethiopian = EthiopianDateHelper::toEthCalendar($date->format('j'), $date->format('n'), $date->format('Y'));
        return sprintf('%02d/%02d/%04d', $ethiopian['day'], $ethiopian['month'], $ethiopian['year']);
    }

    // Format the total numeric salary and corresponding Amharic amount in words.
    public static function salary(mixed $value): array
    {
        if (!is_numeric($value) || !is_finite((float) $value) || (float) $value < 0) {
            return ['', ''];
        }
        $cents = (int) round((float) $value * 100);
        $words = self::numberWords(intdiv($cents, 100)) ?: 'ዜሮ';
        if ($cents % 100 !== 0) {
            $words .= ' ከ' . self::numberWords($cents % 100) . ' ሳንቲም';
        }
        return [number_format($cents / 100, 2), $words];
    }

    // Convert the integer portion of the amount to Amharic number words.
    private static function numberWords(int $number): string
    {
        foreach ([1000000000 => 'ቢሊዮን', 1000000 => 'ሚሊዮን', 1000 => 'ሺህ', 100 => 'መቶ'] as $divisor => $label) {
            if ($number >= $divisor) {
                $quantity = intdiv($number, $divisor);
                $prefix = $divisor === 100 && $quantity === 1 ? '' : self::numberWords($quantity) . ' ';
                return rtrim($prefix . $label . ' ' . self::numberWords($number % $divisor));
            }
        }
        if ($number < 10) {
            return self::UNITS[$number];
        }
        $tens = self::TENS[intdiv($number, 10)];
        $unit = $number % 10;
        if ($unit === 0) {
            return $tens;
        }
        return ($number < 20 ? 'አሥራ' : $tens) . ' ' . self::UNITS[$unit];
    }
}
