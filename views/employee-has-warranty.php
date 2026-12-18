<?php
// WarrantyController::showActiveWarranties supplies attached/active guarantees and links to their details and letters.
use App\Helpers\EthiopianDateHelper;

$baseUrl = rtrim($_ENV['BASE_URL'], '/');
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?>
<section class="content">
  <div class="container-fluid">
    <div class="card card-primary card-outline">
      <div class="card-header">
        <h6 class="card-title">ዋስትና ያለባቸው</h6>
      </div>
      <div class="card-body">
        <table id="example1" data-empty-msg="ምንም ዋስትና ያለበት ሠራተኛ የለም።" class="table table-bordered table-striped small" style="color: #000;">
          <thead class="thead-light">
            <tr>
              <th>#</th>
              <th>መለያ ቁጥር</th>
              <th>ስም</th>
              <th>የሥራ መደብ</th>
              <th>ጾታ</th>
              <th>ተቋም / መሥሪያ ቤት</th>
              <th>የሚዋሱት ሰው ስም</th>
              <th>የምዝገባ ቀን</th>
              <th>ተግባር</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($employees ?? [] as $index => $employee):
              $recordId = rawurlencode($employee['record_id']);
              $employeeId = rawurlencode($employee['uuid']);
              $date = EthiopianDateHelper::parseGregorianDate(substr($employee['warranty_created_at'] ?? '', 0, 10));
              $ethDate = $date ? EthiopianDateHelper::toEthCalendar($date->format('d'), $date->format('m'), $date->format('Y')) : null;
            ?>
              <tr>
                <td><?= $index + 1 ?></td>
                <td><?= $escape($employee['employee_id'] ?? '') ?></td>
                <td><?= $escape(trim(($employee['first_name'] ?? '') . ' ' . ($employee['father_name'] ?? '') . ' ' . ($employee['g_father_name'] ?? ''))) ?></td>
                <td><?= $escape($employee['job_name'] ?? '') ?></td>
                <td><?= ($employee['sex'] ?? '') === 'Male' ? 'ወንድ' : 'ሴት' ?></td>
                <td><?= $escape($employee['to_whom'] ?? '') ?></td>
                <td><?= $escape($employee['the_person'] ?? '') ?></td>
                <td>
                  <?php if ($ethDate): ?>
                    <?= EthiopianDateHelper::getMonthName($ethDate['month']) ?> <?= $ethDate['day'] ?> <?= $ethDate['year'] ?>
                  <?php endif; ?>
                </td>
                <td>
                  <a href="<?= $escape($baseUrl . '/employee-warranty-letter/' . $recordId) ?>" class="btn btn-sm btn-outline-primary">
                    <i class="fas fa-file-alt mr-1" aria-hidden="true"></i> ደብዳቤ
                  </a>
                  <a href="<?= $escape($baseUrl . '/employee-warranty-views/' . $employeeId . '/' . $recordId) ?>" class="btn btn-sm btn-outline-warning">
                    <i class="fas fa-unlock-alt mr-1" aria-hidden="true"></i> ዋስትና አንሳ
                  </a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</section>
