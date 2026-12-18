<?php
// EmployeeSeparationController::renderForm supplies employee details, available positions and the separation or promotion request. The model applies approved changes.
use App\Helpers\EthiopianDateHelper;
use App\Models\EmployeeSeparation;

$is_employee_separation_page = true;
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$baseUrl = rtrim($_ENV['BASE_URL'], '/');
$promotion = $promotion ?? false;
$editingRequest = is_array($editingRequest ?? null) ? $editingRequest : null;
$editing = $editingRequest !== null;
$draft = ($draft ?? []) + ($editingRequest ?? []) + ($editingRequest['form_details'] ?? []);
$formUrl = $baseUrl . ($editing ? '/employee-separation-update'
    : ($promotion ? '/employee-promotion-submit' : '/employee-separation-submit'));
$backUrl = $editing
    ? $baseUrl . '/employee-separation-request/' . rawurlencode($editingRequest['id'])
    : $baseUrl . ($promotion ? '/employee-promotion-requests' : '/employee-separation-requests');
$reason = $promotion ? 'promotion' : ($draft['reason'] ?? '');
$formTitle = $promotion ? 'የደረጃ ዕድገት መመዝገቢያ'
    : ($editing ? 'የመልቀቂያ ጥያቄ ማስተካከያ' : 'መልቀቂያ መሙያ');
$movement = $draft['movement'] ?? '';
$movementReasons = EmployeeSeparation::INTERNAL_REASONS;
$canChooseMovement = in_array($reason, $movementReasons, true);
$isInternal = $canChooseMovement && $movement === 'internal';
$isOther = $reason === 'other';
$isExternal = !$canChooseMovement || $movement === 'external';
$effectiveDate = $draft['effective_date'] ?? $today;
$lastSalaryDate = $draft['last_salary_paid_through'] ?? '';
$trainingProfession = trim($trainingProfession ?? '');
$differentEducation = ($draft['education_evidence'] ?? '') === 'different';
$ethiopianInput = static function (string $value): string {
    $date = EthiopianDateHelper::parseGregorianDate($value);
    if (!$date) {
        return '';
    }
    $ethiopian = EthiopianDateHelper::toEthCalendar($date->format('j'), $date->format('n'), $date->format('Y'));
    return sprintf('%02d/%02d/%04d', $ethiopian['day'], $ethiopian['month'], $ethiopian['year']);
};
$availablePositions = array_filter($positions, static fn (array $position): bool => $position['id'] !== $employee['job_property_id']);
$requestedPosition = $draft['target_position_id'] ?? '';
$requestedPositionUnavailable = $requestedPosition !== '' && !in_array($requestedPosition, array_column($availablePositions, 'id'), true);
?>

<section class="content" lang="am">
    <div class="container-fluid">
        <div class="card card-primary card-outline">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center">
                <h1 class="h6 m-0 font-weight-bold"><?= $escape($formTitle) ?></h1>
                <a href="<?= $escape($backUrl) ?>" class="btn btn-sm btn-outline-secondary">
                    <i class="fas <?= $editing ? 'fa-arrow-left' : 'fa-list' ?> mr-1" aria-hidden="true"></i>
                    <?= $editing ? 'ወደ ጥያቄው ተመለስ' : ($promotion ? 'የደረጃ ዕድገት ጥያቄዎች' : 'የመልቀቂያ መዝገብ') ?>
                </a>
            </div>
            <div class="card-body">
                <dl class="row border-bottom mb-3 pb-2">
                    <div class="col-md-4 mb-2">
                        <dt class="small text-muted">ሠራተኛ</dt>
                        <dd class="mb-0 font-weight-bold"><?= $escape($employee['employee_name']) ?></dd>
                        <dd class="small mb-0"><?= $escape($employee['employee_id'] ?? '') ?></dd>
                    </div>
                    <div class="col-md-4 mb-2">
                        <dt class="small text-muted">መሥሪያ ቤት</dt>
                        <dd class="mb-0"><?= $escape($employee['organization_name']) ?></dd>
                        <dd class="small mb-0"><?= $escape($employee['branch_name'] ?? '') ?></dd>
                    </div>
                    <div class="col-md-4 mb-2">
                        <dt class="small text-muted">የአሁኑ የሥራ መደብ</dt>
                        <dd class="mb-0"><?= $escape($employee['job_name']) ?></dd>
                        <dd class="small mb-0"><?= $escape($employee['job_identifier_no'] ?? '') ?></dd>
                        <dd class="small mb-0">የመደብ መጀመሪያ ቀን <?= $escape($formatDate($employee['assignment_start_date'] ?? null)) ?></dd>
                    </div>
                </dl>
                <form id="separationForm" action="<?= $escape($formUrl) ?>" method="post"
                      data-movement-reasons="<?= $escape(implode(' ', $movementReasons)) ?>"
                      data-assignment-start="<?= $escape($employee['assignment_start_date'] ?? '') ?>">
                    <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                    <?php if ($editing): ?>
                        <input type="hidden" name="request_id" value="<?= $escape($editingRequest['id']) ?>">
                        <input type="hidden" name="revision" value="<?= $escape($editingRequest['revision'] ?? '') ?>">
                    <?php endif; ?>
                    <input type="hidden" name="employee_uuid" value="<?= $escape($employee['uuid']) ?>">
                    <input type="hidden" name="expected_position_id" value="<?= $escape($employee['job_property_id']) ?>">
                    <input type="hidden" name="expected_assignment_start_date" value="<?= $escape($employee['assignment_start_date'] ?? '') ?>">
                    <div class="form-row">
                        <?php if ($promotion): ?>
                            <input type="hidden" name="reason" value="promotion">
                        <?php else: ?>
                            <div class="form-group col-md-6">
                                <label for="separationReason">የመልቀቂያ ምክንያት</label>
                                <select name="reason" id="separationReason" class="form-control" required>
                                    <option value="">ምክንያት ይምረጡ</option>
                                    <?php foreach ($reasons as $value => $label): ?>
                                        <option value="<?= $escape($value) ?>" <?= $reason === $value ? 'selected' : '' ?>><?= $escape($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        <?php endif; ?>
                        <div class="form-group col-md-6">
                            <label for="separationEffectiveDate">የሚፀናበት ቀን (ዓ.ም.)</label>
                            <input type="text" class="ethiopian-date form-control" id="separationEffectiveDate"
                                       data-gregorian="#separationEffectiveGregorian" value="<?= $escape($ethiopianInput($effectiveDate)) ?>"
                                   placeholder="ቀን/ወር/ዓ.ም. ይምረጡ" aria-describedby="separationDateError"
                                   aria-required="true" readonly style="background-color: #fff; cursor: pointer;">
                            <input type="hidden" id="separationEffectiveGregorian" name="effective_date" value="<?= $escape($effectiveDate) ?>">
                            <p id="separationDateError" class="text-danger small mt-1 mb-0" role="alert" hidden></p>
                        </div>
                    </div>

                    <div class="form-group" id="separationReasonDetailGroup" <?= $isOther ? '' : 'hidden' ?>>
                        <label for="separationReasonDetail">የመልቀቂያውን ምክንያት ይግለጹ</label>
                        <textarea name="reason_detail" id="separationReasonDetail" class="form-control" rows="3" maxlength="500"
                                  <?= $isOther ? 'required' : 'disabled' ?>><?= $escape($draft['reason_detail'] ?? '') ?></textarea>
                    </div>
                    <div class="form-group" id="separationMovementGroup" <?= $canChooseMovement ? '' : 'hidden' ?>>
                        <label for="separationMovement">ሠራተኛው የሚሄድበት መሥሪያ ቤት</label>
                        <select name="movement" id="separationMovement" class="form-control" <?= $canChooseMovement ? 'required' : 'disabled' ?>>
                            <option value="">አንዱን ይምረጡ</option>
                            <option value="internal" <?= $movement === 'internal' ? 'selected' : '' ?>>በዚህ መሥሪያ ቤት</option>
                            <option value="external" <?= $movement === 'external' ? 'selected' : '' ?>>በሌላ መሥሪያ ቤት</option>
                        </select>
                    </div>
                    <div class="form-group" id="separationPositionGroup" <?= $isInternal ? '' : 'hidden' ?>>
                        <label for="separationPosition">አዲሱ የሥራ መደብ</label>
                        <select name="target_position_id" id="separationPosition" class="form-control"
                                <?= $isInternal ? 'required' : 'disabled' ?> <?= !$availablePositions || $requestedPositionUnavailable ? 'aria-describedby="separationPositionHelp"' : '' ?>>
                            <option value="">ክፍት የሥራ መደብ ይምረጡ</option>
                            <?php foreach ($availablePositions as $position): ?>
                                <?php $code = trim($position['job_identifier_no'] ?? ''); ?>
                                <option value="<?= $escape($position['id']) ?>" <?= $requestedPosition === $position['id'] ? 'selected' : '' ?>>
                                    <?= $escape($position['job_name'] . ($code !== '' ? ' (' . $code . ')' : '')) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($requestedPositionUnavailable && $availablePositions): ?>
                            <small class="form-text text-muted" id="separationPositionHelp">ቀድሞ የተመረጠው መደብ አሁን ክፍት አይደለም። ሌላ መደብ ይምረጡ።</small>
                        <?php elseif (!$availablePositions): ?>
                            <small class="form-text text-muted" id="separationPositionHelp">በዚህ ቅርንጫፍ ሌላ ክፍት የሥራ መደብ የለም።</small>
                        <?php endif; ?>
                    </div>
                    <div class="form-group" id="separationDestinationGroup" <?= $isExternal && $reason !== '' ? '' : 'hidden' ?>>
                        <label for="separationDestination">የሌላው መሥሪያ ቤት ስም <span class="text-muted font-weight-normal">(አማራጭ)</span></label>
                        <input type="text" name="destination_organization" class="form-control" id="separationDestination" maxlength="255"
                               value="<?= $escape($draft['destination_organization'] ?? '') ?>" <?= $isExternal && $reason !== '' ? '' : 'disabled' ?>>
                    </div>

                    <div class="form-row">
                        <fieldset class="form-group col-md-6">
                            <legend class="h6 font-weight-bold mb-2">የትምህርት ማስረጃ</legend>
                            <div class="form-check">
                                <input type="radio" name="education_evidence" value="same" class="form-check-input"
                                       id="separationEducationSame" <?= $differentEducation ? '' : 'checked' ?>>
                                <label for="separationEducationSame" class="form-check-label">ከቀድሞው መዝገብ ጋር ተመሳሳይ ነው</label>
                            </div>
                            <div class="form-check">
                                <input type="radio" name="education_evidence" value="different" class="form-check-input"
                                       id="separationEducationDifferent" <?= $differentEducation ? 'checked' : '' ?>>
                                <label for="separationEducationDifferent" class="form-check-label">የተለየ አዲስ ማስረጃ ነው</label>
                            </div>
                            <div class="mt-2" id="separationPreviousTrainingGroup" <?= $differentEducation ? 'hidden' : '' ?>>
                                <label for="separationTrainingProfession">የሰለጠኑበት ሙያ</label>
                                <input type="text" id="separationTrainingProfession" class="form-control"
                                       value="<?= $escape($trainingProfession !== '' ? $trainingProfession : '—') ?>" readonly>
                            </div>
                            <div class="mt-2" id="separationNewTrainingGroup" <?= $differentEducation ? '' : 'hidden' ?>>
                                <label for="separationNewTrainingProfession">በአዲሱ ማስረጃ የተገለጸው ሙያ</label>
                                <input type="text" id="separationNewTrainingProfession" name="training_profession" class="form-control"
                                       maxlength="255" value="<?= $escape($differentEducation ? ($draft['training_profession'] ?? '') : '') ?>"
                                       <?= $differentEducation ? 'required' : 'disabled' ?>>
                            </div>
                        </fieldset>
                        <div class="form-group col-md-6">
                            <label for="separationUnusedLeave">ቀሪ የዓመት ፈቃድ (ቀናት)</label>
                            <input type="text" id="separationUnusedLeave" class="form-control"
                                   value="<?= $escape($unusedLeaveDays ?? '—') ?>" readonly>
                        </div>
                    </div>

                    <fieldset class="border-top pt-3 mb-3">
                        <legend class="h6 mb-2">የርክክብ መረጃ <span class="small text-muted">(አማራጭ)</span></legend>
                        <div class="form-row">
                            <div class="form-group col-md-6">
                                <label for="separationLastSalary">የመጨረሻ ደመወዝ የተከፈለበት ቀን (ዓ.ም.)</label>
                                <div class="input-group">
                                    <input type="text" class="ethiopian-date form-control" id="separationLastSalary"
                                           data-gregorian="#separationLastSalaryGregorian" value="<?= $escape($ethiopianInput($lastSalaryDate)) ?>"
                                           placeholder="ቀን/ወር/ዓ.ም. ይምረጡ" readonly style="background-color: #fff; cursor: pointer;">
                                    <div class="input-group-append">
                                        <button type="button" class="btn btn-outline-secondary" id="separationClearLastSalary"
                                                aria-label="የመጨረሻ ደመወዝ ቀኑን አጥፋ" <?= $lastSalaryDate === '' ? 'disabled' : '' ?>><i class="fas fa-eraser mr-1" aria-hidden="true"></i> አጥፋ</button>
                                    </div>
                                </div>
                                <input type="hidden" id="separationLastSalaryGregorian" name="last_salary_paid_through" value="<?= $escape($lastSalaryDate) ?>">
                            </div>
                        </div>
                        <div class="form-group mb-0">
                            <label for="separationPropertyClearance">የንብረት ርክክብ</label>
                            <textarea name="property_clearance" id="separationPropertyClearance" maxlength="500"
                                      class="form-control" rows="2"><?= $escape($draft['property_clearance'] ?? '') ?></textarea>
                        </div>
                    </fieldset>

                    <p id="separationInternalNotice" class="small text-muted" <?= $isInternal ? '' : 'hidden' ?>>
                        ጥያቄው ሲጸድቅ የሠራተኛው መደብና መለያ ወደ አዲሱ መደብ ይቀየራሉ። የቀድሞው የመደብ ልምድ ለውጡ ከሚፀናበት ቀን አንድ ቀን በፊት ያበቃል።
                    </p>
                    <div class="d-flex justify-content-end">
                        <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane mr-1" aria-hidden="true"></i> <?= $editing ? 'አስተካክልና ለማጽደቅ ላክ' : 'ለዳይሬክተሩ ማጽደቂያ ላክ' ?></button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</section>

<script nonce="<?= $escape($GLOBALS['nonce'] ?? '') ?>">
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('separationForm');
    const reason = form.elements.reason;
    const movement = form.elements.movement;
    const date = form.elements.effective_date;
    const dateInput = document.getElementById('separationEffectiveDate');
    const dateError = document.getElementById('separationDateError');
    const salaryDate = form.elements.last_salary_paid_through;
    const clearSalary = document.getElementById('separationClearLastSalary');
    const evidence = form.elements.education_evidence;
    const movementReasons = form.dataset.movementReasons.split(' ');

    function toggleField(group, field, show, required = false) {
        document.getElementById(group).hidden = !show;
        field.disabled = !show;
        field.required = show && required;
    }

    function isInternal() {
        return movementReasons.includes(reason.value) && movement.value === 'internal';
    }

    function validateDate() {
        let message = '';
        if (!date.value) {
            message = 'ለውጡ የሚፀናበትን ቀን ይምረጡ።';
        } else if (form.dataset.assignmentStart) {
            const start = form.dataset.assignmentStart;
            if (isInternal() && date.value <= start) {
                message = 'የሽግግሩ ቀን የአሁኑ መደብ ከጀመረበት ቀን በኋላ መሆን አለበት።';
            } else if (date.value < start) {
                message = 'የመልቀቂያው ቀን የአሁኑ መደብ ከጀመረበት ቀን መቅደም የለበትም።';
            }
        }
        dateError.textContent = message;
        dateError.hidden = message === '';
        dateInput.setAttribute('aria-invalid', String(message !== ''));
        return message === '';
    }

    function updateForm() {
        const canChooseMovement = movementReasons.includes(reason.value);
        const internal = isInternal();
        const external = reason.value !== '' && (!canChooseMovement || movement.value === 'external');
        toggleField('separationReasonDetailGroup', form.elements.reason_detail, reason.value === 'other', true);
        toggleField('separationMovementGroup', movement, canChooseMovement, true);
        toggleField('separationPositionGroup', form.elements.target_position_id, internal, true);
        toggleField('separationDestinationGroup', form.elements.destination_organization, external);
        document.getElementById('separationInternalNotice').hidden = !internal;
        if (!dateError.hidden) {
            validateDate();
        }
    }

    function updateEducation() {
        const different = evidence.value === 'different';
        document.getElementById('separationPreviousTrainingGroup').hidden = different;
        toggleField('separationNewTrainingGroup', form.elements.training_profession, different, true);
    }

    reason.addEventListener('change', updateForm);
    movement.addEventListener('change', updateForm);
    for (const option of evidence) {
        option.addEventListener('change', updateEducation);
    }
    date.addEventListener('change', validateDate);
    salaryDate.addEventListener('change', () => {
        clearSalary.disabled = salaryDate.value === '';
    });
    clearSalary.addEventListener('click', () => {
        salaryDate.value = '';
        const salaryInput = document.getElementById('separationLastSalary');
        salaryInput.value = '';
        clearSalary.disabled = true;
        salaryInput.focus();
    });
    form.addEventListener('submit', (event) => {
        if (!validateDate()) {
            event.preventDefault();
            event.stopPropagation();
            dateInput.focus();
        }
    });
    updateForm();
    updateEducation();
});
</script>
