<?php
// Shared profile/form salary summary from EmployeeSalary::breakdown; displays base, adjustments, step and total.
// Reusable salary breakdown for the profile, benefits form and history; values come from EmployeeSalary.
$salaryMoney = static fn ($value): string => $value === null ? '—' : number_format((float) $value, 2) . ' ብር';
$salaryFields = [
    'የመደቡ መነሻ ደመወዝ' => $salaryMoney($employee['salary_base'] ?? $employee['salary'] ?? null),
    'የጭማሪና ቅናሽ ድምር' => $salaryMoney($employee['salary_adjustment'] ?? 0),
    'የአሁኑ እርከን' => (int) ($employee['salary_step'] ?? 0),
    'ጠቅላላ የወር ደመወዝ' => $salaryMoney($employee['salary'] ?? null),
];
?>
<dl class="row mb-0">
    <?php foreach ($salaryFields as $salaryLabel => $salaryValue): ?>
        <div class="col-sm-6 col-lg-3 mb-2">
            <dt class="small text-muted"><?= $salaryLabel ?></dt>
            <dd class="font-weight-bold mb-1"><?= $salaryValue ?></dd>
        </div>
    <?php endforeach; ?>
</dl>
