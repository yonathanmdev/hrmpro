<?php
// Default and edited benefit-letter paragraphs, allowed fields and monetary wording; used by EmployeeSalary and employee-benefits-letter.php.

namespace App\Helpers;

use App\Models\EmployeeSalary;
use DomainException;

// Letter wording and amount formatting are shared by the printable view and the model's save action.
final class EmployeeBenefitsLetter
{
    private const LIMITS = [
        'reference' => 120, 'subject' => 300, 'opening' => 1000, 'explanation' => 1500,
        'previous_intro' => 400, 'change_intro' => 400, 'total_intro' => 400,
        'effective_intro' => 400, 'ending' => 700, 'correction' => 1000, 'closing' => 400,
    ];

    // Edit these paragraph templates to change the default text for each reason and correction status.
    public static function defaults(array $record): array
    {
        $voided = !empty($record['voided_at']);
        $corrected = !$voided && !empty($record['updated_at']);
        $direction = self::direction($record);
        $category = EmployeeSalary::REASONS[$record['reason_type']] ?? '';
        $subject = $category . ' የደመወዝ ማሻሻያ ' . ($voided ? 'መሰረዙን ስለማሳወቅ' : 'ስለመሆኑ');
        if ($corrected) {
            $subject = $category . ' የደመወዝ ማስተካከያ መታረሙን ስለማሳወቅ';
        }
        return [
            'reference' => '',
            'subject' => trim($subject),
            'opening' => 'በ',
            'explanation' => 'መደብ ላይ እየሠሩ ሳሉ፣ ' . $category . ' ' . $record['reason'] .
                ($voided ? ' ተብሎ የተመዘገበው ውሳኔ ተሰርዟል።' : ' በተገለጸው ምክንያት የደመወዝዎ ማሻሻያ ተደርጓል።'),
            'previous_intro' => 'ከዚህ በፊት ይከፈልዎት የነበረው የወር ደመወዝ',
            'change_intro' => 'ሲሆን አሁን',
            'total_intro' => $direction === 0 ? 'ጠቅላላ የወር ደመወዝ' : 'በዚሁ መሠረት ጠቅላላ የወር ደመወዝ',
            'effective_intro' => 'ከ',
            'ending' => 'ዓ.ም. ጀምሮ ተፈጻሚ ሆኖ እንዲከፈልዎት ወስነናል።',
            'correction' => !empty($record['correction_reason'])
                ? 'የማስተካከያው ምክንያት፦ ' . $record['correction_reason'] : '',
            'closing' => 'ከሠላምታ ጋር',
        ];
    }

    // Merge previously saved wording with the generated defaults.
    public static function content(array $record): array
    {
        $defaults = self::defaults($record);
        $saved = json_decode($record['letter_content'] ?? '', true);
        return is_array($saved) ? array_replace($defaults, array_intersect_key($saved, $defaults)) : $defaults;
    }

    // Accept only the predefined text fields and enforce their length and encoding limits.
    public static function validate(array $content): array
    {
        $result = [];
        foreach (self::LIMITS as $field => $max) {
            $value = $content[$field] ?? null;
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $max) {
                throw new DomainException('invalid_letter');
            }
            $result[$field] = trim($value);
        }
        if ($result['subject'] === '') {
            throw new DomainException('invalid_letter');
        }
        return $result;
    }

    // Calculate the previous salary, change and total from the recorded amounts.
    // For a voided adjustment the original change is reversed.
    public static function amounts(array $record): array
    {
        $after = (int) round((float) $record['total_salary'] * 100);
        $delta = (int) round((float) $record['amount_change'] * 100);
        if (!empty($record['voided_at'])) {
            $delta = -$delta;
        }
        return [
            'before' => number_format(($after - $delta) / 100, 2),
            'change' => number_format(abs($delta) / 100, 2),
            'action' => match ($delta <=> 0) {
                1 => 'ተጨምሮ',
                -1 => 'ተቀንሶ',
                default => 'በገንዘብ መጠን ለውጥ ሳይኖር',
            },
            'total' => WarrantyLetter::salary($record['total_salary']),
        ];
    }

    private static function direction(array $record): int
    {
        $amount = (float) $record['amount_change'];
        return ($amount <=> 0) * (!empty($record['voided_at']) ? -1 : 1);
    }
}
