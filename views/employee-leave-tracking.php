<?php
// EmployeeOnleaveController::showLeaveTracking renders leave history, return reminders and action controls. Return and cancellation requests update Anual_rest_Model.
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$baseUrl = rtrim($_ENV['BASE_URL'], '/');
$employeeFilter = $employeeFilter ?? '';
$scope = $employeeFilter === '' ? [] : ['employee' => $employeeFilter];
$trackingUrl = $baseUrl . '/employee-leave-tracking';
$reportUrl = $baseUrl . '/employee-leave-report?' . http_build_query($scope + ['filter' => $filter]);
$editQuery = http_build_query(['filter' => $filter] + $scope);
$badges = [
    'scheduled' => 'secondary',
    'on_leave' => 'info',
    'due_today' => 'warning',
    'overdue' => 'danger',
    'returned' => 'success',
    'cancelled' => 'dark',
];
$changeLabels = ['cancel' => 'ፈቃድ ሰርዝ', 'delete' => 'መዝገብ አስወግድ'];
$filterIcons = [
    'all' => 'history', 'active' => 'calendar-alt', 'tomorrow' => 'calendar-day',
    'three_days' => 'clock', 'week' => 'calendar-week', 'returned' => 'calendar-check',
    'cancelled' => 'calendar-times',
];
?>

<section class="content" lang="am">
    <div class="container-fluid">
        <div class="card card-primary card-outline">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center">
                <h1 class="h6 m-0 font-weight-bold">የዓመት እረፍት መከታተያ</h1>
                <div class="mt-2 mt-sm-0">
                    <button type="button" class="btn btn-sm btn-primary" data-toggle="modal"
                            data-target="#employeeSearchModal" data-source="annual-leave-take">
                        <i class="fas fa-plus mr-1" aria-hidden="true"></i> ፈቃድ መዝግብ
                    </button>
                </div>
            </div>

            <div class="card-body">
                <?php if (!empty($loadError)): ?>
                    <p class="alert alert-danger mb-0" role="alert">የፈቃድ መዝገቦቹን መጫን አልተቻለም። እንደገና ይሞክሩ።</p>
                <?php else: ?>
                    <nav class="d-flex flex-wrap mb-3" aria-label="የመመለሻ ቀን ማጣሪያ">
                        <?php foreach ($filters as $key => $label): ?>
                            <a href="<?= $escape($trackingUrl . '?' . http_build_query($scope + ['filter' => $key])) ?>"
                               class="btn btn-sm <?= $key === $filter ? 'btn-primary' : 'btn-outline-primary' ?> mr-2 mb-2"
                               <?= $key === $filter ? 'aria-current="page"' : '' ?>>
                                <i class="fas fa-<?= $escape($filterIcons[$key] ?? 'filter') ?> mr-1" aria-hidden="true"></i> <?= $escape($label) ?> <span class="badge badge-light ml-1"><?= (int) ($counts[$key] ?? 0) ?></span>
                            </a>
                        <?php endforeach; ?>
                    </nav>

                    <div class="d-flex flex-wrap justify-content-between align-items-center mb-2">
                        <div class="mb-2">
                            <h2 class="h6 font-weight-bold m-0">የፈቃድ ታሪክ<?= $employeeName !== '' ? ' · ' . $escape($employeeName) : '' ?></h2>
                            <?php if ($employeeFilter !== ''): ?>
                                <a class="small" href="<?= $escape($trackingUrl . '?' . http_build_query(['filter' => $filter])) ?>">የሁሉንም ሠራተኞች ታሪክ አሳይ</a>
                            <?php endif; ?>
                        </div>
                        <div class="mb-2 d-flex flex-wrap" aria-label="የታሪክ ማውረጃዎች">
                            <a href="<?= $escape($reportUrl . '&format=pdf') ?>" class="btn btn-sm btn-outline-secondary mr-1" target="_blank" rel="noopener">
                                <i class="fas fa-file-pdf mr-1" aria-hidden="true"></i> PDF
                            </a>
                            <a href="<?= $escape($reportUrl . '&format=docx') ?>" class="btn btn-sm btn-outline-secondary mr-1">
                                <i class="fas fa-file-word mr-1" aria-hidden="true"></i> Word
                            </a>
                            <a href="<?= $escape($reportUrl . '&format=print') ?>" class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener">
                                <i class="fas fa-print mr-1" aria-hidden="true"></i> አትም
                            </a>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table id="annualLeaveHistory" class="table table-bordered table-striped table-sm mb-0" aria-label="የዓመት እረፍት ፈቃድ ታሪክ">
                            <thead class="thead-light">
                                <tr>
                                    <th scope="col">ሠራተኛ</th>
                                    <th scope="col">የወጡበት ቀን</th>
                                    <th scope="col">የታቀደው መመለሻ</th>
                                    <th scope="col">የተመለሱበት ቀን</th>
                                    <th scope="col">የተቀነሱ ቀናት</th>
                                    <th scope="col">መዝጋቢ</th>
                                    <th scope="col">ሁኔታ</th>
                                    <th scope="col">ተግባር</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($records as $record): ?>
                                    <?php
                                    $status = $record['status'];
                                    $badge = $badges[$status] ?? 'secondary';
                                    $untilReturn = (int) $record['days_until_return'];
                                    $employeeName = trim($record['employee_name'] ?? '') ?: '—';
                                    $historyUrl = $trackingUrl . '?' . http_build_query(['employee' => $record['employee_uuid']]);
                                    ?>
                                    <tr>
                                        <td>
                                            <a href="<?= $escape($historyUrl) ?>"><?= $escape($employeeName) ?></a>
                                            <div class="small text-muted"><?= $escape($record['employee_code'] ?? '') ?></div>
                                        </td>
                                        <td class="text-nowrap" data-order="<?= $escape($record['start_date']) ?>">
                                            <?= $escape($record['start_date_label'] ?? $record['start_date']) ?>
                                        </td>
                                        <td class="text-nowrap" data-order="<?= $escape($record['return_date']) ?>">
                                            <?= $escape($record['return_date_label'] ?? $record['return_date']) ?>
                                        </td>
                                        <td class="text-nowrap" data-order="<?= $escape($record['returned_date'] ?? '') ?>">
                                            <?= $escape($record['returned_date_label'] ?? $record['returned_date'] ?? '—') ?>
                                            <?php if (!empty($record['returned_by_name'])): ?>
                                                <div class="small text-muted"><?= $escape($record['returned_by_name']) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="font-weight-bold"><?= (int) $record['days_used'] ?> ቀናት</span>
                                            <?php if ($status === 'cancelled'): ?>
                                                <div class="small text-muted">ቀናቱ ወደ ቀሪ እረፍት ተመልሰዋል።</div>
                                            <?php endif; ?>
                                            <div class="small text-muted"><?= $escape($record['allocations'] ?? '') ?></div>
                                            <?php if ($record['excluded_date_labels']): ?>
                                                <div class="small text-muted">ያልተቆጠሩ ቀናት፦ <?= $escape(implode('፣ ', $record['excluded_date_labels'])) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= $escape(($record['registered_by_name'] ?? '') ?: '—') ?></td>
                                        <td>
                                            <span class="badge badge-<?= $badge ?>"><?= $escape($record['status_label']) ?></span>
                                            <?php if ($status === 'on_leave' && $untilReturn > 0): ?>
                                                <div class="small mt-1"><?= $untilReturn ?> <?= $untilReturn === 1 ? 'ቀን' : 'ቀናት' ?> ቀርቷል</div>
                                            <?php elseif ($status === 'overdue' && $untilReturn < 0): ?>
                                                <div class="small mt-1"><?= abs($untilReturn) ?> <?= $untilReturn === -1 ? 'ቀን' : 'ቀናት' ?> አልፏል</div>
                                            <?php elseif ($status === 'cancelled'): ?>
                                                <div class="small text-muted mt-1">
                                                    <?= $escape(implode(' · ', array_filter([$record['cancelled_date_label'] ?? '', $record['cancelled_by_name'] ?? '']))) ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($record['employee_can_return']): ?>
                                                <div class="d-flex flex-wrap">
                                                    <?php if ($status !== 'cancelled'): ?>
                                                        <a class="btn btn-sm btn-outline-primary text-nowrap mr-1 mb-1"
                                                           href="<?= $escape($baseUrl . '/employee-leave-edit/' . rawurlencode($record['usage_id']) . '?' . $editQuery) ?>">
                                                            <i class="fas fa-edit mr-1" aria-hidden="true"></i> አስተካክል
                                                        </a>
                                                    <?php endif; ?>
                                                    <?php if (in_array($status, ['on_leave', 'due_today', 'overdue'], true)): ?>
                                                        <button type="button" class="btn btn-sm btn-outline-success text-nowrap mr-1 mb-1"
                                                                data-toggle="modal" data-target="#annualLeaveReturnModal"
                                                                data-usage-id="<?= $escape($record['usage_id']) ?>" data-employee-name="<?= $escape($employeeName) ?>"
                                                                data-start-date="<?= $escape($record['start_date']) ?>">
                                                            <i class="fas fa-calendar-check mr-1" aria-hidden="true"></i> መመለሻ መዝግብ
                                                        </button>
                                                    <?php endif; ?>
                                                    <?php foreach ($changeLabels as $change => $label): ?>
                                                        <?php if ($change === 'cancel' && $status === 'cancelled') { continue; } ?>
                                                        <button type="button" class="btn btn-sm btn-outline-<?= $change === 'delete' ? 'danger' : 'secondary' ?> text-nowrap mr-1 mb-1"
                                                                data-toggle="modal" data-target="#annualLeaveChangeStatusModal" data-change="<?= $change ?>"
                                                                data-usage-id="<?= $escape($record['usage_id']) ?>" data-employee-name="<?= $escape($employeeName) ?>"
                                                                data-start-date-label="<?= $escape($record['start_date_label'] ?? $record['start_date']) ?>"
                                                                data-already-cancelled="<?= $status === 'cancelled' ? '1' : '0' ?>">
                                                            <i class="fas fa-<?= $change === 'delete' ? 'trash-alt' : 'ban' ?> mr-1" aria-hidden="true"></i> <?= $escape($label) ?>
                                                        </button>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php else: ?>
                                                <span class="text-muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<?php if (empty($loadError)): ?>
<div class="modal fade" id="annualLeaveReturnModal" tabindex="-1" role="dialog" aria-labelledby="annualLeaveReturnTitle" aria-hidden="true" lang="am">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <form id="annualLeaveReturnForm" class="modal-content" action="<?= $escape($baseUrl . '/employee-leave-return') ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="usage_id" value="">
            <input type="hidden" name="filter" value="<?= $escape($filter) ?>">
            <input type="hidden" name="employee" value="<?= $escape($employeeFilter) ?>">
            <div class="modal-header">
                <h2 class="modal-title h6 font-weight-bold mb-0" id="annualLeaveReturnTitle">ወደ ሥራ መመለስ መዝግብ</h2>
                <button type="button" class="close" data-dismiss="modal" aria-label="ዝጋ"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <p class="font-weight-bold" id="annualLeaveReturnedEmployee"></p>
                <div class="form-group mb-0">
                    <label for="annualLeaveActualReturn">የተመለሱበት ቀን (እ.ኤ.አ.)</label>
                    <input type="date" id="annualLeaveActualReturn" name="returned_date" class="form-control"
                           value="<?= $escape($today) ?>" max="<?= $escape($today) ?>" aria-describedby="annualLeaveReturnDaysHelp" required>
                    <small id="annualLeaveReturnDaysHelp" class="form-text text-muted">ቀናቱ በፈቃድ ምዝገባው የተመዘገቡበትን ክፍፍል ይዘው ይቆያሉ።</small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-dismiss="modal"><i class="fas fa-arrow-left mr-1" aria-hidden="true"></i> ተመለስ</button>
                <button type="submit" class="btn btn-success"><i class="fas fa-check-circle mr-1" aria-hidden="true"></i> መመለሻውን አስቀምጥ</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="annualLeaveChangeStatusModal" tabindex="-1" role="dialog"
     aria-labelledby="annualLeaveChangeStatusTitle" aria-describedby="annualLeaveChangeStatusMessage" aria-hidden="true" lang="am">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <form id="annualLeaveChangeStatusForm" class="modal-content" action="<?= $escape($baseUrl . '/employee-leave-change-status') ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="usage_id" value="">
            <input type="hidden" name="action" value="">
            <input type="hidden" name="filter" value="<?= $escape($filter) ?>">
            <input type="hidden" name="employee" value="<?= $escape($employeeFilter) ?>">
            <div class="modal-header">
                <h2 class="modal-title h6 font-weight-bold mb-0" id="annualLeaveChangeStatusTitle"></h2>
                <button type="button" class="close" data-dismiss="modal" aria-label="ዝጋ"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <p class="font-weight-bold mb-2" id="annualLeaveChangeStatusEmployee"></p>
                <p class="mb-0" id="annualLeaveChangeStatusMessage"></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-dismiss="modal"><i class="fas fa-arrow-left mr-1" aria-hidden="true"></i> ተመለስ</button>
                <button type="submit" class="btn btn-danger" id="annualLeaveChangeStatusConfirm"><i class="fas fa-ban mr-1" aria-hidden="true"></i> <span></span></button>
            </div>
        </form>
    </div>
</div>

<script nonce="<?= $escape($GLOBALS['nonce'] ?? '') ?>">
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('annualLeaveReturnForm');
    const actualReturn = form.elements.returned_date;
    const employeeName = document.getElementById('annualLeaveReturnedEmployee');

    $('#annualLeaveReturnModal').on('show.bs.modal', (event) => {
        const record = event.relatedTarget?.dataset;
        if (!record?.usageId) {
            event.preventDefault();
            return;
        }

        form.elements.usage_id.value = record.usageId;
        employeeName.textContent = record.employeeName;
        actualReturn.min = record.startDate;
        actualReturn.value = actualReturn.max;
    });

    const changeForm = document.getElementById('annualLeaveChangeStatusForm');
    const changeTitle = document.getElementById('annualLeaveChangeStatusTitle');
    const changeEmployee = document.getElementById('annualLeaveChangeStatusEmployee');
    const changeMessage = document.getElementById('annualLeaveChangeStatusMessage');
    const confirmChange = document.getElementById('annualLeaveChangeStatusConfirm');
    const changeLabels = <?= json_encode($changeLabels, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;

    $('#annualLeaveChangeStatusModal').on('show.bs.modal', (event) => {
        const record = event.relatedTarget?.dataset;
        if (!record?.usageId || !['cancel', 'delete'].includes(record.change)) {
            event.preventDefault();
            return;
        }

        changeForm.elements.usage_id.value = record.usageId;
        changeForm.elements.namedItem('action').value = record.change;
        changeEmployee.textContent = `${record.employeeName} · ${record.startDateLabel}`;
        confirmChange.querySelector('i').className = 'fas fa-' + (record.change === 'delete' ? 'trash-alt' : 'ban') + ' mr-1';
        confirmChange.querySelector('span').textContent = changeLabels[record.change];

        if (record.change === 'cancel') {
            changeTitle.textContent = 'ፈቃዱን ይሰርዙ?';
            changeMessage.textContent = 'የተቀነሱት ቀናት ወደ ቀሪ እረፍት ይመለሳሉ። ፈቃዱ በታሪኩ ውስጥ ተሰርዟል ተብሎ ይታያል።';
        } else {
            changeTitle.textContent = 'መዝገቡን ያስወግዱ?';
            changeMessage.textContent = record.alreadyCancelled === '1'
                ? 'የተቀነሱት ቀናት አስቀድመው ተመልሰዋል። መዝገቡ ከሚታየው የፈቃድ ታሪክ ይወገዳል።'
                : 'የተቀነሱት ቀናት ወደ ቀሪ እረፍት ይመለሳሉ። መዝገቡ ከሚታየው የፈቃድ ታሪክ ይወገዳል።';
        }
    });

    $('#annualLeaveHistory').DataTable({
        autoWidth: false,
        deferRender: true,
        order: [],
        columnDefs: [{ targets: -1, orderable: false, searchable: false }],
        language: {
            emptyTable: 'የተመዘገበ ፈቃድ የለም።',
            zeroRecords: 'ምንም የሚዛመድ መረጃ አልተገኘም።',
            search: 'ፈልግ፦',
            lengthMenu: 'በአንድ ገጽ _MENU_',
            info: 'ከ _TOTAL_ ውስጥ _START_–_END_',
            infoEmpty: 'የሚታይ መዝገብ የለም።',
            paginate: { next: 'ቀጣይ', previous: 'ቀዳሚ' }
        }
    });
});
</script>
<?php endif; ?>
