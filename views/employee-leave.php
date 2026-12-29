<?php
// EmployeeOnleaveController::showOnLeavePage supplies entitlement years and balances. Annual leave create/edit/delete actions go through Teddyroutes.php.
use App\Helpers\EthiopianDateHelper;

$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$baseUrl = rtrim($_ENV['BASE_URL'], '/');
$employeeName = trim(implode(' ', [
    $employee['first_name'] ?? '',
    $employee['father_name'] ?? '',
    $employee['g_father_name'] ?? '',
]));
$yearCounts = array_count_values(array_column($anualRestData, 'budget_year'));
$duplicateYears = array_keys(array_filter($yearCounts, static fn (int $count): bool => $count > 1));
rsort($duplicateYears, SORT_NUMERIC);
?>

<section class="content">
    <div class="container-fluid">
        <div class="card shadow-sm border-0 card-primary card-outline">
            <div class="card-header bg-white d-flex flex-wrap align-items-center justify-content-between py-2">
                <h6 class="m-0 font-weight-bold text-dark"><?= $escape($employeeName) ?> የዓመት እረፍት</h6>
                <div>
                    <a href="<?= $escape($baseUrl . '/employee-leave-list') ?>" class="btn btn-sm btn-outline-secondary">
                        <i class="fas fa-list mr-1" aria-hidden="true"></i> የተመዘገበ ዝርዝር
                    </a>
                    <a href="<?= $escape($baseUrl . '/employee-leave-tracking?employee=' . rawurlencode($employee['uuid'])) ?>"
                       class="btn btn-sm btn-outline-secondary"><i class="fas fa-history mr-1" aria-hidden="true"></i> የእረፍት ታሪክ</a>
                    <?php if ($availableDays > 0): ?>
                        <a href="<?= $escape($baseUrl . '/employee-leave-take/' . rawurlencode($employee['uuid'])) ?>"
                           class="btn btn-sm btn-success"><i class="fas fa-calendar-plus mr-1" aria-hidden="true"></i> ፈቃድ መውጣት መዝግብ</a>
                    <?php endif; ?>
                    <button type="button" class="btn btn-sm btn-primary" data-toggle="modal" data-target="#annualLeaveModal">
                        <i class="fas fa-plus mr-1" aria-hidden="true"></i> የዓመት እረፍት መዝግብ
                    </button>
                </div>
            </div>

            <div class="card-body">
                <div class="border rounded p-3 mb-3">
                    <div class="font-weight-bold">መጠቀም የሚቻል የዓመት እረፍት፦ <?= $availableDays ?> ቀናት</div>
                    <div class="small text-muted">የበጀት ዓመታት፦ <?= $escape(implode('፣ ', $eligibleYears)) ?> ዓ.ም.</div>
                </div>
                <?php if ($duplicateYears): ?>
                    <div class="alert alert-warning" role="alert">
                        በ<strong><?= $escape(implode('፣ ', $duplicateYears)) ?></strong> የበጀት ዓመት ከአንድ በላይ መዝገብ አለ።
                        መዝገቦቹን አረጋግጠው ለእያንዳንዱ ዓመት ትክክለኛውን መዝገብ ብቻ ያስቀሩ።
                        <?php if (array_intersect($duplicateYears, $eligibleYears)): ?>
                            ማጣራት የሚጠይቁ ቀናት በአሁኑ ድምር አልተካተቱም።
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <table id="example1" data-empty-msg="ምንም የዓመት እረፍት አልተመዘገበም።"
                       class="table table-bordered table-striped table-hover small mb-0">
                    <thead class="thead-light">
                        <tr>
                            <th scope="col">#</th>
                            <th scope="col">የበጀት ዓመት (ዓ.ም.)</th>
                            <th scope="col">የተመዘገቡ ቀናት</th>
                            <th scope="col">የተቀነሱ ቀናት</th>
                            <th scope="col">ቀሪ ቀናት</th>
                            <th scope="col">ሁኔታ</th>
                            <th scope="col">የተመዘገበበት ቀን</th>
                            <th scope="col">መዝጋቢ</th>
                            <th scope="col">ተግባር</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($anualRestData as $index => $rest): ?>
                            <?php
                            $registeredDate = substr($rest['registered_date'] ?? '', 0, 10);
                            $date = EthiopianDateHelper::parseGregorianDate($registeredDate);
                            $registeredDateLabel = '—';
                            if ($date) {
                                $ethiopianDate = EthiopianDateHelper::toEthCalendar(
                                    $date->format('j'),
                                    $date->format('n'),
                                    $date->format('Y')
                                );
                                $registeredDateLabel = EthiopianDateHelper::getMonthName($ethiopianDate['month'])
                                    . ' ' . $ethiopianDate['day'] . ' ' . $ethiopianDate['year'];
                            }
                            $registrar = trim((string) ($rest['registered_by_name'] ?? ''));
                            if ($registrar === '') {
                                $registrar = trim((string) ($rest['registered_by'] ?? ''));
                            }
                            $year = (int) $rest['budget_year'];
                            $eligible = in_array($year, $eligibleYears, true);
                            $usedDays = (int) $rest['used_days'];
                            $remainingDays = max(0, (int) $rest['remaining_days']);
                            [$status, $badge] = match (true) {
                                $year > $eligibleYears[0] => ['የወደፊት በጀት ዓመት', 'secondary'],
                                $remainingDays === 0 => ['ጥቅም ላይ ውሏል', 'secondary'],
                                !$eligible => ['ጊዜው ያለፈ (የተቃጠለ)', 'secondary'],
                                $yearCounts[$year] > 1 => ['ማጣራት የሚጠይቅ', 'warning'],
                                default => ['መጠቀም የሚቻል', 'success'],
                            };
                            ?>
                            <tr>
                                <td><?= $index + 1 ?></td>
                                <td><?= $escape($rest['budget_year']) ?></td>
                                <td><?= $escape($rest['restaamout']) ?></td>
                                <td><?= $usedDays ?></td>
                                <td><?= $remainingDays ?></td>
                                <td><span class="badge badge-<?= $badge ?>"><?= $escape($status) ?></span></td>
                                <td data-order="<?= $escape($registeredDate) ?>"><?= $escape($registeredDateLabel) ?></td>
                                <td><?= $escape($registrar === '' ? '—' : $registrar) ?></td>
                                <td class="text-nowrap">
                                    <?php if ($eligible): ?>
                                        <button type="button" class="btn btn-sm btn-outline-primary"
                                                data-toggle="modal" data-target="#annualLeaveModal"
                                                data-record-id="<?= $escape($rest['rest_table_id']) ?>"
                                                data-budget-year="<?= $escape($rest['budget_year']) ?>"
                                                data-leave-days="<?= $escape($rest['restaamout']) ?>"
                                                data-has-usage-history="<?= (int) $rest['has_usage_history'] ?>"
                                                data-used-days="<?= $usedDays ?>">
                                            <i class="fas fa-edit mr-1" aria-hidden="true"></i> አስተካክል
                                        </button>
                                    <?php endif; ?>
                                    <?php if ($usedDays === 0): ?>
                                        <button type="button" class="btn btn-sm btn-outline-danger"
                                                data-toggle="modal" data-target="#deleteAnnualLeaveModal"
                                                data-record-id="<?= $escape($rest['rest_table_id']) ?>"
                                                data-budget-year="<?= $escape($rest['budget_year']) ?>">
                                            <i class="fas fa-trash-alt mr-1" aria-hidden="true"></i> ሰርዝ
                                        </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</section>

<div class="modal fade" id="annualLeaveModal" tabindex="-1" aria-labelledby="annualLeaveModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="addAnnualLeaveForm" action="<?= $escape($baseUrl . '/employee-rest-store') ?>"
              data-update-action="<?= $escape($baseUrl . '/employee-rest-update') ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="employee_uuid" value="<?= $escape($employee['uuid']) ?>">
            <input type="hidden" name="rest_table_id" value="">
            <div class="modal-header">
                <h6 class="modal-title font-weight-bold" id="annualLeaveModalLabel">አዲስ ያልተጠቀመ የዓመት እረፍት መዝግብ</h6>
                <button type="button" class="close" data-dismiss="modal" aria-label="ዝጋ"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <div class="form-row">
                    <div class="col-md-6 form-group">
                        <label for="budget_year">የበጀት ዓመት (ዓ.ም.)</label>
                        <select name="budget_year" id="budget_year" class="form-control form-control-sm" required>
                            <option value="">በጀት ዓመት ይምረጡ</option>
                            <?php foreach ($eligibleYears as $year): ?>
                                <option value="<?= $escape($year) ?>"><?= $escape($year) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6 form-group">
                        <label for="leave_days">የዓመት እረፍት ብዛት (በቀን)</label>
                        <input type="number" name="leave_days" id="leave_days" class="form-control form-control-sm"
                               min="1" max="30" placeholder="ከ 1 እስከ 30" required>
                    </div>
                </div>
                <p class="small text-muted mb-0">
                    በአንድ በጀት ዓመት እስከ <strong>30 ቀናት</strong> ይመዘገባሉ።
                    የ3 ተከታታይ ዓመታት ድምር ከ <strong>90 ቀናት</strong> መብለጥ የለበትም።
                </p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default btn-sm" data-dismiss="modal"><i class="fas fa-times mr-1" aria-hidden="true"></i> ዝጋ</button>
                <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-save mr-1" aria-hidden="true"></i> መረጃውን አስቀምጥ</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="deleteAnnualLeaveModal" tabindex="-1" aria-labelledby="deleteAnnualLeaveModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" action="<?= $escape($baseUrl . '/employee-rest-delete') ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="employee_uuid" value="<?= $escape($employee['uuid']) ?>">
            <input type="hidden" name="rest_table_id" value="">
            <div class="modal-header">
                <h6 class="modal-title font-weight-bold" id="deleteAnnualLeaveModalLabel">የእረፍት ምዝገባ ማስወገድ</h6>
                <button type="button" class="close" data-dismiss="modal" aria-label="ዝጋ"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                የ<strong id="deleteAnnualLeaveYear"></strong> በጀት ዓመት የእረፍት ምዝገባን ማስወገድ ይፈልጋሉ?
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default btn-sm" data-dismiss="modal"><i class="fas fa-arrow-left mr-1" aria-hidden="true"></i> ተመለስ</button>
                <button type="submit" class="btn btn-danger btn-sm"><i class="fas fa-trash-alt mr-1" aria-hidden="true"></i> አዎ፣ አስወግድ</button>
            </div>
        </form>
    </div>
</div>

<script nonce="<?= $escape($GLOBALS['nonce']) ?>">
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('addAnnualLeaveForm');
    const storeAction = form.getAttribute('action');
    const title = document.getElementById('annualLeaveModalLabel');
    const storeTitle = title.textContent;
    const yearField = form.elements.budget_year;

    $('#annualLeaveModal').on('show.bs.modal', function (event) {
        const record = event.relatedTarget?.dataset || {};
        const editing = Boolean(record.recordId);
        form.reset();
        form.elements.leave_days.min = '1';
        form.action = editing ? form.dataset.updateAction : storeAction;
        title.textContent = editing ? 'የዓመት እረፍት ምዝገባ አስተካክል' : storeTitle;
        form.elements.rest_table_id.value = record.recordId || '';

        if (editing) {
            yearField.value = record.budgetYear;
            form.elements.leave_days.value = record.leaveDays;
            form.elements.leave_days.min = String(Math.max(1, Number(record.usedDays || 0)));
        }
        const keepsOriginalYear = editing && record.hasUsageHistory === '1';
        for (const option of yearField.options) {
            option.disabled = keepsOriginalYear && option.value !== record.budgetYear;
        }
    });

    $('#deleteAnnualLeaveModal').on('show.bs.modal', function (event) {
        const record = event.relatedTarget?.dataset || {};
        this.querySelector('input[name="rest_table_id"]').value = record.recordId || '';
        document.getElementById('deleteAnnualLeaveYear').textContent = record.budgetYear || '';
    });
});
</script>
