<?php
// EmployeeSeparationController::renderRequests supplies searchable and paginated separation/promotion records; row links open the individual request.
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$formatDate = $formatDate ?? static fn ($value): string => $value ? substr($value, 0, 10) : '—';
$promotion = $promotion ?? false;
$requestsUrl = rtrim($_ENV['BASE_URL'], '/') . ($promotion ? '/employee-promotion-requests' : '/employee-separation-requests');
$detailUrl = rtrim($_ENV['BASE_URL'], '/') . '/employee-separation-request/';
$reportUrl = rtrim($_ENV['BASE_URL'], '/') . '/employee-separation-report';
$statusFilter = $statusFilter ?? 'all';
$search = $search ?? '';
$pageSizes = $pageSizes ?? [10, 25, 50];
$total = $pagination['total'] ?? count($records ?? []);
$page = $pagination['page'] ?? 1;
$perPage = $pagination['perPage'] ?? $pageSizes[0];
$lastPage = $pagination['lastPage'] ?? 1;
$parameters = ['status' => $statusFilter, 'per_page' => $perPage];
if ($search !== '') {
    $parameters['q'] = $search;
}
$listUrl = static fn (array $changes = []): string => $requestsUrl . '?' . http_build_query(array_replace($parameters, $changes));
$pageLinks = array_unique([1, ...range(max(1, $page - 1), min($lastPage, $page + 1)), $lastPage]);
$filters = ['all' => 'ሁሉም'] + $statuses;
$filterIcons = [
    'all' => 'list', 'pending' => 'hourglass-half', 'completed' => 'exchange-alt',
    'approved' => 'check-circle', 'rejected' => 'times-circle', 'cancelled' => 'ban',
    'reopened' => 'undo',
];
$badges = [
    'pending' => 'warning',
    'completed' => 'info',
    'approved' => 'success',
    'rejected' => 'secondary',
    'cancelled' => 'secondary',
    'reopened' => 'warning',
];
$role = $_SESSION['user']['role'] ?? '';
$branchName = $_SESSION['user']['branch_name'] ?? '';
?>

<section class="content" lang="am">
    <div class="container-fluid">
        <div class="card card-primary card-outline">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center">
                <h1 class="h6 m-0 font-weight-bold"><?= $promotion ? 'የደረጃ ዕድገት ጥያቄዎች' : 'የመልቀቂያ መዝገብ' ?></h1>
                <div class="mt-2 mt-sm-0">
                    <a href="<?= $escape($reportUrl) ?>" class="btn btn-sm btn-outline-primary">
                        <i class="fas fa-chart-bar mr-1" aria-hidden="true"></i> የመልቀቂያ ሪፖርት
                    </a>
                    <?php if ($role === 'hr_officer'): ?>
                        <button type="button" class="btn btn-sm btn-primary ml-1" data-toggle="modal"
                                data-target="#employeeSearchModal" data-source="<?= $promotion ? 'promotion' : 'employee-separation' ?>">
                            <i class="fas fa-plus mr-1" aria-hidden="true"></i> <?= $promotion ? 'ደረጃ ዕድገት መመዝገብ' : 'መልቀቂያ መሙያ' ?>
                        </button>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-body">
                <nav class="d-flex flex-wrap mb-2" aria-label="የመልቀቂያ ጥያቄ ሁኔታ">
                    <?php foreach ($filters as $status => $label): ?>
                        <a href="<?= $escape($listUrl(['status' => $status])) ?>"
                           class="btn btn-sm mr-2 mb-2 <?= $status === $statusFilter ? 'btn-primary' : 'btn-outline-primary' ?>"
                           <?= $status === $statusFilter ? 'aria-current="page"' : '' ?>><i class="fas fa-<?= $escape($filterIcons[$status] ?? 'filter') ?> mr-1" aria-hidden="true"></i> <?= $escape($label) ?></a>
                    <?php endforeach; ?>
                </nav>
                <form action="<?= $escape($requestsUrl) ?>" method="get" role="search" class="form-row align-items-end mb-3">
                    <input type="hidden" name="status" value="<?= $escape($statusFilter) ?>">
                    <div class="col-12 col-md-6 col-xl-5 mb-2 mb-md-0">
                        <label for="separationSearch" class="mb-1">መዝገብ ፈልግ</label>
                        <div class="input-group input-group-sm">
                            <input type="search" id="separationSearch" name="q" value="<?= $escape($search) ?>"
                                   class="form-control" maxlength="120" placeholder="ስም፣ መለያ፣ መደብ ወይም ምክንያት">
                            <div class="input-group-append">
                                <button type="submit" class="btn btn-primary">
                                    <i class="fas fa-search mr-1" aria-hidden="true"></i> ፈልግ
                                </button>
                            </div>
                        </div>
                    </div>
                    <div class="col-auto">
                        <label for="separationPageSize" class="mb-1">በገጽ</label>
                        <select id="separationPageSize" name="per_page" class="custom-select custom-select-sm">
                            <?php foreach ($pageSizes as $size): ?>
                                <option value="<?= $size ?>" <?= $size === $perPage ? 'selected' : '' ?>><?= $size ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php if ($search !== ''): ?>
                        <div class="col-auto">
                            <a href="<?= $escape($listUrl(['q' => null])) ?>" class="btn btn-sm btn-outline-secondary"><i class="fas fa-eraser mr-1" aria-hidden="true"></i> ፍለጋውን አጽዳ</a>
                        </div>
                    <?php endif; ?>
                </form>
                <?php if (!empty($loadError)): ?>
                    <p class="alert alert-danger mb-0" role="alert">የመልቀቂያ መዝገቦቹን መጫን አልተቻለም። እንደገና ይሞክሩ።</p>
                <?php elseif (empty($records)): ?>
                    <p class="text-muted mb-0">
                        <?php if ($search !== ''): ?>
                            ከፍለጋዎ ጋር የሚዛመድ የመልቀቂያ መዝገብ አልተገኘም።
                        <?php elseif ($branchName !== ''): ?>
                            በ«<?= $escape($branchName) ?>» ቅርንጫፍ በዚህ ሁኔታ የመልቀቂያ መዝገብ የለም።
                        <?php else: ?>
                            በዚህ ቅርንጫፍ በዚህ ሁኔታ የመልቀቂያ መዝገብ የለም።
                        <?php endif; ?>
                    </p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-bordered table-striped table-sm mb-0">
                            <thead class="thead-light">
                                <tr>
                                    <th scope="col">ሠራተኛ</th>
                                    <th scope="col">የሥራ መደብ</th>
                                    <th scope="col">ምክንያት</th>
                                    <th scope="col">የሚፀናበት ቀን (ዓ.ም.)</th>
                                    <th scope="col">ሁኔታ</th>
                                    <th scope="col">ተግባር</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($records as $record): ?>
                                    <?php $status = $record['status']; ?>
                                    <tr>
                                        <td>
                                            <?= $escape($record['employee_name']) ?>
                                            <div class="small text-muted"><?= $escape($record['employee_code'] ?? '') ?></div>
                                            <?php if (!empty($record['applied_employee_code']) && $record['applied_employee_code'] !== $record['employee_code']): ?>
                                                <div class="small text-muted">አዲስ መለያ <?= $escape($record['applied_employee_code']) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?= $escape($record['old_position_name'] ?? '—') ?>
                                            <?php if ($record['movement'] === 'internal' && !empty($record['target_position_name'])): ?>
                                                <div class="small text-muted">ወደ <?= $escape($record['target_position_name']) ?></div>
                                            <?php elseif (!empty($record['destination_organization'])): ?>
                                                <div class="small text-muted">ወደ <?= $escape($record['destination_organization']) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= $escape($reasons[$record['reason']] ?? '—') ?></td>
                                        <td class="text-nowrap"><?= $escape($formatDate($record['effective_date'])) ?></td>
                                        <td>
                                            <span class="badge badge-<?= $badges[$status] ?? 'secondary' ?>"><?= $escape($statuses[$status] ?? '—') ?></span>
                                        </td>
                                        <td>
                                            <div class="d-flex flex-wrap align-items-center">
                                                <a href="<?= $escape($detailUrl . rawurlencode($record['id'])) ?>" class="btn btn-sm btn-outline-primary mr-1 mb-1">
                                                    <i class="fas fa-eye mr-1" aria-hidden="true"></i> <?= $role === 'hr_director' && $status === 'pending' ? 'ጥያቄውን ገምግም' : 'ዝርዝር እይ' ?>
                                                </a>
                                                <?php if ($role === 'hr_officer' && $status === 'reopened'): ?>
                                                    <a href="<?= $escape(rtrim($_ENV['BASE_URL'], '/') . '/employee-separation-edit/' . rawurlencode($record['id'])) ?>"
                                                       class="btn btn-sm btn-primary mb-1"><i class="fas fa-edit mr-1" aria-hidden="true"></i> አስተካክል</a>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="d-flex flex-wrap align-items-center justify-content-between mt-3">
                        <span class="small text-muted mb-2">መዝገቦች <?= ($page - 1) * $perPage + 1 ?>–<?= min($page * $perPage, $total) ?> ከ <?= $total ?></span>
                        <nav aria-label="የመልቀቂያ መዝገብ ገጾች" class="mb-2">
                            <ul class="pagination pagination-sm flex-wrap mb-0">
                                <li class="page-item <?= $page === 1 ? 'disabled' : '' ?>">
                                    <?php if ($page > 1): ?>
                                        <a href="<?= $escape($listUrl(['page' => $page - 1])) ?>" class="page-link" rel="prev">ቀዳሚ</a>
                                    <?php else: ?>
                                        <span class="page-link">ቀዳሚ</span>
                                    <?php endif; ?>
                                </li>
                                <?php $previous = 0; ?>
                                <?php foreach ($pageLinks as $number): ?>
                                    <?php if ($number > $previous + 1): ?>
                                        <li class="page-item disabled"><span class="page-link" aria-hidden="true">…</span></li>
                                    <?php endif; ?>
                                    <li class="page-item <?= $number === $page ? 'active' : '' ?>">
                                        <?php if ($number === $page): ?>
                                            <span class="page-link" aria-current="page"><?= $number ?></span>
                                        <?php else: ?>
                                            <a href="<?= $escape($listUrl(['page' => $number])) ?>" class="page-link"><?= $number ?></a>
                                        <?php endif; ?>
                                    </li>
                                    <?php $previous = $number; ?>
                                <?php endforeach; ?>
                                <li class="page-item <?= $page === $lastPage ? 'disabled' : '' ?>">
                                    <?php if ($page < $lastPage): ?>
                                        <a href="<?= $escape($listUrl(['page' => $page + 1])) ?>" class="page-link" rel="next">ቀጣይ</a>
                                    <?php else: ?>
                                        <span class="page-link">ቀጣይ</span>
                                    <?php endif; ?>
                                </li>
                            </ul>
                        </nav>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>
