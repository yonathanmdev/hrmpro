<?php
// Printable benefit letter rendered by EmployeeBenefitsController::letter. EmployeeBenefitsLetter supplies wording and fixed figures; employee-benefits-letter.js edits permitted text.
use App\Helpers\EmployeeBenefitsLetter;
use App\Helpers\WarrantyLetter;

$esc = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$baseUrl = rtrim($_ENV['BASE_URL'], '/');
// The helper supplies saved wording and calculated amounts. Only wording fields are editable.
$content = EmployeeBenefitsLetter::content($record);
$amounts = EmployeeBenefitsLetter::amounts($record);
[$total, $totalWords] = $amounts['total'];
$effectiveDate = WarrantyLetter::date($record['effective_date']);
$date = WarrantyLetter::date($record['updated_at'] ?? $record['registered_at']);
$institution = ($record['branch_name'] ?? '') ?: ($record['organization_name'] ?? '');
$canEdit = array_key_exists('letter_version', $record) && !empty($csrfToken);
$editable = static function (string $key, string $label) use ($esc, $content): string {
    return '<span class="letter-editable" data-letter-field="' . $esc($key) . '" data-label="' . $esc($label)
        . '" aria-label="' . $esc($label) . '">' . $esc($content[$key]) . '</span>';
};
?>
<!doctype html>
<html lang="am">
<head>
    <link rel="stylesheet" media="screen" href="<?= htmlspecialchars(rtrim($_ENV['BASE_URL'] ?? '', '/') . '/public/plugins/fontawesome-free/css/all.min.css', ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars($baseUrl . '/public/css/letter-header.css?v=3') ?>">
    <script src="<?= htmlspecialchars($baseUrl . '/public/js/letter-reference.js') ?>" defer></script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $esc($content['subject']) ?></title>
    <style nonce="<?= $esc($GLOBALS['nonce'] ?? '') ?>">
        @font-face { font-family: Document; src: url('<?= $esc($baseUrl . '/public/fonts/abyssinica-sil/AbyssinicaSIL-Regular.ttf') ?>'); }
        * { box-sizing: border-box; }
        body { margin: 0; background: #e7eaef; color: #17202a; font: 12pt/1.85 Document, serif; }
        .tools, .notice { max-width: 210mm; margin: 14px auto; }
        .tools { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
        .actions { display: flex; gap: 6px; flex-wrap: wrap; }
        .tools a, .tools button { padding: 7px 15px; border: 1px solid #173450; border-radius: 5px; color: #173450; background: white; font: inherit; cursor: pointer; text-decoration: none; }
        .tools button.primary { background: #173450; color: white; }
        .tools button:disabled { opacity: .5; cursor: default; }
        .notice { padding: 9px 14px; border-radius: 5px; background: #e1f1e7; color: #195136; font-size: 11pt; }
        .notice.error { background: #fce7e5; color: #912c2c; }
        #edit-instructions { background: #eaf3ff; color: #24496e; }
        article { width: 210mm; max-width: 100%; min-height: 297mm; padding: 14mm 18mm 18mm; margin: 0 auto 28px; background: white; box-shadow: 0 6px 24px rgba(23, 52, 80, .12); }
        .print-header { margin-bottom: 4mm; }
        .meta-row { font-size: 11pt; }
        .meta-row p { margin: 0; }
        .recipient { margin: 8mm 0 5mm; font-weight: bold; }
        .recipient p { margin: 0; }
        h1 { margin: 6mm 0; font-size: 14pt; text-align: center; text-decoration: underline; }
        .paragraph { text-align: justify; margin: 0 0 5mm; overflow-wrap: anywhere; }
        .letter-editable { white-space: pre-wrap; overflow-wrap: anywhere; }
        .letter-editable[contenteditable] { outline: 1px dashed #82a4ce; background: #f1f7ff; border-radius: 2px; }
        .letter-editable[contenteditable]:focus { outline: 2px solid #3c79c5; background: white; }
        .letter-editable[contenteditable]:empty::before { content: attr(data-label); color: #637a91; }
        .fact { font-weight: bold; }
        .editing .fact { background: #f0f1f3; border-radius: 3px; }
        .closing { margin: 12mm 0 0 auto; width: 70mm; text-align: center; break-inside: avoid; }
        .closing p { margin: 0; }
        @page { size: A4 portrait; margin: 14mm 18mm 18mm; }
        @media print {
            body { background: white; color: black; }
            article { width: auto; max-width: none; min-height: 0; padding: 0; margin: 0; box-shadow: none; }
            .tools, .notice { display: none !important; }
            .letter-editable[contenteditable], .editing .fact { outline: none; background: transparent; }
            .letter-editable[contenteditable]:empty::before { content: none; }
        }
        @media screen and (max-width: 700px) {
            .tools, .notice { margin: 12px; }
            article { padding: 12mm 6mm; }
        }
    </style>
    <script src="<?= $esc($baseUrl . '/public/js/employee-benefits-letter.js?v=2') ?>" defer></script>
</head>
<body>
    <nav class="tools" aria-label="የደብዳቤ ተግባሮች">
        <a href="<?= $esc($baseUrl . '/employee-benefits-history/' . $record['employee_uuid']) ?>"><i class="fas fa-arrow-left mr-1" aria-hidden="true"></i> ወደ ታሪክ ተመለስ</a>
        <div class="actions">
            <?php if ($canEdit): ?>
                <button type="button" id="edit-benefit-letter"><i class="fas fa-edit mr-1" aria-hidden="true"></i> ደብዳቤ አስተካክል</button>
                <button type="submit" form="benefit-letter-form" class="primary" id="save-benefit-letter" hidden><i class="fas fa-save mr-1" aria-hidden="true"></i> አስቀምጥ</button>
                <button type="button" id="cancel-benefit-letter" hidden><i class="fas fa-times mr-1" aria-hidden="true"></i> ተው</button>
            <?php endif; ?>
            <button type="button" id="print-benefit-letter" class="primary"><i class="fas fa-print mr-1" aria-hidden="true"></i> አትም / PDF አስቀምጥ</button>
        </div>
    </nav>
    <?php foreach (['success', 'error'] as $status): ?>
        <?php if (!empty($_SESSION[$status])): ?>
            <p class="notice<?= $status === 'error' ? ' error' : '' ?>" role="status"><?= $esc($_SESSION[$status]) ?></p>
            <?php unset($_SESSION[$status]); ?>
        <?php endif; ?>
    <?php endforeach; ?>
    <p class="notice" id="edit-instructions" hidden>በሰማያዊ የተለዩትን ጽሑፎች ማረም ይችላሉ። ከመዝገቡ የሚመጡት ስም፣ መደብ፣ ደመወዝና ተፈጻሚ ቀን ተጠብቀዋል።</p>
    <?php if ($canEdit): ?>
        <?php // employee-benefits-letter.js adds the edited wording to this versioned save form. ?>
        <form id="benefit-letter-form" method="post" action="<?= $esc($baseUrl . '/employee-benefits-letter-save') ?>">
            <input type="hidden" name="id" value="<?= $esc($record['id']) ?>">
            <input type="hidden" name="revision" value="<?= (int) $record['revision'] ?>">
            <input type="hidden" name="letter_version" value="<?= (int) $record['letter_version'] ?>">
            <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
        </form>
    <?php endif; ?>
    <article id="benefit-letter-paper" class="fluid-letter">
        <?php
        $letterTitle = 'የደመወዝ ማስተካከያ ደብዳቤ';
        $documentNumber = ''; // No controlled form number has been assigned to benefits.
        $pageNumber = '1';
        require __DIR__ . '/partials/letter-header.php';
        ?>
        <div class="meta-row">
            <p>ቁጥር: <span class="ref-number-field" data-letter-field="reference" contenteditable="plaintext-only" role="textbox" aria-label="የደብዳቤ ቁጥር" spellcheck="false" data-placeholder="_____/_____/___"><?= $esc($content['reference']) ?></span></p>
            <p>ቀን <?= $esc($date) ?> ዓ.ም.</p>
        </div>
        <div class="recipient">
            <p>ለ <?= $esc($record['employee_name']) ?></p>
            <p><?= $esc($institution) ?></p>
        </div>
        <h1>ጉዳዩ፦ <?= $editable('subject', 'ጉዳዩ') ?></h1>
        <main>
            <p class="paragraph"><?= $editable('opening', 'የሐተታ መግቢያ') ?> <span class="fact"><?= $esc($record['position_name']) ?></span>
                <?= $editable('explanation', 'የውሳኔው ማብራሪያ') ?></p>
            <p class="paragraph"><?= $editable('previous_intro', 'የቀድሞ ደመወዝ ሐተታ') ?>
                <span class="fact">ብር <?= $esc($amounts['before']) ?></span>
                <?= $editable('change_intro', 'የደመወዝ ለውጥ ሐተታ') ?>
                <span class="fact">ብር <?= $esc($amounts['change'] . ' ' . $amounts['action']) ?></span>፣
                <?= $editable('total_intro', 'የድምር ደመወዝ ሐተታ') ?>
                <span class="fact">ብር <?= $esc($total) ?> /<?= $esc($totalWords) ?>/</span>
                <?= $editable('effective_intro', 'ተፈጻሚ ቀን መግቢያ') ?>
                <span class="fact"><?= $esc($effectiveDate) ?></span>
                <?= $editable('ending', 'የሐተታ መደምደሚያ') ?></p>
            <p class="paragraph"><?= $editable('correction', 'ተጨማሪ ማብራሪያ') ?></p>
            <div class="closing">
                <p><?= $editable('closing', 'የሰላምታ ጽሑፍ') ?></p>
            </div>
        </main>
    </article>
</body>
</html>
