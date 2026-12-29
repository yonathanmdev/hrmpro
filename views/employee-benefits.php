<?php
// EmployeeBenefitsController renders the registration/correction form. employee-benefits.js previews position salary and step changes; EmployeeSalary saves them.
// EmployeeBenefitsController::form/edit provides the employee, saved draft and adjustment timeline.
$esc = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$baseUrl = rtrim($_ENV['BASE_URL'], '/');
$editing ??= null;
$effectiveDate = $draft['effective_date'] ?? $editing['effective_date'] ?? '';
?>
<section class="content">
    <div class="container-fluid">
        <div class="card card-primary card-outline">
            <div class="card-header d-flex align-items-center flex-wrap">
                <h3 class="card-title font-weight-bold"><?= $editing ? 'የጥቅማ ጥቅም ማስተካከያ' : 'ጥቅማ ጥቅም መመዝገቢያ' ?></h3>
                <div class="ml-auto">
                    <button type="button" class="btn btn-sm btn-outline-primary" data-toggle="modal"
                            data-target="#employeeSearchModal" data-source="employee-benefits">
                        <i class="fas fa-search mr-1" aria-hidden="true"></i> ሠራተኛ ይምረጡ
                    </button>
                    <a class="btn btn-sm btn-outline-secondary" href="<?= $esc($baseUrl . '/employee-benefits-list') ?>"><i class="fas fa-list mr-1" aria-hidden="true"></i> ወደ ዝርዝር</a>
                </div>
            </div>
            <div class="card-body">
                <?php if (!$ready): ?>
                    <p class="alert alert-warning mb-0">የጥቅማ ጥቅም ማስቀመጫው ገና አልተዘጋጀም።</p>
                <?php elseif (!$employee): ?>
                    <p class="text-muted mb-0">ጭማሪ ወይም ቅናሽ ለመመዝገብ ሠራተኛውን በስም ወይም በመለያ ይፈልጉ።</p>
                <?php else: ?>
                    <div class="bg-light border rounded p-3 mb-4">
                        <h4 class="h5 mb-1"><?= $esc($employee['employee_name']) ?></h4>
                        <p class="text-muted mb-3"><?= $esc($employee['employee_id']) ?> · <?= $esc($employee['job_name']) ?>
                           · ደረጃ <?= $esc($employee['dereja'] ?? '—') ?></p>
                        <?php require __DIR__ . '/partials/employee-salary-summary.php'; ?>
                    </div>
                    <?php if ($employee['salary'] === null): ?>
                        <p class="alert alert-warning mb-0">በሥራ መደቡ ላይ መነሻ ደመወዝ ይመዝግቡ።</p>
                    <?php else: ?>
                        <?php // The data attributes feed employee-benefits.js; POST targets are defined in Teddyroutes.php. ?>
                        <form id="employee-benefit-form" action="<?= $esc($baseUrl . ($editing ? '/employee-benefits-update' : '/employee-benefits-submit')) ?>" method="post"
                              data-salary="<?= $esc($employee['salary_base']) ?>"
                              data-edit-id="<?= $esc($editing['id'] ?? '') ?>"
                              data-edit-time="<?= $esc($editing['registered_at'] ?? '') ?>"
                              data-timeline="<?= $esc(json_encode($timeline ?? [], JSON_THROW_ON_ERROR)) ?>">
                            <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
                            <?php if ($editing): ?>
                                <input type="hidden" name="id" value="<?= $esc($editing['id']) ?>">
                                <input type="hidden" name="revision" value="<?= (int) $editing['revision'] ?>">
                            <?php else: ?>
                                <input type="hidden" name="request_id" value="<?= $esc($requestId) ?>">
                                <input type="hidden" name="employee_uuid" value="<?= $esc($employee['uuid']) ?>">
                                <input type="hidden" name="assignment_id" value="<?= $esc($employee['salary_assignment_id']) ?>">
                                <input type="hidden" name="position_id" value="<?= $esc($employee['job_property_id']) ?>">
                            <?php endif; ?>
                            <div class="row">
                                <div class="form-group col-sm-6 col-lg-3">
                                    <label for="benefit-direction">ጭማሪ ወይም ቅናሽ</label>
                                    <select class="form-control" id="benefit-direction" name="direction" required>
                                        <option value="">ይምረጡ</option>
                                        <?php foreach (\App\Models\EmployeeSalary::DIRECTIONS as $key => $label): ?>
                                            <option value="<?= $esc($key) ?>" <?= ($draft['direction'] ?? '') === $key ? 'selected' : '' ?>><?= $esc($label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-group col-sm-6 col-lg-3">
                                    <label for="benefit-reason-type">የማስተካከያው ምክንያት</label>
                                    <select class="form-control" name="reason_type" id="benefit-reason-type" required>
                                        <option value="">ይምረጡ</option>
                                        <?php foreach ($reasons as $key => $label): ?>
                                            <option value="<?= $esc($key) ?>" <?= ($draft['type'] ?? '') === $key ? 'selected' : '' ?>><?= $esc($label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-group col-sm-6 col-lg-3">
                                    <label for="benefit-amount">የሚጨመር ወይም የሚቀነስ ገንዘብ (ብር)</label>
                                    <input class="form-control" type="number" id="benefit-amount" name="amount"
                                           min="0" step="0.01" max="9999999999999.99" value="<?= $esc($draft['amount'] ?? '0') ?>" required>
                                </div>
                                <div class="form-group col-sm-6 col-lg-3">
                                    <label for="benefit-steps">የሚጨመር ወይም የሚቀነስ እርከን</label>
                                    <input class="form-control" type="number" id="benefit-steps" name="steps"
                                           min="0" step="1" max="65535" value="<?= $esc($draft['steps'] ?? '0') ?>" required>
                                </div>
                            </div>
                            <div class="form-row">
                                <div class="form-group col-md-6">
                                    <?php // Show an Ethiopian calendar date and submit the equivalent Gregorian date. ?>
                                    <label for="benefit-effective-date">ከዚህ ቀን ጀምሮ ተፈጻሚ የሚሆንበት (ዓ.ም.)</label>
                                    <input type="text" class="ethiopian-date form-control" id="benefit-effective-date"
                                           data-gregorian="#benefit-effective-gregorian"
                                           value="<?= $esc(\App\Helpers\WarrantyLetter::date($effectiveDate)) ?>"
                                           placeholder="ቀን/ወር/ዓ.ም. ይምረጡ" readonly aria-required="true"
                                           style="background: white; cursor: pointer;">
                                    <input type="hidden" name="effective_date" id="benefit-effective-gregorian" value="<?= $esc($effectiveDate) ?>">
                                    <p class="small text-muted mb-0">ደመወዙ ከተመረጠው ቀን ጀምሮ ተፈጻሚ ይሆናል።</p>
                                    <p id="benefit-date-error" class="small text-danger" role="alert" hidden>ተፈጻሚ የሚሆንበትን ቀን ይምረጡ።</p>
                                </div>
                            </div>
                            <div class="form-group">
                                <label for="benefit-reason">የውሳኔው ማብራሪያ</label>
                                <textarea class="form-control" id="benefit-reason" name="reason" rows="3"
                                          maxlength="500" required><?= $esc($draft['reason'] ?? '') ?></textarea>
                            </div>
                            <?php if ($editing): ?>
                                <div class="form-group">
                                    <label for="benefit-correction">የማረሚያው ምክንያት</label>
                                    <textarea class="form-control" id="benefit-correction" name="correction_reason" rows="2"
                                              maxlength="500" required><?= $esc($draft['correction_reason'] ?? '') ?></textarea>
                                </div>
                            <?php endif; ?>
                            <p class="small text-muted">የማይለወጠውን መጠን 0 ይተዉት።</p>
                            <?php // JavaScript updates the salary and step preview as inputs change. ?>
                            <div id="benefit-preview" class="border rounded px-3 py-2 mb-3" aria-live="polite" hidden>
                                <span>ከማስተካከያው በኋላ ጠቅላላ ደመወዝ </span><strong id="benefit-preview-salary"></strong>
                                <span class="ml-3">እርከን </span><strong id="benefit-preview-step"></strong>
                            </div>
                            <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1" aria-hidden="true"></i> <?= $editing ? 'ማስተካከያውን አስቀምጥ' : 'መዝግብ' ?></button>
                            <a class="btn btn-outline-secondary" href="<?= $esc($baseUrl . '/employee-benefits-history/' . $employee['uuid']) ?>"><i class="fas fa-history mr-1" aria-hidden="true"></i> ታሪክ እይ</a>
                        </form>
                        <script src="<?= $esc($baseUrl . '/public/js/ethiopian-calendar.js') ?>" defer></script>
                        <?php // Use the script modification time so browsers fetch the version matching this form. ?>
                        <script src="<?= $esc($baseUrl . '/public/js/employee-benefits.js?v=' . filemtime(dirname(__DIR__) . '/public/js/employee-benefits.js')) ?>" defer></script>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>
