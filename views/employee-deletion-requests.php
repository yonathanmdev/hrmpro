<?php
// EmployeeRegistrationController::showPendingDeletions supplies deletion approval, rejected and approved records; decision/restore actions go through the same controller.
$is_employee_deletion_page = true;
$approvedTab = ($_GET['status'] ?? '') === 'approved';
$employees = $approvedTab ? $approved : $pending;
$baseUrl = rtrim($_ENV['BASE_URL'], '/');
$listUrl = $baseUrl . '/employee-deletion-requests';
$emptyMessage = $approvedTab ? 'የጸደቀ የሠራተኛ ስረዛ የለም።' : 'ውሳኔ የሚጠብቅ የስረዛ ጥያቄ የለም።';
?>
<section class="content">
    <div class="container-fluid">
        <div class="card card-primary card-outline">
            <div class="card-header">
                <h3 class="card-title">የሠራተኞች ስረዛ ጥያቄዎች</h3>
            </div>
            <div class="card-body">
                <nav class="nav nav-pills mb-3" aria-label="የስረዛ ሁኔታ">
                    <a class="nav-link<?= $approvedTab ? '' : ' active' ?>" href="<?= htmlspecialchars($listUrl) ?>"
                       <?= $approvedTab ? '' : 'aria-current="page"' ?>>ውሳኔ የሚጠብቁ</a>
                    <a class="nav-link<?= $approvedTab ? ' active' : '' ?>" href="<?= htmlspecialchars($listUrl . '?status=approved') ?>"
                       <?= $approvedTab ? 'aria-current="page"' : '' ?>>ስረዛቸው የጸደቀ</a>
                </nav>

                <table id="example1" data-empty-msg="<?= htmlspecialchars($emptyMessage) ?>"
                       class="table table-bordered table-striped table-hover small text-dark"
                       <?php if ($approvedTab): ?>
                           data-restore-endpoint="<?= htmlspecialchars($baseUrl . '/?action=employee-restore-deletion') ?>"
                           data-restore-csrf="<?= htmlspecialchars($restoreCsrfToken) ?>"
                       <?php endif; ?>>
                    <thead>
                        <tr>
                            <th>ሠራተኛ</th>
                            <?php if (!$approvedTab): ?><th>የሥራ መደብ</th><?php endif; ?>
                            <th>የስረዛ ጥያቄውን ያቀረበ</th>
                            <?php if ($approvedTab): ?><th>ስረዛውን ያጸደቀ</th><?php endif; ?>
                            <th>የስረዛ ምክንያት</th>
                            <th><?= $approvedTab ? 'የጸደቀበት ቀን' : 'የተጠየቀበት ቀን' ?></th>
                            <th>ድርጊት</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($employees as $employee): ?>
                            <?php
                            $id = htmlspecialchars($employee['uuid']);
                            $name = trim(implode(' ', array_filter([$employee['first_name'], $employee['father_name'], $employee['g_father_name'] ?? null])));
                            $reason = $employee['deletion_reason'] ?? '';
                            $date = $employee[$approvedTab ? 'deletion_approved_at' : 'deleted_at'] ?? '';
                            $timestamp = strtotime($date);
                            ?>
                            <tr id="row-<?= $id ?>">
                                <td>
                                    <?= htmlspecialchars($name) ?>
                                    <div class="text-muted"><?= htmlspecialchars($employee['employee_id'] ?? '') ?></div>
                                </td>
                                <?php if (!$approvedTab): ?><td><?= htmlspecialchars($employee['job_name'] ?? '—') ?></td><?php endif; ?>
                                <td><?= htmlspecialchars($employee['deleted_by_name'] ?? '—') ?></td>
                                <?php if ($approvedTab): ?><td><?= htmlspecialchars($employee['approved_by_name'] ?? '—') ?></td><?php endif; ?>
                                <td><span title="<?= htmlspecialchars($reason) ?>"><?= htmlspecialchars(mb_strimwidth($reason, 0, 42, '…')) ?></span></td>
                                <td data-order="<?= htmlspecialchars($date) ?>"><?= $timestamp === false ? '—' : date('d/m/Y H:i', $timestamp) ?></td>
                                <td>
                                    <?php if ($approvedTab && ($employee['deletion_source'] ?? '') === 'INDIVIDUAL'): ?>
                                        <button type="button" class="btn btn-outline-success btn-sm director-restore-employee-btn"
                                                data-id="<?= $id ?>" data-name="<?= htmlspecialchars($name) ?>">
                                            <i class="fas fa-undo" aria-hidden="true"></i> ሠራተኛውን መልስ
                                        </button>
                                    <?php elseif ($approvedTab): ?>
                                        —
                                    <?php else: ?>
                                        <button type="button" class="btn btn-success btn-sm director-approval-delete-btn"
                                                data-id="<?= $id ?>" data-name="<?= htmlspecialchars($name) ?>">
                                            <i class="fas fa-check" aria-hidden="true"></i> አጽድቅ
                                        </button>
                                        <button type="button" class="btn btn-danger btn-sm director-reject-delete-btn"
                                                data-id="<?= $id ?>" data-name="<?= htmlspecialchars($name) ?>">
                                            <i class="fas fa-times" aria-hidden="true"></i> ውድቅ አድርግ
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
