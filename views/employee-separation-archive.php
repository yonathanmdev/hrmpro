<?php
// EmployeeArchiveController::show supplies the archived profile, preserved salary and related records. Attachment links use employee-separation-archive-file.
use App\Helpers\EthiopianDateHelper;

$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$display = static fn ($value): string => $value === null || $value === '' ? '—' : (string) $value;
$dateLabel = static function (?string $value): string {
    $date = EthiopianDateHelper::parseGregorianDate(substr($value ?? '', 0, 10));
    if (!$date) {
        return '—';
    }
    $ethiopian = EthiopianDateHelper::toEthCalendar($date->format('j'), $date->format('n'), $date->format('Y'));
    return sprintf('%02d/%02d/%04d ዓ.ም.', $ethiopian['day'], $ethiopian['month'], $ethiopian['year']);
};
$status = static fn (string $code): string => match ($code) {
    'pending' => 'ማጽደቅ የሚጠብቅ',
    'approved' => 'የጸደቀ',
    'rejected' => 'ውድቅ የተደረገ',
    'completed' => 'የተጠናቀቀ',
    'cleared', 'released' => 'የተነሳ',
    'active' => 'በሥራ ላይ',
    'manually_confirmed' => 'ተረጋግጧል',
    default => $code,
};
$baseUrl = rtrim($_ENV['BASE_URL'], '/');
$separationId = rawurlencode($employee['separation_id']);
$requestUrl = $baseUrl . '/employee-separation-request/' . $separationId;
$attachmentUrl = static fn (string $kind, string $id = ''): string =>
    $baseUrl . '/employee-separation-archive-file/' . $separationId
    . '?' . http_build_query(['kind' => $kind, 'attachment' => $id]);
$attachmentLink = static fn (string $kind, string $id): array => ['url' => $attachmentUrl($kind, $id), 'label' => 'ፋይሉን ክፈት'];

$profileTitle = 'የተመዘገበ የሠራተኛ መረጃ';
$profileBackUrl = $requestUrl;
$profileFileUrls = [
    'image' => $attachmentUrl('image'),
    'profile' => $attachmentUrl('profile'),
    'guarantor' => $attachmentUrl('guarantor'),
];
$additionalProfile = [
    'የእናት ስም' => $employee['mother_name'],
    'የመደብ መለያ ቁጥር' => $employee['job_identifier_no'],
    'የመደብ ደረጃ' => $employee['dereja'],
    'የብቃት ሁኔታ' => $employee['competency_situation'],
    'የፋይሎች ብዛት' => $employee['no_of_files_in_folder'],
    'የምዝገባ ቀን' => $dateLabel($employee['rdate']),
    'ምዝገባው የጸደቀበት ቀን' => $dateLabel($employee['reg_approve_date']),
    'ማስታወሻ' => $employee['remark'],
];
$groups = [
    ['ተያያዥ ሰነዶች', ['የሰነድ ዓይነት', 'ተመዝግቦ የገባበት ቀን', 'ፋይል'],
        array_map(static fn (array $row): array => [
            $row['entity_type'], $dateLabel($row['created_at']),
            $row['file_url'] ? $attachmentLink('document', $row['id']) : null,
        ], $history['documents'])],
    ['የሥራ ልምድ', ['መሥሪያ ቤት', 'የሥራ መደብ', 'አይነት', 'ከ', 'እስከ'],
        array_map(static fn (array $row): array => [
            $row['company_name'], $row['job_title'], $row['employment_type'],
            $dateLabel($row['start_date']), $dateLabel($row['end_date']),
        ], $history['experiences'])],
    ['የዓመት ፈቃድ ቀናት', ['የበጀት ዓመት', 'የተመዘገበ', 'የተቀነሰ', 'ቀሪ'],
        array_map(static fn (array $row): array => [
            $row['budget_year'], $row['restaamout'], $row['used_days'], max(0, $row['remaining_days']),
        ], $history['leaveBalances'])],
    ['የተወሰዱ ፈቃዶች', ['የመነሻ ቀን', 'የመመለሻ ቀን', 'የተመለሱበት', 'ቀናት', 'የተሰረዘበት'],
        array_map(static fn (array $row): array => [
            $dateLabel($row['start_date']), $dateLabel($row['return_date']), $dateLabel($row['returned_date']),
            $row['days'], $dateLabel($row['cancelled_at']),
        ], $history['leaveUsages'])],
    ['የትምህርት ዕድል', ['አይነት', 'የስምምነት ቀን', 'ማብቂያ', 'ሁኔታ'],
        array_map(static fn (array $row): array => [
            $row['scholarship_type'], $dateLabel($row['agreement_date']), $dateLabel($row['end_date']), $status($row['status']),
        ], $history['scholarships'])],
    ['የዕዳ እገዳ', ['አይነት', 'ምክንያት', 'ከ', 'እስከ', 'መጠን', 'ሁኔታ'],
        array_map(static fn (array $row): array => [
            $row['debt_suspension_type'], $row['reason'], $dateLabel($row['start_date']), $dateLabel($row['end_date']),
            $row['amount_suspended'], $status($row['status']),
        ], $history['debts'])],
    ['ዋስትና', ['የዋስትና አይነት', 'ተቀባይ', 'ሰው', 'የምዝገባ ቀን', 'ሁኔታ'],
        array_map(static fn (array $row): array => [
            $row['warranty_type'], $row['to_whom'], $row['the_person'], $dateLabel($row['created_at']), $status($row['status']),
        ], $history['warranties'])],
    ['የBSC ዕቅድ', ['የምዘና ወቅት', 'የበጀት ዓመት', 'ቀን', 'ፋይል'],
        array_map(static fn (array $row): array => [
            $row['season_name'], $row['fiscal_year'], $dateLabel($row['uploaded_at']),
            $row['file_path'] ? $attachmentLink('plan', $row['id']) : $status($row['attachment_status'] ?? ''),
        ], $history['plans'])],
    ['የብቃት ምዘና', ['የምዘና ወቅት', 'የበጀት ዓመት', 'ውጤት', 'ቀን', 'ፋይል'],
        array_map(static fn (array $row): array => [
            $row['season_name'], $row['fiscal_year'], $row['efficiency_mark'], $dateLabel($row['created_at']),
            $row['file_path'] ? $attachmentLink('evaluation', $row['id']) : null,
        ], $history['evaluations'])],
];
?>

<section class="content" lang="am">
    <div class="container-fluid">
        <div class="card card-primary card-outline">
            <div class="card-header d-flex flex-wrap align-items-center justify-content-between">
                <h1 class="h6 font-weight-bold m-0">የመልቀቂያ ማህደር</h1>
                <div class="mt-2 mt-sm-0">
                    <a class="btn btn-sm btn-outline-secondary" href="<?= $escape($requestUrl) ?>"><i class="fas fa-clipboard-list mr-1" aria-hidden="true"></i> የመልቀቂያ ጥያቄ</a>
                    <a class="btn btn-sm btn-outline-primary" href="<?= $escape($baseUrl . '/employee-experience-letter/' . rawurlencode($employee['uuid'])) ?>"><i class="fas fa-file-alt mr-1" aria-hidden="true"></i> የሥራ ልምድ ደብዳቤ</a>
                </div>
            </div>
            <div class="card-body">
                <dl class="row mb-0">
                    <div class="col-md-4 mb-2">
                        <dt>መሥሪያ ቤት</dt>
                        <dd class="mb-0"><?= $escape($employee['organization_name']) ?></dd>
                        <?php if ($employee['branch_name'] !== $employee['organization_name']): ?>
                            <dd class="small text-muted mb-0"><?= $escape($employee['branch_name']) ?></dd>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-4 mb-2">
                        <dt>የመልቀቂያ ቀን</dt>
                        <dd class="mb-0"><?= $escape($dateLabel($employee['effective_date'])) ?></dd>
                    </div>
                    <div class="col-md-4 mb-2">
                        <dt>ወደ ማህደር የገባበት ቀን</dt>
                        <dd class="mb-0"><?= $escape($dateLabel($employee['archived_at'])) ?></dd>
                    </div>
                </dl>
            </div>
        </div>
    </div>
</section>

<?php require __DIR__ . '/employee-views.php'; ?>

<section class="content" lang="am">
    <div class="container-fluid">
        <div class="card card-outline card-secondary">
            <div class="card-header"><h2 class="h6 font-weight-bold m-0">የመዝገብ ዝርዝር</h2></div>
            <div class="card-body">
                <dl class="row mb-0">
                    <?php foreach ($additionalProfile as $label => $value): ?>
                        <div class="col-md-4 mb-2">
                            <dt><?= $escape($label) ?></dt>
                            <dd class="mb-0"><?= $escape($display($value)) ?></dd>
                        </div>
                    <?php endforeach; ?>
                </dl>
            </div>
        </div>
        <?php foreach ($groups as [$heading, $columns, $rows]): ?>
            <?php if ($rows === []) { continue; } ?>
            <div class="card card-outline card-secondary">
                <div class="card-header"><h2 class="h6 font-weight-bold m-0"><?= $escape($heading) ?></h2></div>
                <div class="table-responsive">
                    <table class="table table-sm table-striped mb-0">
                        <thead class="thead-light">
                            <tr>
                                <?php foreach ($columns as $column): ?>
                                    <th scope="col"><?= $escape($column) ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <?php foreach ($row as $cell): ?>
                                        <td>
                                            <?php if (is_array($cell)): ?>
                                                <a href="<?= $escape($cell['url']) ?>" target="_blank" rel="noopener"><?= $escape($cell['label']) ?></a>
                                            <?php else: ?>
                                                <?= $escape($display($cell)) ?>
                                            <?php endif; ?>
                                        </td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</section>
