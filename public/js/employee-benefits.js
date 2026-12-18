// Live salary/step preview for the benefits form; uses the server-provided effective-date timeline and leaves final validation to EmployeeSalary.
// employee-benefits.php supplies the form, position's base salary and adjustment history.
// This preview is for the screen; EmployeeSalary.php validates and saves the actual changes.
const benefitForm = document.getElementById('employee-benefit-form');
const benefitPreview = document.getElementById('benefit-preview');
const previewSalary = document.getElementById('benefit-preview-salary');
const previewStep = document.getElementById('benefit-preview-step');
const dateError = document.getElementById('benefit-date-error');
const dateInput = document.getElementById('benefit-effective-date');
const timeline = JSON.parse(benefitForm.dataset.timeline);

function previewBenefit() {
    // Read the named controls explicitly and convert their values to numbers before arithmetic.
    const type = benefitForm.elements.namedItem('reason_type');
    const direction = benefitForm.elements.namedItem('direction');
    const amount = benefitForm.elements.namedItem('amount');
    const steps = benefitForm.elements.namedItem('steps');
    const date = benefitForm.elements.namedItem('effective_date');
    const enteredCents = Math.round(amount.valueAsNumber * 100);
    const enteredSteps = steps.valueAsNumber;
    const valid = date.value !== '' && type.value !== '' && direction.value !== '' &&
        amount.validity.valid && steps.validity.valid &&
        Number.isSafeInteger(enteredCents) && Number.isSafeInteger(enteredSteps);
    benefitPreview.hidden = true;
    if (!valid) return;

    const sign = direction.value === 'decrease' ? -1 : 1;
    let currentCents = Math.round(Number(benefitForm.dataset.salary) * 100);
    // Every position assignment begins at step zero. Include only adjustments effective by the selected date.
    let currentStep = 0;
    const { editId, editTime } = benefitForm.dataset;
    for (const row of timeline) {
        // When correcting a record, exclude its original change and any subsequent changes on the same date.
        if (row.id === editId || row.effective_date > date.value) continue;
        if (editId && row.effective_date === date.value &&
            (row.registered_at > editTime || (row.registered_at === editTime && row.id > editId))) continue;
        currentCents += Math.round(Number(row.amount_change) * 100);
        currentStep += Number(row.step_change);
    }
    const totalCents = currentCents + enteredCents * sign;
    const totalStep = currentStep + enteredSteps * sign;
    // Never render NaN or Infinity if the form or its numeric history is incomplete.
    if (!Number.isSafeInteger(totalCents) || !Number.isSafeInteger(totalStep)) return;
    previewSalary.textContent = new Intl.NumberFormat('en', { minimumFractionDigits: 2 }).format(totalCents / 100) + ' ብር';
    previewStep.textContent = String(totalStep);
    benefitPreview.hidden = false;
}

// The shared Ethiopian calendar writes the Gregorian date to effective_date and dispatches change.
benefitForm.addEventListener('input', previewBenefit);
benefitForm.addEventListener('change', previewBenefit);
benefitForm.elements.effective_date.addEventListener('change', () => {
    if (benefitForm.elements.effective_date.value) dateError.hidden = true;
});
// Require a date before submitting to EmployeeBenefitsController::save or ::update.
benefitForm.addEventListener('submit', event => {
    if (!benefitForm.elements.effective_date.value) {
        event.preventDefault();
        dateError.hidden = false;
        dateInput.focus();
    }
});
previewBenefit();
