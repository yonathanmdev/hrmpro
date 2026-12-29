<?php
// Some branches already include the regional title in their registered names.
$nameAm = trim($branchName);
if (!preg_match('/^[በየ]?አማራ\s+ብ[ሔሄ]ራዊ/u', $nameAm)) {
    $nameAm = 'በአማራ ብሔራዊ ክልላዊ መንግሥት ' . $nameAm;
}
$regionEn = 'AMHARA NATIONAL REGIONAL STATE';
$nameEn = mb_strtoupper(trim($branchNameEn), 'UTF-8');
if (str_starts_with($nameEn, $regionEn)) {
    $nameEn = trim(substr($nameEn, strlen($regionEn)));
}
?>
<div class="regional-header">
    <img src="<?= htmlspecialchars($baseUrl . '/public/images/region-logo.png') ?>" alt="የአማራ ክልል አርማ">
    <div>
        <div lang="am"><?= htmlspecialchars($nameAm) ?></div>
        <div lang="en"><?= $regionEn ?></div>
        <?php if ($nameEn !== ''): ?>
            <div lang="en"><?= htmlspecialchars($nameEn) ?></div>
        <?php endif; ?>
    </div>
    <?php if ($logo !== ''): ?>
        <img src="<?= htmlspecialchars($baseUrl . '/serve-file?' . http_build_query(['file' => $logo, 'type' => 'image'])) ?>" alt="የመሥሪያ ቤቱ አርማ">
    <?php endif; ?>
</div>
