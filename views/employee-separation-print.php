<?php
// Standalone printable separation form from EmployeeSeparationController::printRequest. Change document layout here; the record is loaded from EmployeeSeparation.
use App\Helpers\EthiopianDateHelper;

$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$display = static fn ($value): string => $value === null || $value === '' ? '—' : (string) $value;
$details = $record['form_details'] ?? [];
$status = $record['status'];
$internal = $record['movement'] === 'internal';
$appliedInternal = $internal && $status === 'completed';
$appliedExternal = !$internal && $status === 'approved';
$title = 'የሥራ መልቀቂያ ቅጽ';
if ($internal) {
    $title = $appliedInternal ? 'የመደብ ሽግግር ማስረጃ' : 'የመደብ ሽግግር ጥያቄ';
}
$reason = $reasons[$record['reason']] ?? $record['reason'];
if (!empty($record['reason_detail'])) {
    $reason .= ' / ' . $record['reason_detail'];
}
$salary = $details['salary'] ?? null;
$leave = $details['unused_leave_days'] ?? null;
$effective = EthiopianDateHelper::parseGregorianDate($record['effective_date']);
$lastDay = $effective?->modify('-1 day')->format('Y-m-d');
$baseUrl = rtrim($_ENV['BASE_URL'], '/');
$fontUrl = $baseUrl . '/public/fonts/abyssinica-sil/AbyssinicaSIL-Regular.ttf';
$effectiveDateLabel = match (true) {
    $appliedInternal => 'ወደ አዲሱ መደብ የተዛወሩበት ቀን',
    $appliedExternal => 'የመልቀቂያ ቀን',
    default => 'የሚፀናበት ቀን',
};
$fields = [
    'የትውልድ ቀን' => $formatDate($details['birth_date'] ?? null),
    'የቅጥር ቀን' => $formatDate($record['hire_date'] ?? null),
    'የቀድሞ የሥራ መደብ' => $record['old_position_name'],
    'ጠቅላላ የወር ደመወዝ' => $salary === null ? null : number_format((float) $salary, 2) . ' ብር',
    'የትምህርት ደረጃ' => $details['level_of_education'] ?? null,
    'የሰለጠኑበት ሙያ' => $details['training_profession'] ?? null,
    'የጡረታ መለያ ቁጥር' => $details['pension_number'] ?? null,
    'የቅጥር ዓይነት' => $details['employment_situation'] ?? null,
    'የዲሲፕሊን እርምጃ' => $details['displin_situation'] ?? null,
    'የመንግሥት ሀብትና ንብረት' => $details['property_clearance'] ?? null,
    'ያልተጠቀሙበት የዓመት ዕረፍት' => $leave === null ? null : $leave . ' ቀናት',
    'ደመወዝ የተከፈለበት የመጨረሻ ቀን' => $formatDate($details['last_salary_paid_through'] ?? null),
    $effectiveDateLabel => $formatDate($record['effective_date']),
];
?>
<!doctype html>
<html lang="am">
<head>
    <link rel="stylesheet" media="screen" href="<?= htmlspecialchars(rtrim($_ENV['BASE_URL'] ?? '', '/') . '/public/plugins/fontawesome-free/css/all.min.css', ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars($baseUrl . '/public/css/letter-header.css?v=3') ?>">
    <script src="<?= htmlspecialchars($baseUrl . '/public/js/letter-reference.js') ?>" defer></script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $escape($title) ?></title>
    <style>
        @font-face {
            font-family: 'Abyssinica Print';
            src: url(<?= json_encode($fontUrl, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) ?>) format('truetype');
        }
        @page { size: A4; margin: 14mm 15mm; }
        body { font: 11pt/1.4 'Abyssinica Print', Nyala, sans-serif; color: #202938; background: #f2f4f7; margin: 0; }
        main { max-width: 180mm; margin: 20px auto; padding: 14mm; background: #fff; box-sizing: content-box; }
        .print-header { margin-bottom: 12px; }
        h1 { font-size: 15pt; text-align: center; margin: 0 0 10px; }
        .signature { display: flex; justify-content: space-between; gap: 14px; }
        .meta-row { font-size: 9.5pt; margin-bottom: 10px; }
        .summary { margin: 0 0 8px; }
        .details { border-collapse: collapse; width: 100%; margin: 8px 0; }
        .details th, .details td { border: 1px solid #c2cad3; padding: 4px 7px; text-align: left; vertical-align: top; overflow-wrap: anywhere; }
        th { width: 47%; background: #f4f6f9; font-weight: normal; }
        tr { break-inside: avoid; }
        .signature { align-items: end; margin-top: 20px; }
        .signature p { margin: 0; }
        .signature-line { border-top: 1px solid; padding-top: 4px; min-width: 50mm; }
        .print-control { margin-bottom: 12px; }
        button { padding: 5px 12px; font: inherit; cursor: pointer; }
        @media screen and (max-width: 700px) {
            main { padding: 6mm; }
            .signature { flex-wrap: wrap; }
        }
        @media print {
            body { background: #fff; }
            main { margin: 0; padding: 0; max-width: none; }
            .print-control { display: none; }
        }
    </style>
</head>
<body>
<main class="fluid-letter">
    <button type="button" class="print-control" id="print-separation"><i class="fas fa-print mr-1" aria-hidden="true"></i> አትም</button>
    <?php
    $letterTitle = $title;
    $documentNumber = 'OF/HRD/017';
    $pageNumber = '1';
    require __DIR__ . '/partials/letter-header.php';
    ?>
    <?php if ($regional): ?>
        <h1><?= $escape($title) ?></h1>
    <?php endif; ?>
    <div class="meta-row">
        <span>ቁጥር: <span class="ref-number-field" contenteditable="plaintext-only" role="textbox" aria-label="የደብዳቤ ቁጥር" spellcheck="false" data-placeholder="_____/_____/___"></span></span>
        <span>ቀን <?= $escape($formatDate($record['decision_date'] ?? $record['registered_date'])) ?></span>
    </div>

    <p class="summary">ለ <strong><?= $escape($record['employee_name']) ?></strong> · <?= $escape($record['employee_code']) ?></p>
    <p class="summary">ምክንያት <?= $escape($reason) ?></p>
    <?php if ($internal): ?>
        <p class="summary"><?= $appliedInternal ? 'አዲሱ የሥራ መደብ' : 'የታቀደው የሥራ መደብ' ?> <?= $escape($record['target_position_name']) ?></p>
        <?php if ($appliedInternal): ?>
            <?php if (!empty($record['applied_employee_code'])): ?>
                <p class="summary">አዲሱ የሠራተኛ መለያ <?= $escape($record['applied_employee_code']) ?></p>
            <?php endif; ?>
            <p class="summary">የቀድሞ መደብ የሥራ ጊዜ <?= $escape($formatDate($record['assignment_start_date'])) ?> እስከ <?= $escape($formatDate($lastDay)) ?></p>
        <?php endif; ?>
    <?php elseif (!empty($record['destination_organization'])): ?>
        <p class="summary">የሚሄዱበት መሥሪያ ቤት <?= $escape($record['destination_organization']) ?></p>
    <?php endif; ?>
    <?php if (!$appliedInternal && !$appliedExternal): ?>
        <p class="summary">የጥያቄው ሁኔታ <strong><?= $escape($statuses[$status] ?? $status) ?></strong></p>
    <?php endif; ?>

    <table class="details" aria-label="የሠራተኛው መረጃ">
        <tbody>
        <?php foreach ($fields as $index => $value): ?>
            <tr><th scope="row"><?= $escape($index) ?></th><td><?= $escape($display($value)) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <?php if ($appliedExternal): ?>
        <p class="summary">ከ<?= $escape($formatDate($record['effective_date'])) ?> ጀምሮ የሥራ አገልግሎቱ ተጠናቋል።</p>
    <?php endif; ?>
    <?php if (!empty($record['decision_note'])): ?>
        <p class="summary">የውሳኔ ማስታወሻ <?= $escape($record['decision_note']) ?></p>
    <?php endif; ?>
    <?php if ($status === 'reopened' && !empty($record['revocation_reason'])): ?>
        <p class="summary">የማጽደቂያ ሽረት ምክንያት <?= $escape($record['revocation_reason']) ?></p>
    <?php endif; ?>
    <footer class="signature">
        <p>አዘጋጅ <?= $escape($record['registered_by_name'] ?? '') ?></p>
        <?php if ($appliedExternal || ($appliedInternal && !empty($record['decided_by']))): ?>
            <p class="signature-line">ያጸደቁ <?= $escape($record['decided_by_name'] ?? '') ?></p>
        <?php endif; ?>
    </footer>
</main>
<script nonce="<?= $escape($GLOBALS['nonce'] ?? '') ?>">
    document.getElementById('print-separation').addEventListener('click', () => window.print());
</script>
</body>
</html>
