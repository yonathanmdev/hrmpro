<?php /* Annual leave printable/export report view. EmployeeOnleaveController and AnnualLeaveReport prepare the report; annual-leave-report.js handles report options. */ ?>
<!doctype html>
<html lang="am">
<head>
    <link rel="stylesheet" media="screen" href="<?= htmlspecialchars(rtrim($_ENV['BASE_URL'] ?? '', '/') . '/public/plugins/fontawesome-free/css/all.min.css', ENT_QUOTES, 'UTF-8') ?>">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $escape($title) ?></title>
    <style>
        @font-face {
            font-family: 'Abyssinica SIL';
            src: url(<?= json_encode($fontUrl, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) ?>) format('truetype');
            font-display: swap;
        }
        @page { size: A4 landscape; margin: 10mm; }
        body { font-family: 'Abyssinica SIL', Nyala, sans-serif; font-size: 9pt; color: #192c40; }
        h1 { font-size: 17pt; color: #1c3855; margin: 0 0 5px; }
        .report-context { color: #425870; margin: 0 0 5px; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        thead { display: table-header-group; }
        th, td { text-align: left; border: 1px solid #a9b9c9; padding: 5px; vertical-align: top; }
        th { background: #e7eff6; }
        tr { break-inside: avoid; }
        body { margin: 20px; }
        .print-controls { margin-bottom: 14px; }
        .print-controls button { cursor: pointer; font: inherit; padding: 6px 12px; }
        @media print {
            body { margin: 0; }
            .print-controls { display: none; }
        }
    </style>
</head>
<body>
    <div class="print-controls">
        <button type="button" id="print-leave-report"><i class="fas fa-print mr-1" aria-hidden="true"></i> አትም</button>
        <?php if ($downloadPdf): ?>
            <button type="button" id="download-leave-report" data-font-url="<?= $escape($fontUrl) ?>"><i class="fas fa-file-pdf mr-1" aria-hidden="true"></i> PDF አውርድ</button>
            <span id="leave-report-status" role="status"></span>
        <?php endif; ?>
    </div>
    <h1 id="leave-report-title"><?= $escape($title) ?></h1>
    <?php if ($branchName !== ''): ?>
        <p class="report-context"><?= $escape($branchName) ?></p>
    <?php endif; ?>
    <?php if ($filterLabel !== ''): ?>
        <p class="report-context"><?= $escape($filterLabel) ?></p>
    <?php endif; ?>
    <?php if ($records): ?>
        <table id="leave-report-table">
            <thead><tr>
                <?php foreach ($columns as [$label, $width]): ?>
                    <th scope="col" data-width="<?= $width ?>" style="width:<?= $width ?>%"><?= $escape($label) ?></th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
                <?php foreach ($records as $record): ?>
                    <tr>
                        <?php foreach ($columns as $field => $_column): ?>
                            <td><?= $escape($recordText($record[$field] ?? null)) ?></td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <p id="leave-report-empty"><?= $escape($emptyMessage) ?></p>
    <?php endif; ?>
    <script nonce="<?= $escape($nonce) ?>">
        document.getElementById('print-leave-report').addEventListener('click', () => window.print());
    </script>
    <?php if ($downloadPdf): ?>
        <script src="<?= $escape($baseUrl . '/public/plugins/pdfmake/pdfmake.min.js') ?>" defer></script>
        <script src="<?= $escape($baseUrl . '/public/js/annual-leave-report.js') ?>" defer></script>
    <?php endif; ?>
</body>
</html>
