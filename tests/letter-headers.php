<?php

use App\Models\EmployeeSeparation;

if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/vendor/autoload.php';

$_ENV['BASE_URL'] = '/HRM';
$_SESSION['user'] = ['branch_name' => 'Old branch', 'logo_url' => 'old.png'];

function renderLetterView(string $view, array $data, string $style): string
{
    $letterhead = [
        'name' => 'የሥራ ቢሮ', 'alt_name' => 'Labour & Skill Bureau',
        'logo_url' => 'office logo.png', 'letter_header_style' => $style,
    ];
    extract($data, EXTR_SKIP);
    ob_start();
    require dirname(__DIR__) . '/views/' . $view . '.php';
    return ob_get_clean();
}

$separation = [
    'record' => [
        'id' => 'request', 'movement' => 'external', 'status' => 'approved', 'reason' => 'retirement',
        'effective_date' => '2026-03-01', 'registered_date' => '2026-02-20', 'old_position_name' => 'Analyst',
        'employee_name' => 'Example Employee', 'employee_code' => '1234',
    ],
    'formatDate' => static fn (?string $value): string => $value ?? '',
    'reasons' => EmployeeSeparation::REASONS, 'statuses' => EmployeeSeparation::STATUSES,
];
$transfer = $separation;
$transfer['record'] = [
    'movement' => 'internal', 'reason' => 'transfer', 'status' => 'completed',
    'target_position_name' => 'Manager', 'assignment_start_date' => '2024-01-02',
] + $separation['record'];
$benefits = [
    'record' => [
        'employee_uuid' => 'example', 'employee_name' => 'Example Employee', 'position_name' => 'Analyst',
        'effective_date' => '2026-03-01', 'registered_at' => '2026-02-20', 'reason_type' => 'career',
        'amount_change' => '500', 'total_salary' => '4500', 'reason' => 'Promotion',
        'letter_content' => '{"subject":"Saved wording"}',
    ],
];
$warranty = [
    'employee' => ['first_name' => 'Example', 'salary' => 4500],
    'warranty' => ['status' => 'active', 'to_whom' => 'Example Bank'],
];

foreach ([
    ['employee-benefits-letter', $benefits, '', 'Saved wording'],
    ['employee-warranty-letter', $warranty, 'OF/HRD/007', 'Example Bank'],
    ['employee-separation-print', $separation, 'OF/HRD/017', 'የሥራ መልቀቂያ ቅጽ'],
    ['employee-separation-print', $transfer, 'OF/HRD/017', 'የመደብ ሽግግር ማስረጃ'],
] as [$view, $data, $number, $content]) {
    foreach (['iso', 'regional'] as $style) {
        $html = renderLetterView($view, $data, $style);
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NONET);
        $xpath = new DOMXPath($document);
        $meta = $xpath->query('//div[@class="meta-row"]/*');
        if ($meta->length !== 2 || !str_starts_with(trim($meta[0]->textContent), 'ቁጥር')
            || !str_starts_with(trim($meta[1]->textContent), 'ቀን')) {
            throw new RuntimeException("Expected a reference above the date for $view ($style).");
        }
        $references = $xpath->query('//span[contains(@class, "ref-number-field") and @contenteditable="plaintext-only"]');
        if ($references->length !== 1 || $references[0]->textContent !== ''
            || !str_contains($html, '/public/js/letter-reference.js')
            || ($view === 'employee-separation-print' && str_contains($html, $data['record']['id']))) {
            throw new RuntimeException("Expected a blank manual reference for $view ($style).");
        }
        $regional = $style === 'regional';
        $logo = strpos($html, '/HRM/serve-file?file=office+logo.png&amp;type=image');
        $seal = strpos($html, '/HRM/public/images/region-logo.png');
        if (!str_contains($html, $content) || !str_contains($html, 'LABOUR &amp; SKILL BUREAU')
            || !str_contains($html, '/HRM/public/css/letter-header.css')
            || $logo === false || str_contains($html, 'old.png') || str_contains($html, 'OF-HRD-007-frame.png')
            || ($seal !== false) !== $regional || ($regional && $seal >= $logo)
            || str_contains($html, 'class="doc-header"') === $regional
            || ($number !== '' && str_contains($html, $number) === $regional)
            || str_contains($html, 'OF/BH/001')) {
            throw new RuntimeException("Unexpected $style header or missing letter content for $view.");
        }
    }
}
$benefits['record']['letter_content'] = '{"reference":"HRM/24/19"}';
$saved = renderLetterView('employee-benefits-letter', $benefits, 'regional');
if (!str_contains($saved, 'data-letter-field="reference"') || !str_contains($saved, '>HRM/24/19</span>')) {
    throw new RuntimeException('The saved salary letter reference must remain editable.');
}
echo "Branch letter header tests passed.\n";
