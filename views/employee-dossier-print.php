<?php
// The same read-only dossier renders online and as a self-contained archive index.
use App\Helpers\DossierExport;
use App\Models\EmployeeDossier;

$esc = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$base = $offline ? '.' : rtrim($_ENV['BASE_URL'], '/');
$fontUrl = $base . '/public/fonts/abyssinica-sil/AbyssinicaSIL-Regular.ttf';
$groups = DossierExport::groupByEmployee($sections);
$text = static function ($value): string {
    if ($value === null || $value === '') {
        return '—';
    }
    if (is_array($value)) {
        return implode(', ', $value);
    }
    if (is_bool($value)) {
        return $value ? 'አዎ' : 'አይ';
    }
    // Expand JSON history into readable key/value text while preserving its information.
    if (is_string($value) && in_array(substr($value, 0, 1), ['{', '['], true)) {
        $json = json_decode($value, true);
        if (is_array($json)) {
            return json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    }
    return (string) $value;
};
?>
<!doctype html>
<html lang="am">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>የሠራተኛ ሙሉ ማህደር</title>
    <link rel="stylesheet" media="screen" href="<?= $esc($base . '/public/plugins/fontawesome-free/css/all.min.css') ?>">
    <style nonce="<?= $esc($GLOBALS['nonce'] ?? '') ?>">
        @font-face { font-family: Dossier; src: url('<?= $esc($fontUrl) ?>') format('truetype'); font-display: swap; }
        * { box-sizing: border-box; }
        body { margin: 0; color: #1e293b; background: #eef1f5; font: 13px/1.55 Dossier, sans-serif; }
        .toolbar { max-width: 1120px; margin: 20px auto; display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
        .toolbar button, .toolbar a { font: inherit; border: 1px solid #173450; padding: 8px 14px; border-radius: 5px; background: white; color: #173450; text-decoration: none; cursor: pointer; }
        .toolbar .primary { color: white; background: #173450; }
        .toolbar button:disabled { opacity: .5; cursor: wait; }
        main { max-width: 1120px; margin: 0 auto 24px; background: white; padding: 26px; }
        h1 { margin: 0 0 8px; font-size: 24px; color: #173450; }
        h2 { color: #173450; margin: 14px 0 7px; font-size: 19px; }
        h3 { background: #edf2f9; border-left: 3px solid #173450; color: #173450; margin: 18px 0 8px; padding: 7px; font-size: 15px; break-after: avoid; }
        .person { margin-top: 18px; border-top: 2px solid #173450; padding-top: 4px; }
        .record { width: 100%; table-layout: fixed; border-collapse: collapse; margin: 0 0 8px; }
        .record th, .record td { padding: 5px 7px; border: 1px solid #cfd7e2; text-align: left; vertical-align: top; overflow-wrap: anywhere; white-space: pre-wrap; }
        .record th { width: 19%; font-weight: normal; color: #40536a; background: #f7f9fb; }
        .record td { width: 31%; }
        .record tr { break-inside: avoid; }
        .links { margin: 0 0 12px; padding-left: 22px; }
        .links li { margin: 4px 0; overflow-wrap: anywhere; }
        .links a { color: #164e89; }
        .dossier-letter-text { white-space: pre-wrap; overflow-wrap: anywhere; border: 1px solid #cfd7e2; padding: 10px; margin: 5px 0 12px; }
        .muted { color: #667085; }
        @page { size: A4 landscape; margin: 12mm; }
        @media print {
            body { background: white; color: black; }
            main { margin: 0; padding: 0; max-width: none; }
            .toolbar { display: none; }
            .person + .person { break-before: page; }
            .record th, .record td { font-size: 10pt; }
        }
        @media (max-width: 700px) { main { padding: 12px; } .toolbar { margin: 12px; } }
    </style>
    <?php if (!$offline): ?>
        <script src="<?= $esc($base . '/public/plugins/pdfmake/pdfmake.min.js') ?>" defer></script>
    <?php endif; ?>
    <script src="<?= $esc($base . '/public/js/employee-dossier-print.js') ?>" defer></script>
</head>
<body>
    <nav class="toolbar">
        <?php if (!$offline): ?>
            <a href="<?= $esc($base . '/employee-dossier') ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> ወደ ማህደር</a>
        <?php endif; ?>
        <button type="button" id="dossier-print"><i class="fas fa-print" aria-hidden="true"></i> <?= $offline ? 'አትም / PDF አስቀምጥ' : 'አትም' ?></button>
        <?php if (!$offline): ?>
            <button type="button" class="primary" id="dossier-pdf" data-font-url="<?= $esc($fontUrl) ?>"><i class="fas fa-file-pdf" aria-hidden="true"></i> PDF አውርድ</button>
            <span id="dossier-pdf-status" role="status"></span>
        <?php endif; ?>
    </nav>
    <main id="dossier-document">
        <h1>የሠራተኛ ሙሉ ማህደር</h1>
        <p class="context"><?= count($sections['employees']) ?> ሠራተኞች · <?= $esc($sections['employees'][0]['branch_name'] ?? '') ?></p>
        <?php foreach ($sections['employees'] as $employee): ?>
            <?php $personal = $groups[$employee['uuid']]; ?>
            <article class="person" id="<?= $esc($employee['uuid']) ?>">
                <h2><?= $esc(DossierExport::name($employee)) ?> · <?= $esc($employee['employee_id']) ?></h2>
                <p class="context muted"><?= $esc($employee['director_name'] ?? '—') ?> · <?= $esc($employee['job_name'] ?? '—') ?></p>
                <?php foreach (EmployeeDossier::SECTIONS as $section => $title): ?>
                    <?php if (!$personal[$section] || in_array($section, ['files', 'letters'], true)) { continue; } ?>
                    <section class="history-section">
                        <h3><?= $esc($title) ?> (<?= count($personal[$section]) ?>)</h3>
                        <?php foreach ($personal[$section] as $row): ?>
                            <?php
                            // The employee is named at the top of the dossier. Avoid repeating those fields in every row.
                            unset($row['dossier_employee'], $row['dossier_employee_name'], $row['dossier_employee_code']);
                            $pairs = array_chunk($row, 2, true);
                            ?>
                            <table class="record"><tbody>
                                <?php foreach ($pairs as $pair): ?>
                                    <tr>
                                        <?php foreach ($pair as $key => $value): ?>
                                            <th><?= $esc(DossierExport::label($key)) ?></th>
                                            <td><?= $esc($text($value)) ?></td>
                                        <?php endforeach; ?>
                                        <?php if (count($pair) === 1): ?><th></th><td></td><?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody></table>
                        <?php endforeach; ?>
                    </section>
                <?php endforeach; ?>
                <section class="history-section">
                    <h3>የማህደር ፋይሎች (<?= count($personal['files']) ?>)</h3>
                    <?php if (!$personal['files']): ?><p class="muted">ምንም የተያያዘ ፋይል የለም።</p><?php else: ?>
                        <ul class="links">
                        <?php foreach ($personal['files'] as $file): ?>
                            <li><?= $esc($file['file_kind']) ?> ·
                                <?php if ($file['available'] === 'available'): ?>
                                    <a href="<?= $esc($offline ? $file['archive_path'] : $base . '/employee-dossier-file/' . $employee['uuid'] . '?' . http_build_query(['token' => $file['token']])) ?>">
                                        <?= $esc($file['file_name']) ?>
                                    </a>
                                <?php else: ?>
                                    <?= $esc($file['file_name']) ?> — ፋይሉ አልተገኘም
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </section>
                <section class="history-section">
                    <h3>ደብዳቤዎች (<?= count($personal['letters']) ?>)</h3>
                    <?php if (!$personal['letters']): ?><p class="muted">የተዘጋጀ ደብዳቤ የለም።</p><?php else: ?>
                        <ul class="links">
                            <?php foreach ($personal['letters'] as $letter): ?>
                                <li>
                                    <?php if (($letter['available'] ?? 'available') !== 'missing'): ?>
                                        <a target="_blank" rel="noopener" href="<?= $esc($offline ? $letter['archive_path'] : $base . '/' . $letter['route']) ?>">
                                            <?= $esc($letter['letter_title']) ?> · <?= $esc($letter['record_id']) ?>
                                        </a>
                                        <?php if (!empty($letter['letter_text'])): ?>
                                            <div class="dossier-letter-text"><?= $esc($letter['letter_text']) ?></div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <?= $esc($letter['letter_title']) ?> — ማዘጋጀት አልተቻለም
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </section>
            </article>
        <?php endforeach; ?>
    </main>
</body>
</html>
