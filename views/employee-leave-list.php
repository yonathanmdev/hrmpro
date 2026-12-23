<?php
// EmployeeOnleaveController::showRegisteredLeaves supplies the grouped list. Employee links open employee-leave/{uuid}.
use App\Helpers\EthiopianDateHelper;

$leaveUrl = rtrim($_ENV['BASE_URL'], '/') . '/employee-leave';
?>
<section class="content">
    <div class="container-fluid">
        <div class="card card-primary card-outline">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h1 class="h6 m-0 font-weight-bold">የተመዘገበ የዓመት እረፍት ዝርዝር</h1>
                <button type="button" class="btn btn-sm btn-primary ml-2" data-toggle="modal"
                        data-target="#employeeSearchModal" data-source="onleave">
                    <i class="fas fa-plus mr-1" aria-hidden="true"></i> መመዝገብ
                </button>
            </div>
            <div class="card-body">
                <?php if (!empty($loadError)): ?>
                    <div class="alert alert-danger mb-0" role="alert">ዝርዝሩን ማምጣት አልተቻለም። እባክዎ እንደገና ይሞክሩ።</div>
                <?php else: ?>
                    <table id="example1" class="table table-bordered table-striped table-hover small mb-0"
                           data-empty-msg="ምንም የዓመት እረፍት አልተመዘገበም።" aria-label="የተመዘገበ የዓመት እረፍት ዝርዝር">
                        <thead class="thead-light">
                            <tr>
                                <th scope="col">የሠራተኛ መለያ ቁጥር</th>
                                <th scope="col">ሙሉ ስም</th>
                                <th scope="col">የተመዘገቡ የበጀት ዓመታት ብዛት</th>
                                <th scope="col">የመጨረሻ ምዝገባ ቀን (ዓ.ም.)</th>
                                <th scope="col">ተግባር</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($records as $record): ?>
                                <?php
                                $registrationDate = substr($record['latest_registered_date'] ?? '', 0, 10);
                                $formattedDate = '—';
                                if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $registrationDate, $dateParts)
                                    && checkdate((int) $dateParts[2], (int) $dateParts[3], (int) $dateParts[1])) {
                                    $date = EthiopianDateHelper::toEthCalendar($dateParts[3], $dateParts[2], $dateParts[1]);
                                    $formattedDate = EthiopianDateHelper::getMonthName($date['month']) . ' ' . $date['day'] . '፣ ' . $date['year'];
                                }
                                $employeeName = htmlspecialchars(trim($record['employee_name'] ?? '') ?: '—');
                                $employeeUrl = htmlspecialchars($leaveUrl . '/' . rawurlencode($record['employee_uuid']));
                                ?>
                                <tr>
                                    <td><?= htmlspecialchars((string) ($record['employee_code'] ?? '—')) ?></td>
                                    <td><a href="<?= $employeeUrl ?>"><?= $employeeName ?></a></td>
                                    <td><?= (int) $record['year_count'] ?></td>
                                    <td data-order="<?= htmlspecialchars($registrationDate) ?>"><?= htmlspecialchars($formattedDate) ?></td>
                                    <td class="text-nowrap">
                                        <a href="<?= $employeeUrl ?>" class="btn btn-sm btn-outline-primary"
                                           aria-label="ዝርዝር እይ፣ <?= $employeeName ?>"><i class="fas fa-eye mr-1" aria-hidden="true"></i> ዝርዝር እይ</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>
