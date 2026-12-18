<?php
// EmployeeBenefitsController::showHistory supplies employee and branch adjustment lists. Links open the correction and printable letter routes.
use App\Helpers\EthiopianDateHelper;
use App\Helpers\EmployeeSeparationPeriods;

// EmployeeBenefitsController::showHistory supplies the paginated results.
// With an employee ID this view shows each adjustment; without one it shows the branch-wide list.
$esc = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$baseUrl = rtrim($_ENV['BASE_URL'], '/');
$historyUrl = $baseUrl . ($id === null ? '/employee-benefits-list' : '/employee-benefits-history/' . rawurlencode($id));
$dateLabel = static function (string $value): string {
    $date = EthiopianDateHelper::parseGregorianDate($value);
    if (!$date) {
        return '—';
    }
    $ethiopian = EthiopianDateHelper::toEthCalendar($date->format('j'), $date->format('n'), $date->format('Y'));
    return sprintf('%02d/%02d/%04d ዓ.ም.', $ethiopian['day'], $ethiopian['month'], $ethiopian['year']);
};
$money = static fn ($amount): string => number_format((float) $amount, 2);
$today = EmployeeSeparationPeriods::today()->format('Y-m-d');
$firstRow = $result['rows'][0] ?? [];
$pageUrl = static fn (int $page): string => $historyUrl . '?' . http_build_query(['q' => $search, 'page' => $page]);
?>
<section class="content">
    <div class="container-fluid">
        <div class="card card-primary card-outline">
            <div class="card-header d-flex align-items-center flex-wrap">
                <h3 class="card-title font-weight-bold">
                    <?= $id === null ? 'ጥቅማ ጥቅም የተሰጣቸው' : 'የጥቅማ ጥቅም ታሪክ' ?>
                </h3>
                <div class="ml-auto">
                    <a class="btn btn-sm btn-outline-primary" href="<?= $esc($baseUrl . '/employee-benefits' . ($employee ? '/' . $employee['uuid'] : '')) ?>"><i class="fas fa-plus-circle mr-1" aria-hidden="true"></i> ጥቅማ ጥቅም መመዝገቢያ</a>
                    <?php if ($id !== null): ?>
                        <a class="btn btn-sm btn-outline-secondary" href="<?= $esc($baseUrl . '/employee-benefits-list') ?>"><i class="fas fa-list mr-1" aria-hidden="true"></i> ወደ ዝርዝር</a>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-body">
                <?php if (!$ready): ?>
                    <p class="alert alert-warning mb-0">የጥቅማ ጥቅም ማስቀመጫው ገና አልተዘጋጀም።</p>
                <?php else: ?>
                    <?php if ($id !== null && ($employee || $firstRow)): ?>
                        <div class="bg-light border rounded p-3 mb-3">
                            <h4 class="h5"><?= $esc($employee['employee_name'] ?? $firstRow['employee_name']) ?></h4>
                            <?php if ($employee): ?>
                                <p class="text-muted mb-2"><?= $esc($employee['job_name']) ?> · ደረጃ <?= $esc($employee['dereja'] ?? '—') ?></p>
                                <?php require __DIR__ . '/partials/employee-salary-summary.php'; ?>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <form method="get" action="<?= $esc($historyUrl) ?>" class="form-inline mb-3">
                        <label class="sr-only" for="benefit-search">ፈልግ</label>
                        <input type="search" name="q" class="form-control mr-2" id="benefit-search" value="<?= $esc($search) ?>"
                               placeholder="ስም፣ መለያ፣ መደብ፣ ምክንያት" maxlength="120">
                        <button type="submit" class="btn btn-outline-primary"><i class="fas fa-search" aria-hidden="true"></i> ፈልግ</button>
                        <?php if ($search !== ''): ?><a class="btn btn-link" href="<?= $esc($historyUrl) ?>"><i class="fas fa-eraser mr-1" aria-hidden="true"></i> አጽዳ</a><?php endif; ?>
                    </form>
                    <?php if (!$result['rows']): ?>
                        <p class="text-muted mb-0">የጥቅማ ጥቅም መዝገብ አልተገኘም።</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-bordered table-hover mb-2">
                                <thead class="thead-light">
                                    <tr>
                                        <?php if ($id === null): ?><th>ሠራተኛ</th><?php endif; ?>
                                        <th>በምዝገባው ጊዜ የነበረ መደብ</th>
                                        <th>ምክንያት</th>
                                        <th class="text-right">የመደቡ ደመወዝ (ብር)</th>
                                        <th class="text-right">ጭማሪ / ቅናሽ (ብር)</th>
                                        <th class="text-right">የጭማሪና ቅናሽ ድምር (ብር)</th>
                                        <th class="text-right">ጠቅላላ ደመወዝ (ብር)</th>
                                        <th>እርከን</th>
                                        <th>ተፈጻሚ የሚሆንበት ቀን</th>
                                        <th><?= $id === null ? 'ታሪክ' : 'የመዘገበው' ?></th>
                                        <?php if ($id !== null): ?><th>ተግባር</th><?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($result['rows'] as $row): ?>
                                        <tr>
                                            <?php if ($id === null): ?>
                                                <td><strong><?= $esc($row['employee_name']) ?></strong><br><small><?= $esc($row['employee_code']) ?></small></td>
                                            <?php endif; ?>
                                            <td><?= $esc($row['position_name']) ?><br><small>ደረጃ <?= $esc($row['position_grade'] ?? '—') ?></small></td>
                                            <td><?= $esc($reasons[$row['reason_type']] ?? $row['reason_type']) ?>
                                                <?php if ($id !== null): ?><br><small><?= $esc($row['reason']) ?></small><?php endif; ?>
                                                <?php if (!empty($row['voided_at'])): ?>
                                                    <br><span class="badge badge-secondary">የተሰረዘ</span>
                                                <?php elseif (!empty($row['updated_at'])): ?>
                                                    <br><span class="badge badge-info">የታረመ</span>
                                                <?php endif; ?>
                                                <?php if ($id !== null && !empty($row['correction_reason'])): ?>
                                                    <br><small><?= $esc($row['correction_reason']) ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-right text-nowrap"><?= $money($row['base_salary']) ?></td>
                                            <td class="text-right text-nowrap"><?= $row['amount_change'] > 0 ? '+' : '' ?><?= $money($row['amount_change']) ?></td>
                                            <td class="text-right text-nowrap"><?= $money((float) $row['total_salary'] - (float) $row['base_salary']) ?></td>
                                            <td class="text-right text-nowrap font-weight-bold"><?= $money($row['total_salary']) ?></td>
                                            <td class="text-nowrap"><?= (int) $row['step_after'] ?> (<?= $row['step_change'] > 0 ? '+' : '' ?><?= (int) $row['step_change'] ?>)</td>
                                            <td class="text-nowrap">
                                                <?= $dateLabel($row['effective_date']) ?>
                                                <?php if (empty($row['voided_at']) && $row['effective_date'] > $today): ?>
                                                    <br><span class="badge badge-light border">ገና ተፈጻሚ ያልሆነ</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($id === null): ?>
                                                    <a class="btn btn-sm btn-outline-primary text-nowrap" href="<?= $esc($baseUrl . '/employee-benefits-history/' . $row['employee_uuid']) ?>">
                                                        <i class="fas fa-eye mr-1" aria-hidden="true"></i> ዝርዝር እይ (<?= (int) $row['adjustment_count'] ?>)
                                                    </a>
                                                <?php else: ?>
                                                    <?= $esc($row['registered_by_name'] ?: '—') ?>
                                                <?php endif; ?>
                                            </td>
                                            <?php if ($id !== null): ?>
                                                <td>
                                                    <a class="btn btn-xs btn-outline-primary" href="<?= $esc($baseUrl . '/employee-benefits-letter/' . $row['id']) ?>">
                                                        <i class="fas fa-file-alt mr-1" aria-hidden="true"></i> ደብዳቤ
                                                    </a>
                                                    <?php if (!empty($canCorrect) && empty($row['voided_at'])): ?>
                                                        <a class="btn btn-xs btn-outline-secondary" href="<?= $esc($baseUrl . '/employee-benefits-edit/' . $row['id']) ?>">
                                                            <i class="fas fa-edit mr-1" aria-hidden="true"></i> አስተካክል
                                                        </a>
                                                        <details class="mt-1">
                                                            <summary class="text-danger"><i class="fas fa-trash-alt mr-1" aria-hidden="true"></i> ሰርዝ</summary>
                                                            <form method="post" action="<?= $esc($baseUrl . '/employee-benefits-remove') ?>" class="mt-2">
                                                                <input type="hidden" name="id" value="<?= $esc($row['id']) ?>">
                                                                <input type="hidden" name="revision" value="<?= (int) $row['revision'] ?>">
                                                                <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
                                                                <label class="sr-only" for="void-<?= $esc($row['id']) ?>">የስረዛው ምክንያት</label>
                                                                <input class="form-control form-control-sm" id="void-<?= $esc($row['id']) ?>" name="correction_reason"
                                                                       maxlength="500" placeholder="የስረዛው ምክንያት" required>
                                                                <button type="submit" class="btn btn-sm btn-danger mt-1"><i class="fas fa-trash-alt mr-1" aria-hidden="true"></i> ስረዛውን አረጋግጥ</button>
                                                            </form>
                                                        </details>
                                                    <?php endif; ?>
                                                </td>
                                            <?php endif; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <nav class="d-flex align-items-center justify-content-between flex-wrap" aria-label="የጥቅማ ጥቅም ገጾች">
                            <small class="text-muted">ገጽ <?= $result['page'] ?> / <?= $result['lastPage'] ?></small>
                            <div>
                                <?php if ($result['page'] > 1): ?><a class="btn btn-sm btn-outline-secondary" href="<?= $esc($pageUrl($result['page'] - 1)) ?>"><i class="fas fa-angle-left mr-1" aria-hidden="true"></i> ቀዳሚ</a><?php endif; ?>
                                <?php if ($result['page'] < $result['lastPage']): ?><a class="btn btn-sm btn-outline-secondary" href="<?= $esc($pageUrl($result['page'] + 1)) ?>"><i class="fas fa-angle-right mr-1" aria-hidden="true"></i> ቀጣይ</a><?php endif; ?>
                            </div>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>
