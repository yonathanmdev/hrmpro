<?php
// DashboardController::details supplies the selected dashboard category, search and rows. Change list formatting here and counting rules in DashboardOverview.
$baseUrl = rtrim($_ENV['BASE_URL'] ?? '', '/');
$listUrl = $baseUrl . '/dashboard-details/' . $category;
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$titles = [
    'employees' => 'በአገልግሎት ላይ ያሉ ሠራተኞች',
    'study-leave' => 'በትምህርት ላይ ያሉ ሠራተኞች',
    'annual-leave' => 'በእረፍት ላይ ያሉ ሠራተኞች',
    'users' => 'ጠቅላላ ተጠቃሚዎች',
    'active-users' => 'ንቁ ተጠቃሚዎች',
    'branches' => 'ቅርንጫፎች',
];
$statuses = [
    'active' => 'ንቁ',
    'inactive' => 'ንቁ ያልሆነ',
    'study leave' => 'በትምህርት ላይ',
    'study leave pending' => 'የትምህርት ፈቃድ በመጠባበቅ ላይ',
    'on leave' => 'በእረፍት ላይ',
];
$roles = [
    'system_admin' => 'የሲስተም አስተዳዳሪ',
    'org_admin' => 'የተቋም አስተዳዳሪ',
    'hr_director' => 'የሰው ኃብት ዳይሬክተር',
    'hr_officer' => 'የሰው ኃብት ባለሙያ',
];
$branches = $category === 'branches';
$filters = $search !== '' ? ['q' => $search] : [];
$withFilters = static function (string $url, int $pageNumber) use ($filters): string {
    $query = $filters + ($pageNumber > 1 ? ['page' => $pageNumber] : []);
    return $url . ($query ? '?' . http_build_query($query) : '');
};
?>

<section class="content">
  <div class="container-fluid">
    <div class="card card-outline card-primary">
      <div class="card-header d-flex flex-wrap justify-content-between align-items-center">
        <h1 class="h5 font-weight-bold mb-0 py-2"><?= $escape($titles[$category]) ?></h1>
        <a href="<?= $escape($baseUrl . '/dashboard') ?>" class="btn btn-outline-secondary btn-sm ml-auto">
          <i class="fas fa-arrow-left mr-1" aria-hidden="true"></i> ወደ ዳሽቦርድ
        </a>
      </div>
      <div class="card-body">
        <form method="get" action="<?= $escape($listUrl) ?>" class="mb-3">
          <label for="dashboard-detail-search">ፈልግ</label>
          <div class="input-group" style="max-width: 28rem;">
            <input type="search" class="form-control" name="q" id="dashboard-detail-search"
                   value="<?= $escape($search) ?>" maxlength="100">
            <div class="input-group-append">
              <button type="submit" class="btn btn-primary">
                <i class="fas fa-search mr-1" aria-hidden="true"></i> ፈልግ
              </button>
              <?php if ($search !== ''): ?>
                <a href="<?= $escape($listUrl) ?>" class="btn btn-outline-secondary"><i class="fas fa-eraser mr-1" aria-hidden="true"></i> አጽዳ</a>
              <?php endif; ?>
            </div>
          </div>
        </form>

        <?php if ($loadError): ?>
          <div class="alert alert-danger mb-0" role="alert">ዝርዝሩን ማምጣት አልተቻለም።</div>
        <?php elseif (!$rows): ?>
          <p class="text-muted mb-0">የሚታይ መረጃ የለም።</p>
        <?php else: ?>
          <p class="text-muted small">
            ከ <?= number_format($total) ?> ውጤቶች
            <?= number_format(($page - 1) * $perPage + 1) ?>–<?= number_format(($page - 1) * $perPage + count($rows)) ?>
          </p>
          <div class="table-responsive">
            <table class="table table-striped mb-0">
              <thead class="thead-light">
                <tr>
                  <th scope="col">ስም</th>
                  <th scope="col"><?= $employeeList ? 'የሠራተኛ መለያ' : ($branches ? 'አማራጭ ስም' : 'ኃላፊነት') ?></th>
                  <th scope="col"><?= $employeeList ? 'የሥራ መደብ' : ($branches ? 'ዋና ቅርንጫፍ' : 'ቅርንጫፍ') ?></th>
                  <th scope="col">ሁኔታ</th>
                  <?php if ($employeeList): ?><th scope="col">ተግባር</th><?php endif; ?>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($rows as $row): ?>
                  <?php
                    $status = $row['status'] ?? '';
                    $statusLabel = $statuses[strtolower($status)] ?? $status;
                    if (!$employeeList && (int) $row['is_deleted'] !== 0) {
                        $statusLabel = 'የተሰረዘ';
                    }
                    $code = $row['code'] ?? '';
                  ?>
                  <tr>
                    <th scope="row"><?= $escape($row['name'] ?: '—') ?></th>
                    <td><?= $escape(($employeeList || $branches ? $code : ($roles[$code] ?? $code)) ?: '—') ?></td>
                    <td><?= $escape($row['context'] ?: '—') ?></td>
                    <td><?= $escape($statusLabel ?: '—') ?></td>
                    <?php if ($employeeList): ?>
                      <td><a class="btn btn-outline-primary btn-sm" href="<?= $escape($withFilters($listUrl . '/' . rawurlencode($row['id']), $page)) ?>"><i class="fas fa-eye mr-1" aria-hidden="true"></i> ዝርዝር እይ</a></td>
                    <?php endif; ?>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <?php if ($lastPage > 1): ?>
            <nav class="d-flex align-items-center mt-3" aria-label="የዝርዝሩ ገጾች">
              <?php if ($page > 1): ?>
                <a class="btn btn-outline-secondary btn-sm" href="<?= $escape($withFilters($listUrl, $page - 1)) ?>"><i class="fas fa-angle-left mr-1" aria-hidden="true"></i> ቀዳሚ</a>
              <?php endif; ?>
              <span class="small mx-3">ገጽ <?= number_format($page) ?> / <?= number_format($lastPage) ?></span>
              <?php if ($page < $lastPage): ?>
                <a class="btn btn-outline-secondary btn-sm" href="<?= $escape($withFilters($listUrl, $page + 1)) ?>"><i class="fas fa-angle-right mr-1" aria-hidden="true"></i> ቀጣይ</a>
              <?php endif; ?>
            </nav>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
  </div>
</section>
