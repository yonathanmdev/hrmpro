<?php
// The branch selects the layout. Each form supplies its own title and document metadata.
$regional = ($letterhead['letter_header_style'] ?? 'iso') === 'regional';
$logo = $letterhead['logo_url'] ?? $_SESSION['user']['logo_url'] ?? '';
$branchName = $letterhead['name'] ?? $_SESSION['user']['branch_name'] ?? '';
$branchNameEn = $letterhead['alt_name'] ?? $_SESSION['user']['alt_name'] ?? '';
?>
<div class="print-header">
    <?php if ($regional): ?>
        <?php require __DIR__ . '/regional-letter-header.php'; ?>
    <?php else: ?>
    <table class="doc-header">
        <tr>
            <!-- Logo (spans both rows) -->
            <td class="dh-logo" rowspan="2">
                <?php if ($logo !== ''): ?>
                    <img src="<?= htmlspecialchars($baseUrl . '/serve-file?' . http_build_query(['file' => $logo, 'type' => 'image'])) ?>"
                         alt="የመሥሪያ ቤቱ አርማ">
                <?php endif; ?>
            </td>

            <!-- Institution name -->
            <td class="dh-institution" colspan="2">
                <div class="dh-label">Institution Name</div>
                <div class="dh-name-am"><?= htmlspecialchars($branchName) ?></div>
                <div class="dh-name-en">
                    <?= htmlspecialchars(mb_strtoupper($branchNameEn, 'UTF-8')) ?>
                </div>
            </td>

            <!-- Document No. -->
            <td class="dh-docno" colspan="2">
                <div class="dh-label">Document No.</div>
                <div class="dh-value"><?= htmlspecialchars($documentNumber) ?></div>
            </td>
        </tr>
        <tr>
            <!-- Title -->
            <td class="dh-title" colspan="2">
                <div class="dh-label">Title</div>
                <div class="dh-title-text"><?= htmlspecialchars($letterTitle) ?></div>
            </td>

            <!-- Issue No. -->
            <td class="dh-issue">
                <div class="dh-label">Issue No.</div>
                <div class="dh-value"><?= $documentNumber === '' ? '' : '1' ?></div>
            </td>

            <!-- Page No. -->
            <td class="dh-page">
                <div class="dh-label">Page No.</div>
                <div class="dh-value" data-letter-page-number><?= htmlspecialchars($pageNumber) ?></div>
            </td>
        </tr>
    </table>
    <?php endif; ?>
</div><!-- /.print-header -->
