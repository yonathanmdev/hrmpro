<?php
// WarrantyController::showWarrantyLetter loads verified employee, guarantee and salary information for this printable letter; employee-warranty-letter.js handles print controls.
use App\Helpers\WarrantyLetter;

$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$field = static fn ($value, string $blank): string => $escape(trim((string) $value) !== '' ? $value : $blank);
$inlineField = static fn ($value, string $blank, string $after = ' '): string =>
    trim((string) $value) === '' ? $blank : ' ' . $escape($value) . $after;
$baseUrl = rtrim($_ENV['BASE_URL'], '/');
$frameUrl = $baseUrl . '/public/images/OF-HRD-007-frame.png';
$fontUrl = $baseUrl . '/public/fonts/abyssinica-sil/AbyssinicaSIL-Regular.ttf';
$employeeName = trim(implode(' ', array_filter([
    $employee['first_name'] ?? '', $employee['father_name'] ?? '', $employee['g_father_name'] ?? '',
])));
$applicationDate = WarrantyLetter::date($warranty['created_at'] ?? null);
$issueDate = WarrantyLetter::date($warranty['file_attached_at'] ?? null) ?: $applicationDate;
[$salary, $salaryWords] = WarrantyLetter::salary($employee['salary'] ?? null);
$backUrl = $baseUrl . (($warranty['status'] ?? '') === 'active' ? '/employee-has-warranty' : '/employee-warranty');
?>
<!doctype html>
<html lang="am">
<head>
    <link rel="stylesheet" media="screen" href="<?= htmlspecialchars(rtrim($_ENV['BASE_URL'] ?? '', '/') . '/public/plugins/fontawesome-free/css/all.min.css', ENT_QUOTES, 'UTF-8') ?>">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ዋስትና ቅጽ · OF/HRD/007</title>
    <style>
        @font-face {
            font-family: 'Warranty Ethiopic';
            src: local('Visual Geez Unicode'), local('VGUnicode'), url('<?= $escape($fontUrl) ?>') format('truetype');
        }
        *, *::before, *::after { box-sizing: border-box; }
        html, body { margin: 0; }
        body { background: #e5e7eb; }
        .warranty-tools {
            position: sticky;
            top: 0;
            z-index: 2;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px 16px;
            width: min(100%, 612pt);
            margin: auto;
            padding: 12px;
            background: #e5e7eb;
            font-family: 'Warranty Ethiopic', sans-serif;
        }
        .warranty-tools a, .warranty-tools button {
            padding: 8px 15px;
            border: 1px solid #183653;
            border-radius: 5px;
            color: #183653;
            background: #fff;
            font: inherit;
            text-decoration: none;
            cursor: pointer;
        }
        .warranty-tools button {
            color: #fff;
            background: #183653;
        }
        .warranty-tools button:disabled { opacity: .6; cursor: wait; }
        .warranty-tools p { flex-basis: 100%; margin: 0; font-size: 13px; }
        .warranty-tools .verification-note { color: #6f3812; }
        .warranty-preview { width: min(100%, 612pt); margin: 12px auto 30px; overflow-x: auto; }
        .warranty-paper {
            position: relative;
            width: 612pt;
            height: 792pt;
            background: #fff;
            color: #000;
            font: 12pt/21.9pt 'Warranty Ethiopic', serif;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .warranty-frame {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
        }
        .warranty-reference, .warranty-date {
            position: absolute;
            z-index: 1;
            font-weight: bold;
            text-align: right;
        }
        .warranty-reference { top: 122.8pt; right: 36pt; }
        .warranty-date { top: 144.8pt; right: 108pt; }
        .reference-number {
            display: inline-block;
            min-width: 129pt;
            max-width: 300pt;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            vertical-align: bottom;
        }
        .reference-number:empty::before { content: attr(data-placeholder); }
        .warranty-letter-body {
            position: absolute;
            top: 192.4pt;
            bottom: 82pt;
            left: 36pt;
            right: 36pt;
            overflow-wrap: anywhere;
        }
        .warranty-letter-flow { display: flow-root; }
        .warranty-letter-body p { margin: 0; }
        .warranty-recipient, .warranty-city, .warranty-subject { font-weight: bold; }
        .warranty-letter-body .warranty-city { margin-top: .7pt; }
        .warranty-letter-body .warranty-subject { margin: 17pt 0 10.7pt 54.86pt; }
        .warranty-paragraph { min-height: 65.7pt; text-align: justify; }
        .warranty-letter-body .warranty-paragraph + .warranty-paragraph { margin-top: 9.06pt; }
        .warranty-letter-body .warranty-closing { margin-top: 31.8pt; text-align: right; }
        @page { size: Letter portrait; margin: 0; }
        @media print {
            body { background: #fff; }
            .warranty-tools { display: none; }
            .warranty-preview { width: 612pt; margin: 0; overflow: visible; }
            .warranty-paper { break-inside: avoid; }
        }
    </style>
    <script src="<?= $escape($baseUrl . '/public/js/employee-warranty-letter.js') ?>" defer></script>
</head>
<body>
    <nav class="warranty-tools" aria-label="የዋስትና ደብዳቤ ተግባሮች">
        <a href="<?= $escape($backUrl) ?>">ወደ ዋስትና መዝገብ</a>
        <button type="button" id="print-warranty-letter" disabled><i class="fas fa-print mr-1" aria-hidden="true"></i> አትም / PDF አስቀምጥ</button>
        <p>የደብዳቤ ቁጥር በቅጹ ላይ ይጻፉ። PDF ለማስቀመጥ በማተሚያ መስኮቱ ላይ <b>Save as PDF</b> ይምረጡ።</p>
        <?php if (!empty($warranty['has_prior_warranty'])): ?>
            <p class="verification-note" role="note">ለዚህ ሠራተኛ ከዚህ በፊት የተያያዘ የዋስትና ሰነድ ተመዝግቧል። ደብዳቤው ከመፈረሙ በፊት የዋስትና ታሪኩን ያረጋግጡ።</p>
        <?php endif; ?>
    </nav>
    <main class="warranty-preview">
        <article class="warranty-paper" aria-label="የዋስትና ደብዳቤ">
            <img class="warranty-frame" src="<?= $escape($frameUrl) ?>"
                 alt="አብክመ ሥራና ክህሎት ቢሮ, ANRS LABOR AND SKILL BUREAU. ዋስትና ቅጽ OF/HRD/007. Issue No. 1, Page 1 of 1. PLEASE MAKE SURE THAT THIS IS THE CORRECT ISSUE BEFORE USE.">
            <div class="warranty-reference">ቁጥር:- <span class="reference-number" contenteditable="plaintext-only"
                    spellcheck="false" aria-label="የደብዳቤ ቁጥር" data-placeholder="------------------------"></span></div>
            <div class="warranty-date">ቀን፡- <?= $field($issueDate, '---------------') ?>ዓ/ም</div>
            <div class="warranty-letter-body">
                <div class="warranty-letter-flow">
                    <p class="warranty-recipient">ለ<?= $field($warranty['to_whom'] ?? '', '------------------------------------------------') ?></p>
                    <p class="warranty-city"><u>ባህር ዳር፣</u></p>
                    <p class="warranty-subject">ጉዳዩ፡- <u>የዋስትና ማስረጃ መስጠትን ይመለከታል፣</u></p>
                    <p class="warranty-paragraph">አቶ/ወ/ሮ/ወ/ሪ<?= $inlineField($employeeName, '---------------------------') ?>የቢሯችን<?= $inlineField($employee['job_name'] ?? '', '-------------------------------') ?>ሲሆኑ በቀን<?= $inlineField($applicationDate, '-----------------', '') ?>ዓ.ም በተፃፈ ደብዳቤ ለአቶ/ወ/ሮ/ወ/ሪ<?= $inlineField($warranty['the_person'] ?? '', '---------------------------') ?>የስራ/ብድር ዋስ ለመሆን ስለፈለጉ ዋስትና ማስረጃ ይፃፍልኝ ሲሉ ጠይቀዋል፡፡</p>
                    <p class="warranty-paragraph">ስለዚህ አቶ/ወ/ሮ/ወ/ሪ<?= $inlineField($employeeName, '---------------------------') ?>የቢሮው ቋሚ ሠራተኛ ሲሆኑ ከዚህ በፊት ዋስ ያልሆኑ እና ጠቅላላ ያልተጣራ የወር ደመወዛቸው ብር <?= $field($salary, '---------------------') ?> /<?= $field($salaryWords, '------------------------') ?>/ ሲሆን ከመ/ቤታችን የሚለቁ ከሆነ ከመልቀቃቸው በፊት ለመሥሪያ ቤታችሁ የምናሳውቅ መሆኑን እንገልፃለን፡፡</p>
                    <p class="warranty-closing">ከሠላምታ ጋር//</p>
                </div>
            </div>
        </article>
    </main>
</body>
</html>
