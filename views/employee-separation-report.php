<?php
// EmployeeSeparationReportController supplies date filters, counts, chart data and employee rows. employee-separation-report.js handles graphs and interactive controls.
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$baseUrl = rtrim($_ENV['BASE_URL'], '/');
$reportUrl = $baseUrl . '/employee-separation-report';
$detailUrl = $baseUrl . '/employee-separation-request/';
$filters = $filters ?? [];
$query = array_filter($query ?? $filters, static fn ($value): bool => $value !== null && $value !== '');
$period = $filters['period'] ?? 'all';
$custom = $period === 'custom';
$fiscal = $period === 'fiscal';
$usesAnchor = in_array($period, ['week', 'month', 'quarter', 'half', 'year'], true);
$rows = $report['rows'] ?? [];
$summary = $report['summary'] ?? [];
$pagination = $report['pagination'] ?? [];
$page = max(1, (int) ($pagination['page'] ?? 1));
$pages = max(1, (int) ($pagination['pages'] ?? 1));
$pageSize = (int) ($pagination['page_size'] ?? $filters['page_size'] ?? 20);
$total = (int) ($pagination['total'] ?? 0);
$pageLink = static function (int $number) use ($reportUrl, $query): string {
    return $reportUrl . '?' . http_build_query(array_replace($query, ['page' => $number]));
};
$blank = 'ያልተገለጸ';
$dimensionNames = [
    'reason' => 'በምክንያት',
    'sex' => 'በፆታ',
    'tenure' => 'በአገልግሎት ዘመን',
    'education' => 'በትምህርት ደረጃ',
    'movement' => 'በለውጥ ዓይነት',
    'status' => 'በሁኔታ',
];
$fieldLabels = [
    'status' => 'ሁኔታ',
    'reason' => 'ምክንያት',
    'movement' => 'የለውጥ ዓይነት',
    'sex' => 'ፆታ',
    'tenure' => 'የአገልግሎት ዘመን',
    'education' => 'የትምህርት ደረጃ',
];
$metricLabels = [
    'workforce' => 'በቅርንጫፉ በአገልግሎት ላይ ያሉ ሠራተኞች',
    'people' => 'በሪፖርቱ የተካተቱ ሠራተኞች',
    'records' => 'የመልቀቂያና ሽግግር መዝገቦች',
    'promotion' => 'በደረጃ ዕድገት የተካተቱ',
    'retirement' => 'በጡረታ የተካተቱ',
];
$metricNotes = [
    'workforce' => 'ከዳሽቦርዱ የአገልግሎት ላይ ሠራተኞች ቆጠራ ጋር ይዛመዳል።',
    'people' => 'በመረጡት ማጣሪያ እያንዳንዱ ሰው አንድ ጊዜ ይቆጠራል።',
    'records' => 'በመረጡት ማጣሪያ የሚመጡ የእያንዳንዱ ለውጥ መዝገቦች። አንድ ሰው ብዙ መዝገብ ሊኖረው ይችላል።',
];
$labels = $filterOptions ?? [];
$labels['reason'] = ($reasons ?? []) + ($labels['reason'] ?? []);
$labels['status'] = ($statuses ?? []) + ($labels['status'] ?? []);
$labelFor = static function (string $field, $value) use ($blank, $labels): string {
    if ($value === null || $value === '' || $value === 'unknown') {
        return $labels[$field]['unknown'] ?? $blank;
    }
    return $labels[$field][(string) $value] ?? (string) $value;
};
$timeline = $report['timeline'] ?? [];
$breakdowns = [];
foreach ($dimensionNames as $field => $heading) {
    $breakdowns[$field] = array_map(static fn (array $group): array => [
        'label' => $labelFor($field, $group['key'] ?? null),
        'people' => (int) ($group['people'] ?? 0),
        'records' => (int) ($group['records'] ?? 0),
    ], $report['breakdowns'][$field] ?? []);
}
$badges = [
    'pending' => 'warning', 'completed' => 'info', 'approved' => 'success',
    'rejected' => 'secondary', 'cancelled' => 'secondary', 'reopened' => 'warning',
];
?>
<link rel="stylesheet" href="<?= $escape($baseUrl . '/public/css/employee-separation-report.css') ?>">

<section class="content separation-report" id="separation-report" lang="am" aria-labelledby="separation-report-title">
    <div class="container-fluid">
        <header class="separation-report__header mb-3">
            <div>
                <h1 id="separation-report-title">የመልቀቂያና የመደብ ሽግግር ሪፖርት</h1>
                <div class="separation-report__context">
                    <?php if (!empty($_SESSION['user']['branch_name'])): ?>
                        <span><?= $escape($_SESSION['user']['branch_name']) ?></span>
                    <?php endif; ?>
                    <?php if ($period === 'all'): ?>
                        <span><i class="far fa-calendar-alt mr-1" aria-hidden="true"></i>ሁሉም ጊዜያት</span>
                    <?php elseif (!empty($rangeStart) && !empty($rangeEnd)): ?>
                        <span><i class="far fa-calendar-alt mr-1" aria-hidden="true"></i><?= $escape($formatDate($rangeStart)) ?> እስከ <?= $escape($formatDate($rangeEnd)) ?></span>
                    <?php endif; ?>
                </div>
            </div>
            <a class="btn btn-sm btn-outline-primary" href="<?= $escape($baseUrl . '/employee-separation-requests') ?>"><i class="fas fa-list mr-1" aria-hidden="true"></i>የመልቀቂያ መዝገብ</a>
        </header>

        <section class="separation-report__section" aria-labelledby="separation-report-filter-title">
            <div class="separation-report__section-head">
                <h2 id="separation-report-filter-title">ማጣሪያ</h2>
                <a class="btn btn-sm btn-link" href="<?= $escape($reportUrl) ?>"><i class="fas fa-eraser mr-1" aria-hidden="true"></i> ማጣሪያዎችን አጽዳ</a>
            </div>
            <form class="separation-report__filters" action="<?= $escape($reportUrl) ?>" method="get" role="search" aria-label="የመልቀቂያ ሪፖርት ማጣሪያ">
                <div class="form-group">
                    <label for="separation-report-period">የሪፖርት ጊዜ</label>
                    <select name="period" id="separation-report-period" class="custom-select">
                        <?php foreach ($periods as $key => $label): ?>
                            <option value="<?= $escape($key) ?>" <?= $period === $key ? 'selected' : '' ?>><?= $escape($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group" id="separation-report-fiscal-group" <?= $fiscal ? '' : 'hidden' ?>>
                    <label for="separation-report-fiscal-year">የበጀት ዓመት (ዓ.ም.)</label>
                    <select name="fiscal_year" id="separation-report-fiscal-year" class="custom-select" <?= $fiscal ? '' : 'disabled' ?>>
                        <?php foreach ($fiscalYears ?? [] as $year => $label): ?>
                            <option value="<?= $escape($year) ?>" <?= (string) ($filters['fiscal_year'] ?? '') === (string) $year ? 'selected' : '' ?>><?= $escape($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group" id="separation-report-anchor-group" <?= $usesAnchor ? '' : 'hidden' ?>>
                    <label for="separation-report-anchor">የማጣቀሻ ቀን (ዓ.ም.)</label>
                    <input type="text" id="separation-report-anchor" class="form-control ethiopian-date"
                           data-gregorian="#separation-report-anchor-iso" value="<?= $escape($formatInputDate($filters['anchor'] ?? null)) ?>"
                           placeholder="ቀን/ወር/ዓ.ም." readonly <?= $usesAnchor ? '' : 'disabled' ?>>
                    <input type="hidden" name="anchor" id="separation-report-anchor-iso" value="<?= $escape($filters['anchor'] ?? '') ?>" <?= $usesAnchor ? '' : 'disabled' ?>>
                </div>
                <?php foreach (['from' => 'ከቀን (ዓ.ም.)', 'to' => 'እስከ ቀን (ዓ.ም.)'] as $field => $label): ?>
                    <div class="form-group" data-custom-report-date <?= $custom ? '' : 'hidden' ?>>
                        <label for="separation-report-<?= $field ?>"><?= $escape($label) ?></label>
                        <input type="text" id="separation-report-<?= $field ?>" class="form-control ethiopian-date"
                               data-gregorian="#separation-report-<?= $field ?>-iso" value="<?= $escape($formatInputDate($filters[$field] ?? null)) ?>"
                               placeholder="ቀን/ወር/ዓ.ም." readonly <?= $custom ? '' : 'disabled' ?>>
                        <input type="hidden" name="<?= $field ?>" id="separation-report-<?= $field ?>-iso"
                               value="<?= $escape($filters[$field] ?? '') ?>" <?= $custom ? '' : 'disabled' ?>>
                    </div>
                <?php endforeach; ?>
                <?php foreach ($fieldLabels as $field => $label): ?>
                    <div class="form-group">
                        <label for="separation-report-<?= $field ?>"><?= $escape($label) ?></label>
                        <?php $options = $filterOptions[$field] ?? []; ?>
                        <select name="<?= $field ?>" id="separation-report-<?= $field ?>" class="custom-select">
                            <?php foreach ((array_key_exists('', $options) || array_key_exists('all', $options) ? $options : ['' => 'ሁሉም'] + $options) as $value => $optionLabel): ?>
                                <option value="<?= $escape($value) ?>" <?= (string) ($filters[$field] ?? '') === (string) $value ? 'selected' : '' ?>><?= $escape($optionLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endforeach; ?>
                <div class="form-group">
                    <label for="separation-report-search">ፍለጋ</label>
                    <input type="search" class="form-control" id="separation-report-search" name="q" maxlength="120"
                           value="<?= $escape($filters['q'] ?? '') ?>" placeholder="ስም፣ መለያ ወይም መደብ">
                </div>
                <div class="form-group">
                    <label for="separation-report-size">መዝገቦች በገጽ</label>
                    <select name="page_size" id="separation-report-size" class="custom-select">
                        <?php foreach ([10, 20, 50, 100] as $size): ?><option value="<?= $size ?>" <?= $pageSize === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn btn-primary"><i class="fas fa-filter mr-1" aria-hidden="true"></i>ሪፖርት አሳይ</button>
            </form>
        </section>

        <?php if (!empty($filterError) || !empty($loadError)): ?>
            <p class="alert alert-danger mt-3" role="alert"><?= $escape(is_string($filterError ?? null) && $filterError !== ''
                ? $filterError
                : 'ሪፖርቱን ማሳየት አልተቻለም። የመረጡትን ማጣሪያ ያረጋግጡ።') ?></p>
        <?php else: ?>
            <div class="separation-report__metrics" aria-label="የሪፖርት ማጠቃለያ">
                <?php foreach ($metricLabels as $key => $label): ?>
                    <dl class="separation-report__section separation-report__metric mb-0">
                        <dt><?= $escape($label) ?></dt>
                        <dd class="separation-report__metric-value"><?= isset($summary[$key]) ? number_format((int) $summary[$key]) : '—' ?></dd>
                        <?php if (isset($metricNotes[$key])): ?>
                            <dd class="separation-report__metric-note"><?= $escape($metricNotes[$key]) ?></dd>
                        <?php endif; ?>
                    </dl>
                <?php endforeach; ?>
            </div>

            <?php if ($total): ?>
                <div class="separation-report__charts">
                    <?php if ($timeline): ?>
                    <section class="separation-report__section" aria-labelledby="separation-report-trend-title">
                        <div class="separation-report__section-head"><h2 id="separation-report-trend-title">በሪፖርቱ የተካተቱ ሠራተኞች በጊዜ</h2></div>
                        <div class="separation-report__chart"><canvas id="separation-report-trend" role="img" aria-label="በሪፖርቱ የተካተቱ ሠራተኞች፣ የደረጃ ዕድገትና የጡረታ ብዛት በጊዜ"></canvas></div>
                        <details class="separation-report__chart-data">
                            <summary><i class="fas fa-table mr-1" aria-hidden="true"></i> የግራፉን ቁጥሮች እይ</summary>
                            <div class="table-responsive mt-2">
                                <table class="table separation-report__table">
                                    <thead><tr><th scope="col">ጊዜ</th><th scope="col" class="separation-report__count">ሠራተኞች</th><th scope="col" class="separation-report__count">የደረጃ ዕድገት</th><th scope="col" class="separation-report__count">ጡረታ</th><th scope="col" class="separation-report__count">መዝገቦች</th></tr></thead>
                                    <tbody>
                                        <?php foreach ($timeline as $group): ?>
                                            <tr><th scope="row"><?= $escape($group['label']) ?></th><td class="separation-report__count"><?= number_format((int) $group['people']) ?></td><td class="separation-report__count"><?= number_format((int) ($group['promotion'] ?? 0)) ?></td><td class="separation-report__count"><?= number_format((int) ($group['retirement'] ?? 0)) ?></td><td class="separation-report__count"><?= number_format((int) $group['records']) ?></td></tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    </section>
                    <?php endif; ?>

                    <section class="separation-report__section" aria-labelledby="separation-report-distribution-title">
                        <div class="separation-report__section-head">
                            <h2 id="separation-report-distribution-title">በሪፖርቱ የተካተቱ ሠራተኞች በምድብ</h2>
                            <select id="separation-report-dimension" class="custom-select custom-select-sm w-auto" aria-label="የግራፍ መለኪያ">
                                <?php foreach ($dimensionNames as $key => $label): ?><option value="<?= $escape($key) ?>"><?= $escape($label) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="separation-report__chart" id="separation-report-distribution-container"><canvas id="separation-report-distribution" role="img" aria-label="የሠራተኞች ብዛት በምድብ የሚያሳይ ግራፍ"></canvas></div>
                        <p id="separation-report-distribution-empty" class="separation-report__empty mb-0" hidden>በዚህ ምድብ መረጃ የለም።</p>
                        <details class="separation-report__chart-data">
                            <summary><i class="fas fa-table mr-1" aria-hidden="true"></i> የግራፉን ቁጥሮች እይ</summary>
                            <?php foreach ($breakdowns as $key => $groups): ?>
                                <div class="table-responsive mt-2" data-report-breakdown="<?= $escape($key) ?>">
                                    <table class="table separation-report__table">
                                        <thead><tr><th scope="col"><?= $escape($dimensionNames[$key]) ?></th><th scope="col" class="separation-report__count">ሠራተኞች</th><th scope="col" class="separation-report__count">መዝገቦች</th></tr></thead>
                                        <tbody>
                                            <?php foreach ($groups as $group): ?>
                                                <tr><th scope="row"><?= $escape($group['label']) ?></th><td class="separation-report__count"><?= number_format($group['people']) ?></td><td class="separation-report__count"><?= number_format($group['records']) ?></td></tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endforeach; ?>
                        </details>
                    </section>
                </div>
                <p class="small text-muted mb-3">በእያንዳንዱ ጊዜ ወይም ምድብ ሠራተኛው አንድ ጊዜ ይቆጠራል። አንድ ሠራተኛ ግን በተለያዩ ጊዜያት ወይም ምድቦች ሊታይ ይችላል።</p>
                <script type="application/json" id="separation-report-chart-data" nonce="<?= $escape($GLOBALS['nonce'] ?? '') ?>"><?= json_encode(
                    compact('timeline', 'breakdowns'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_QUOT | JSON_HEX_APOS | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE
                ) ?></script>
            <?php endif; ?>

            <section class="separation-report__section mb-3" aria-labelledby="separation-report-register-title">
                <div class="separation-report__section-head"><h2 id="separation-report-register-title">የመልቀቂያና ሽግግር ዝርዝር</h2></div>
                <?php if (!$rows): ?>
                    <p class="separation-report__empty mb-0">በመረጡት ማጣሪያ የሚታይ መዝገብ የለም።</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover separation-report__table">
                            <thead>
                                <tr>
                                    <th scope="col">ሠራተኛ</th><th scope="col">ፆታ</th><th scope="col">የአገልግሎት ዓመት</th><th scope="col">የትምህርት ደረጃ</th>
                                    <th scope="col">የሥራ መደብ</th><th scope="col">ምክንያት</th><th scope="col">የሚፀናበት ቀን</th><th scope="col">ሁኔታ</th><th scope="col">ተግባር</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $row): ?>
                                    <?php $destination = ($row['target_position_name'] ?? '') ?: ($row['destination_organization'] ?? ''); ?>
                                    <tr>
                                        <th scope="row">
                                            <?= $escape($row['employee_name']) ?>
                                            <div class="text-muted small font-weight-normal"><?= $escape($row['employee_code'] ?? '') ?></div>
                                            <?php if (!empty($row['applied_employee_code']) && $row['applied_employee_code'] !== ($row['employee_code'] ?? '')): ?>
                                                <div class="text-muted small font-weight-normal">አዲስ መለያ <?= $escape($row['applied_employee_code']) ?></div>
                                            <?php endif; ?>
                                        </th>
                                        <td><?= $escape($labelFor('sex', $row['sex'] ?? null)) ?></td>
                                        <td><?= is_numeric($row['service_years'] ?? null) ? number_format((int) $row['service_years']) : $escape($blank) ?></td>
                                        <td><?= $escape($labelFor('education', $row['education'] ?? null)) ?></td>
                                        <td><?= $escape($row['old_position_name'] ?? $blank) ?>
                                            <?php if ($destination !== ''): ?><div class="text-muted small">ወደ <?= $escape($destination) ?></div><?php endif; ?>
                                        </td>
                                        <td><?= $escape($labelFor('reason', $row['reason'] ?? null)) ?><div class="text-muted small"><?= $escape($labelFor('movement', $row['movement'] ?? null)) ?></div></td>
                                        <td class="text-nowrap"><?= $escape($formatDate($row['effective_date'] ?? null)) ?></td>
                                        <td><span class="badge badge-<?= $badges[$row['status']] ?? 'secondary' ?>"><?= $escape($labelFor('status', $row['status'] ?? null)) ?></span></td>
                                        <td><a class="btn btn-sm btn-outline-primary text-nowrap" href="<?= $escape($detailUrl . rawurlencode($row['id'])) ?>"><i class="fas fa-eye mr-1" aria-hidden="true"></i> ዝርዝር እይ</a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="separation-report__pager">
                        <span><?= number_format(($page - 1) * $pageSize + 1) ?>–<?= number_format(($page - 1) * $pageSize + count($rows)) ?> ከ <?= number_format($total) ?> መዝገቦች</span>
                        <?php if ($pages > 1): ?>
                            <nav aria-label="የሪፖርት ገጾች">
                                <ul class="pagination pagination-sm flex-wrap mb-0">
                                    <?php if ($page > 1): ?>
                                        <li class="page-item"><a class="page-link" href="<?= $escape($pageLink($page - 1)) ?>" rel="prev">ቀዳሚ</a></li>
                                    <?php endif; ?>
                                    <?php for ($number = max(1, $page - 2); $number <= min($pages, $page + 2); $number++): ?>
                                        <li class="page-item <?= $number === $page ? 'active' : '' ?>">
                                            <?php if ($number === $page): ?>
                                                <span class="page-link" aria-current="page"><?= $number ?></span>
                                            <?php else: ?>
                                                <a class="page-link" href="<?= $escape($pageLink($number)) ?>"><?= $number ?></a>
                                            <?php endif; ?>
                                        </li>
                                    <?php endfor; ?>
                                    <?php if ($page < $pages): ?>
                                        <li class="page-item"><a class="page-link" href="<?= $escape($pageLink($page + 1)) ?>" rel="next">ቀጣይ</a></li>
                                    <?php endif; ?>
                                </ul>
                            </nav>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>
</section>

<script src="<?= $escape($baseUrl . '/public/plugins/chart.js/Chart.min.js') ?>" defer></script>
<script src="<?= $escape($baseUrl . '/public/js/ethiopian-calendar.js') ?>" defer></script>
<script src="<?= $escape($baseUrl . '/public/js/employee-separation-report.js') ?>" defer></script>
