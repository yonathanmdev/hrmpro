<?php
// EmployeeOnleaveController supplies leave balances, Ethiopian date fields and the usage form. The inline script below previews charged days, off-days and the calculated return; Anual_rest_Model validates and records them.
use App\Helpers\EthiopianDateHelper;

$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$baseUrl = rtrim($_ENV['BASE_URL'], '/');
$employeeUuid = rawurlencode($employee['uuid']);
$employeeName = trim(implode(' ', [
    $employee['first_name'] ?? '',
    $employee['father_name'] ?? '',
    $employee['g_father_name'] ?? '',
]));
$editing = isset($usage['id']);
$hasActualReturn = $editing && !empty($usage['returned_date']);
$allocatedDays = $usage['allocations'] ?? [];
$previousCharge = static fn (array $balance): int => (int) ($balance['allocated_days'] ?? $allocatedDays[$balance['budget_year']] ?? 0);
$chargeLimit = static fn (array $balance): int => (int) ($balance['editable_days'] ?? ((int) $balance['remaining_days'] + $previousCharge($balance)));
$availableDays = array_sum(array_map($chargeLimit, $balances));
$is_employee_leave_take_page = $editing || $availableDays > 0;
$draft = $draft ?? [];
$startDate = $draft['start_date'] ?? $usage['start_date'] ?? $today;
$returnDate = $draft['return_date'] ?? $usage['return_date'] ?? '';
$actualReturnDate = $draft['returned_date'] ?? $usage['returned_date'] ?? '';
$draftDays = $draft['days'] ?? $allocatedDays;
$automaticReturn = $draft['automatic_return'] ?? ($returnDate === '');
$excludedDates = array_unique(array_filter($draft['excluded_dates'] ?? $usage['excluded_dates'] ?? [], static function ($value): bool {
    $date = EthiopianDateHelper::parseGregorianDate($value);
    return $date && (int) $date->format('N') <= 5;
}));
$historyContext = $editing
    ? array_filter(['filter' => $trackingFilter ?? '', 'employee' => $employeeFilter ?? ''])
    : ['employee' => $employee['uuid']];
$historyUrl = $baseUrl . '/employee-leave-tracking';
if ($historyContext) {
    $historyUrl .= '?' . http_build_query($historyContext);
}
$balanceUrl = $baseUrl . '/employee-leave/' . $employeeUuid;
$formUrl = $baseUrl . ($editing ? '/employee-leave-edit-store' : '/employee-leave-take-store');
$dateColumn = $hasActualReturn ? 'col-md-4' : 'col-md-6';
$ethiopianDateValue = static function (string $value): string {
    $date = EthiopianDateHelper::parseGregorianDate($value);
    if (!$date) {
        return '';
    }
    $ethiopian = EthiopianDateHelper::toEthCalendar($date->format('j'), $date->format('n'), $date->format('Y'));
    return sprintf('%02d/%02d/%04d', $ethiopian['day'], $ethiopian['month'], $ethiopian['year']);
};
?>

<section class="content" lang="am">
    <div class="container-fluid">
        <div class="card card-primary card-outline">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center">
                <h1 class="h6 m-0 font-weight-bold"><?= $editing ? 'የዓመት እረፍት ፈቃድ አስተካክል' : 'የዓመት እረፍት ፈቃድ መዝግብ' ?></h1>
                <div class="mt-2 mt-sm-0">
                    <a href="<?= $escape($balanceUrl) ?>" class="btn btn-sm btn-outline-secondary">
                        <i class="fas fa-list mr-1" aria-hidden="true"></i> የቀሪ እረፍት መዝገብ
                    </a>
                    <a href="<?= $escape($historyUrl) ?>" class="btn btn-sm btn-outline-secondary">
                        <i class="fas fa-history mr-1" aria-hidden="true"></i> የፈቃድ ታሪክ
                    </a>
                </div>
            </div>

            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-center border-bottom pb-3 mb-3">
                    <div>
                        <h2 class="h6 font-weight-bold mb-1"><?= $escape($employeeName) ?></h2>
                        <div class="small text-muted"><?= $escape($employee['employee_id'] ?? '') ?></div>
                    </div>
                    <div class="text-primary font-weight-bold">
                        <?= $editing ? 'ለዚህ ፈቃድ መጠቀም የሚቻሉ ቀናት' : 'መጠቀም የሚቻል እረፍት' ?>፦ <?= $availableDays ?> ቀናት
                    </div>
                </div>

                <?php if (!$is_employee_leave_take_page): ?>
                    <p class="alert alert-info mb-0">ለዚህ ሠራተኛ አሁን ለፈቃድ የሚውል የተመዘገበ ቀሪ እረፍት የለም።</p>
                <?php else: ?>
                    <form id="annualLeaveTakeForm" action="<?= $escape($formUrl) ?>" method="post">
                        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                        <input type="hidden" name="employee_uuid" value="<?= $escape($employee['uuid']) ?>">
                        <?php if ($editing): ?>
                            <input type="hidden" name="usage_id" value="<?= $escape($usage['id']) ?>">
                            <input type="hidden" name="filter" value="<?= $escape($trackingFilter ?? '') ?>">
                            <input type="hidden" name="employee" value="<?= $escape($employeeFilter ?? '') ?>">
                        <?php endif; ?>

                        <div class="form-row">
                            <div class="<?= $dateColumn ?> form-group">
                                <label for="annualLeaveStartDate">የእረፍት መጀመሪያ ቀን (ዓ.ም.)</label>
                                <input type="text" class="ethiopian-date form-control" id="annualLeaveStartDate"
                                       data-gregorian="#annualLeaveStartGregorian" value="<?= $escape($ethiopianDateValue($startDate)) ?>"
                                       placeholder="ቀን/ወር/ዓ.ም ይምረጡ" aria-describedby="annualLeaveDateError"
                                       aria-required="true" readonly style="background-color: #fff; cursor: pointer;">
                                <input type="hidden" id="annualLeaveStartGregorian" name="start_date" value="<?= $escape($startDate) ?>">
                            </div>
                            <div class="<?= $dateColumn ?> form-group">
                                <label for="annualLeaveReturnDate"><?= $hasActualReturn ? 'የታቀደ የመመለሻ ቀን (ዓ.ም.)' : 'ወደ ሥራ የመመለሻ ቀን (ዓ.ም.)' ?></label>
                                <input type="text" class="ethiopian-date form-control" id="annualLeaveReturnDate"
                                       data-gregorian="#annualLeaveReturnGregorian" value="<?= $escape($ethiopianDateValue($returnDate)) ?>"
                                       placeholder="ቀን/ወር/ዓ.ም ይምረጡ" aria-describedby="annualLeaveReturnHelp annualLeaveDateError"
                                       aria-required="true" readonly style="background-color: #fff; cursor: pointer;">
                                <input type="hidden" id="annualLeaveReturnGregorian" name="return_date" value="<?= $escape($returnDate) ?>">
                                <div class="form-check mt-2">
                                    <input type="checkbox" class="form-check-input" id="annualLeaveAutomaticReturn"
                                           name="automatic_return" value="1" <?= $automaticReturn ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="annualLeaveAutomaticReturn">የመመለሻ ቀኑን በራስ-ሰር አስላ</label>
                                </div>
                                <small id="annualLeaveReturnHelp" class="form-text text-muted">የሚቀነሱትን ቀናት ሲያስገቡ ይሞላል። ሌላ ቀን ለመምረጥ የቀን መስኩን ይጫኑ።</small>
                            </div>
                            <?php if ($hasActualReturn): ?>
                                <div class="<?= $dateColumn ?> form-group">
                                    <label for="annualLeaveActualReturnDate">ወደ ሥራ የተመለሱበት ቀን (ዓ.ም.)</label>
                                    <input type="text" class="ethiopian-date form-control" id="annualLeaveActualReturnDate"
                                           data-gregorian="#annualLeaveActualReturnGregorian" data-today="<?= $escape($today) ?>"
                                           value="<?= $escape($ethiopianDateValue($actualReturnDate)) ?>"
                                           placeholder="ቀን/ወር/ዓ.ም ይምረጡ" aria-describedby="annualLeaveDateError"
                                           aria-required="true" readonly style="background-color: #fff; cursor: pointer;">
                                    <input type="hidden" id="annualLeaveActualReturnGregorian" name="returned_date" value="<?= $escape($actualReturnDate) ?>">
                                </div>
                            <?php endif; ?>
                        </div>
                        <p id="annualLeaveDateError" class="small text-danger" role="alert" hidden></p>

                        <div class="form-group mb-3">
                            <label for="annualLeaveExcludedDate">የማይቆጠር ቀን ጨምር (ዓ.ም.)</label>
                            <input type="text" class="ethiopian-date form-control col-md-6" id="annualLeaveExcludedDate"
                                   data-gregorian="#annualLeaveExcludedGregorian" placeholder="ቀን/ወር/ዓ.ም ይምረጡ"
                                   aria-describedby="annualLeaveExcludedHelp annualLeaveExcludedMessage" readonly
                                   style="background-color: #fff; cursor: pointer;">
                            <input type="hidden" id="annualLeaveExcludedGregorian">
                            <small id="annualLeaveExcludedHelp" class="form-text text-muted">
                                የሕዝብ በዓላት፣ የሃይማኖት በዓላትና ሌሎች የማይቆጠሩ ቀናትን ይምረጡ። ቅዳሜና እሁድ በራሳቸው ይዘለላሉ።
                            </small>
                            <p id="annualLeaveExcludedMessage" class="small text-danger mb-0" role="status" hidden></p>
                            <ul id="annualLeaveExcludedDates" class="list-unstyled mt-2 mb-0" aria-label="የማይቆጠሩ ቀናት" <?= $excludedDates ? '' : 'hidden' ?>>
                                <?php foreach ($excludedDates as $excludedDate): ?>
                                    <li class="mb-1" data-excluded-date="<?= $escape($excludedDate) ?>">
                                        <input type="hidden" name="excluded_dates[]" value="<?= $escape($excludedDate) ?>">
                                        <span class="mr-2"><?= $escape($ethiopianDateValue($excludedDate)) ?></span>
                                        <span class="text-muted small mr-2" data-excluded-outside hidden>ከተመረጠው ጊዜ ውጭ</span>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" data-remove-excluded-date
                                                aria-label="<?= $escape($ethiopianDateValue($excludedDate)) ?> አስወግድ"><i class="fas fa-times mr-1" aria-hidden="true"></i> አስወግድ</button>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>

                        <fieldset class="mt-2">
                            <legend class="h6 font-weight-bold">ከየበጀት ዓመቱ የሚቀነሱ ቀናት</legend>
                            <p id="annualLeaveAllocationHelp" class="small text-muted mb-2">
                                የሚቀነሱትን የእረፍት ቀናት በየበጀት ዓመቱ ያስገቡ። ድምሩ ከተመረጡት የሥራ ቀናት ያነሰ ሊሆን ይችላል። የማይቀነስበትን ዓመት በ0 ይተዉ።
                                <?php if ($editing): ?>
                                    ለዚህ ፈቃድ ቀድሞ የተቀነሱት ቀናት በአዲሱ ቅናሽ ይተካሉ።
                                <?php endif; ?>
                            </p>
                            <div class="table-responsive">
                                <table class="table table-bordered table-sm mb-2" aria-label="የእረፍት ቀናት በበጀት ዓመት">
                                    <thead class="thead-light">
                                        <tr>
                                            <th scope="col">የበጀት ዓመት</th>
                                            <th scope="col">የተመዘገበ</th>
                                            <th scope="col">የተቀነሰ</th>
                                            <th scope="col">ቀሪ</th>
                                            <?php if ($editing): ?>
                                                <th scope="col">ለዚህ ፈቃድ ቀድሞ የተቀነሰ</th>
                                            <?php endif; ?>
                                            <th scope="col">አሁን የሚቀነስ</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($balances as $balance): ?>
                                            <?php
                                            $year = (int) $balance['budget_year'];
                                            $remaining = (int) $balance['remaining_days'];
                                            $editableDays = $chargeLimit($balance);
                                            ?>
                                            <tr>
                                                <th scope="row"><?= $year ?> ዓ.ም.</th>
                                                <td><?= (int) $balance['restaamout'] ?></td>
                                                <td><?= (int) $balance['used_days'] ?></td>
                                                <td class="font-weight-bold"><?= $remaining ?></td>
                                                <?php if ($editing): ?>
                                                    <td><?= $previousCharge($balance) ?></td>
                                                <?php endif; ?>
                                                <td class="text-nowrap">
                                                    <?php if ($editableDays > 0): ?>
                                                        <label class="sr-only" for="annualLeaveDays<?= $year ?>">የ<?= $year ?> የሚቀነሱ ቀናት</label>
                                                        <input type="number" class="form-control form-control-sm w-auto"
                                                               id="annualLeaveDays<?= $year ?>" name="days[<?= $year ?>]" min="0" max="<?= $editableDays ?>"
                                                               value="<?= $escape($draftDays[$year] ?? 0) ?>" step="1" inputmode="numeric"
                                                               aria-describedby="annualLeaveAllocationHelp" data-leave-days>
                                                    <?php else: ?>
                                                        <span class="text-muted">—</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="d-flex flex-wrap justify-content-between mb-2">
                                <div>በተመረጠው ጊዜ፦ <output id="annualLeaveSelectedDays">—</output></div>
                                <div class="font-weight-bold">ጠቅላላ የሚቀነስ፦ <output id="annualLeaveTakeTotal">0</output> ቀናት</div>
                            </div>
                            <p id="annualLeaveSkippedDays" class="small text-muted mb-2" hidden>
                                የተዘለሉ ቀናት፦ ቅዳሜ <span id="annualLeaveSaturdayCount">0</span>፣
                                እሁድ <span id="annualLeaveSundayCount">0</span>፣
                                የተጨመሩ ሌሎች ቀናት <span id="annualLeaveOtherOffCount">0</span>።
                            </p>
                            <div id="annualLeaveAllocationError" class="alert alert-warning" tabindex="-1" hidden>
                                <p id="annualLeaveAllocationMessage" class="mb-0" role="status"></p>
                                <button type="button" id="annualLeaveAdjustReturn" class="btn btn-sm btn-outline-primary mt-2" hidden><i class="fas fa-calendar-check mr-1" aria-hidden="true"></i> <span></span></button>
                            </div>
                        </fieldset>

                        <div class="d-flex justify-content-end">
                            <a href="<?= $escape($editing ? $historyUrl : $balanceUrl) ?>" class="btn btn-outline-secondary mr-2"><i class="fas fa-arrow-left mr-1" aria-hidden="true"></i> ተመለስ</a>
                            <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1" aria-hidden="true"></i> <?= $editing ? 'ማስተካከያውን አስቀምጥ' : 'ፈቃዱን አስቀምጥ' ?></button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<?php if ($is_employee_leave_take_page): ?>
<script nonce="<?= $escape($GLOBALS['nonce'] ?? '') ?>">
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('annualLeaveTakeForm');
    const startDate = form.elements.start_date;
    const returnDate = form.elements.return_date;
    const actualReturnDate = form.elements.returned_date;
    const startInput = document.getElementById('annualLeaveStartDate');
    const returnInput = document.getElementById('annualLeaveReturnDate');
    const actualReturnInput = document.getElementById('annualLeaveActualReturnDate');
    const automaticReturn = document.getElementById('annualLeaveAutomaticReturn');
    const dateError = document.getElementById('annualLeaveDateError');
    const excludedInput = document.getElementById('annualLeaveExcludedDate');
    const excludedGregorian = document.getElementById('annualLeaveExcludedGregorian');
    const excludedMessage = document.getElementById('annualLeaveExcludedMessage');
    const excludedList = document.getElementById('annualLeaveExcludedDates');
    const excludedDates = new Map(Array.from(excludedList.children, (row) => [Date.parse(row.dataset.excludedDate), row]));
    const dayInputs = [...form.querySelectorAll('[data-leave-days]')];
    const selectedDays = document.getElementById('annualLeaveSelectedDays');
    const totalOutput = document.getElementById('annualLeaveTakeTotal');
    const skippedDays = document.getElementById('annualLeaveSkippedDays');
    const saturdayCount = document.getElementById('annualLeaveSaturdayCount');
    const sundayCount = document.getElementById('annualLeaveSundayCount');
    const otherOffCount = document.getElementById('annualLeaveOtherOffCount');
    const allocationError = document.getElementById('annualLeaveAllocationError');
    const allocationMessage = document.getElementById('annualLeaveAllocationMessage');
    const adjustReturn = document.getElementById('annualLeaveAdjustReturn');
    const submitButton = form.querySelector('button[type="submit"]');
    const calendarDay = 24 * 60 * 60 * 1000;
    let attemptedSubmit = false;
    let settingReturnDate = false;

    function isWorkday(time) {
        const weekday = new Date(time).getUTCDay();
        return weekday >= 1 && weekday <= 5;
    }

    function countWeekendDays(startTime, span) {
        let saturdays = Math.floor(span / 7);
        let sundays = saturdays;
        const remainderEnd = startTime + (span % 7) * calendarDay;
        for (let time = startTime; time < remainderEnd; time += calendarDay) {
            const weekday = new Date(time).getUTCDay();
            if (weekday === 6) {
                saturdays++;
            } else if (weekday === 0) {
                sundays++;
            }
        }
        return { saturdays, sundays };
    }

    function countExcludedDates(startTime, returnTime) {
        let days = 0;
        for (const [time, row] of excludedDates) {
            const included = time >= startTime && time < returnTime;
            row.querySelector('[data-excluded-outside]').hidden = included || (!returnDate.value && time >= startTime);
            if (included) {
                days++;
            }
        }
        return days;
    }

    function isCountedDay(time) {
        return isWorkday(time) && !excludedDates.has(time);
    }

    function nextReturnDate(startTime, chargedDays) {
        let time = startTime;
        for (let days = 0; days < chargedDays; time += calendarDay) {
            if (isCountedDay(time)) {
                days++;
            }
        }
        while (!isCountedDay(time)) {
            time += calendarDay;
        }
        return new Date(time).toISOString().slice(0, 10);
    }

    function setReturnDate(date) {
        if (date === returnDate.value) {
            return;
        }
        if (date === '') {
            returnDate.value = '';
            returnInput.value = '';
            return;
        }
        settingReturnDate = true;
        try {
            window.EthiopianCalendar.setGregorianDate(returnInput, date);
        } finally {
            settingReturnDate = false;
        }
    }

    function showExcludedMessage(message) {
        excludedMessage.textContent = message;
        excludedMessage.hidden = !message;
        excludedInput.setAttribute('aria-invalid', String(Boolean(message)));
    }

    excludedGregorian.addEventListener('change', () => {
        const value = excludedGregorian.value;
        const time = Date.parse(value);
        if (!isWorkday(time)) {
            showExcludedMessage('ቅዳሜና እሁድ በራሳቸው ይዘለላሉ። ሌላ ቀን ይምረጡ።');
            return;
        }
        if (startDate.value && value < startDate.value) {
            showExcludedMessage('ቀኑ ከእረፍት መጀመሪያው በፊት ነው።');
            return;
        }
        if (excludedDates.has(time)) {
            showExcludedMessage('ይህ ቀን አስቀድሞ ተጨምሯል።');
            return;
        }

        const dateLabel = excludedInput.value;
        const row = document.createElement('li');
        row.className = 'mb-1';
        row.dataset.excludedDate = value;

        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'excluded_dates[]';
        input.value = value;

        const label = document.createElement('span');
        label.className = 'mr-2';
        label.textContent = dateLabel;

        const outside = document.createElement('span');
        outside.className = 'text-muted small mr-2';
        outside.setAttribute('data-excluded-outside', '');
        outside.textContent = 'ከተመረጠው ጊዜ ውጭ';

        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'btn btn-sm btn-outline-secondary';
        remove.setAttribute('data-remove-excluded-date', '');
        remove.setAttribute('aria-label', `${dateLabel} አስወግድ`);
        const removeIcon = document.createElement('i');
        removeIcon.className = 'fas fa-times mr-1';
        removeIcon.setAttribute('aria-hidden', 'true');
        remove.append(removeIcon, ' አስወግድ');

        row.append(input, label, outside, remove);
        excludedDates.set(time, row);
        excludedList.append(row);
        excludedList.hidden = false;
        excludedInput.value = '';
        excludedGregorian.value = '';
        showExcludedMessage('');
        updateForm();
    });

    excludedList.addEventListener('click', (event) => {
        const button = event.target.closest('[data-remove-excluded-date]');
        if (button) {
            const row = button.closest('[data-excluded-date]');
            excludedDates.delete(Date.parse(row.dataset.excludedDate));
            row.remove();
            excludedList.hidden = excludedDates.size === 0;
            showExcludedMessage('');
            updateForm();
        }
    });

    function validateDates() {
        let invalidInput = null;
        let message = '';
        if (attemptedSubmit && (!startDate.value || !returnDate.value)) {
            invalidInput = !startDate.value ? startInput : returnInput;
            message = 'የመውጫና የመመለሻ ቀኖችን ይምረጡ።';
        } else if (startDate.value && returnDate.value && returnDate.value <= startDate.value) {
            invalidInput = returnInput;
            message = 'የመመለሻ ቀን ከመውጫ ቀን በኋላ መሆን አለበት።';
        } else if (actualReturnInput && attemptedSubmit && !actualReturnDate.value) {
            invalidInput = actualReturnInput;
            message = 'ወደ ሥራ የተመለሱበትን ቀን ይምረጡ።';
        } else if (actualReturnInput && actualReturnDate.value &&
            (actualReturnDate.value < startDate.value || actualReturnDate.value > actualReturnInput.dataset.today)) {
            invalidInput = actualReturnInput;
            message = 'የተመለሱበት ቀን ከእረፍት መጀመሪያ እስከ ዛሬ ባለው ጊዜ ውስጥ መሆን አለበት።';
        }
        startInput.setAttribute('aria-invalid', String(invalidInput === startInput));
        returnInput.setAttribute('aria-invalid', String(invalidInput === returnInput));
        if (actualReturnInput) {
            actualReturnInput.setAttribute('aria-invalid', String(invalidInput === actualReturnInput));
        }
        dateError.textContent = message;
        dateError.hidden = !message;
        return invalidInput;
    }

    function updateForm() {
        const totalDays = dayInputs.reduce((sum, input) => sum + (input.valueAsNumber || 0), 0);
        totalOutput.value = totalDays;

        const startTime = Date.parse(startDate.value);
        const validAmounts = dayInputs.every((input) => input.validity.valid);
        const calendarReady = Boolean(window.EthiopianCalendar);
        if (automaticReturn.checked && validAmounts && calendarReady) {
            const autoDate = Number.isFinite(startTime) && totalDays > 0 ? nextReturnDate(startTime, totalDays) : '';
            setReturnDate(autoDate);
        }

        const returnTime = Date.parse(returnDate.value);
        const span = (returnTime - startTime) / calendarDay;
        const excludedDays = countExcludedDates(startTime, returnTime);
        const weekend = countWeekendDays(startTime, span > 0 ? span : 0);
        const workdays = span > 0 ? span - weekend.saturdays - weekend.sundays - excludedDays : 0;
        selectedDays.value = span > 0 ? `${span} ቀናት (${workdays} የሥራ ቀናት)` : '—';
        skippedDays.hidden = !(span > 0);
        saturdayCount.textContent = weekend.saturdays;
        sundayCount.textContent = weekend.sundays;
        otherOffCount.textContent = excludedDays;

        const invalidDate = validateDates();
        const tooManyDays = span > 0 && totalDays > workdays;
        const noDays = attemptedSubmit && !invalidDate && totalDays < 1;
        allocationError.hidden = !tooManyDays && !noDays;
        allocationMessage.textContent = tooManyDays
            ? `በተመረጠው ጊዜ ${workdays} የሥራ ቀናት አሉ። ${totalDays} ቀናት ለመቀነስ የመመለሻ ቀኑን ያራዝሙ ወይም የሚቀነሱትን ቀናት ይቀንሱ።`
            : (noDays ? 'ቢያንስ አንድ የእረፍት ቀን ያስገቡ።' : '');

        const canAdjustReturn = tooManyDays && validAmounts && calendarReady;
        adjustReturn.hidden = !canAdjustReturn;
        if (canAdjustReturn) {
            const earliestReturn = nextReturnDate(startTime, totalDays);
            adjustReturn.dataset.returnDate = earliestReturn;
            adjustReturn.querySelector('span').textContent = `መመለሻ ቀኑን ወደ ${window.EthiopianCalendar.formatGregorianDate(earliestReturn)} ቀይር`;
        }

        if (invalidDate) {
            return invalidDate;
        }
        if (tooManyDays) {
            return canAdjustReturn ? adjustReturn : allocationError;
        }
        return noDays ? (dayInputs[0] || allocationError) : null;
    }

    form.addEventListener('input', (event) => {
        if (settingReturnDate) {
            return;
        }
        if (event.target === returnDate) {
            automaticReturn.checked = false;
        }
        updateForm();
    });
    adjustReturn.addEventListener('click', () => {
        setReturnDate(adjustReturn.dataset.returnDate);
        updateForm();
        submitButton.focus();
    });
    form.addEventListener('submit', (event) => {
        attemptedSubmit = true;
        const invalidInput = updateForm();
        if (invalidInput) {
            event.preventDefault();
            event.stopPropagation();
            invalidInput.focus();
        }
    });
    updateForm();
});
</script>
<?php endif; ?>
