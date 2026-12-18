<?php
// EmployeeDossierController supplies scoped employees, search criteria and export links.
use App\Models\EmployeeDossier;
use App\Models\EmployeeSeparation;
use App\Helpers\DossierExport;

$esc = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$base = rtrim($_ENV['BASE_URL'], '/');
$url = static fn (string $route, array $query): string => $base . '/' . $route . '?' . http_build_query(array_filter($query, static fn ($v) => $v !== ''));
$export = static fn (string $format, array $query): string => $url('employee-dossier-export', ['format' => $format] + $query);
?>
<section class="content" lang="am">
    <div class="container-fluid">
        <div class="card card-primary card-outline">
            <div class="card-header">
                <h3 class="card-title font-weight-bold"><i class="fas fa-folder-open mr-2" aria-hidden="true"></i>የሠራተኛ ሙሉ ማህደርና ኤክስፖርት</h3>
            </div>
            <div class="card-body">
                <form method="get" action="<?= $esc($base . '/employee-dossier') ?>">
                    <?php if ($filters['employee'] !== ''): ?>
                        <input type="hidden" name="employee" value="<?= $esc($filters['employee']) ?>">
                    <?php endif; ?>
                    <div class="form-row">
                        <div class="form-group col-md-4">
                            <label for="dossier-director">ዳይሬክቶሬት</label>
                            <select id="dossier-director" name="director" class="form-control">
                                <option value="">ሁሉም ዳይሬክቶሬቶች</option>
                                <?php foreach ($directorates as $director): ?>
                                    <option value="<?= $esc($director['id']) ?>" <?= $filters['director'] === $director['id'] ? 'selected' : '' ?>>
                                        <?= $esc($director['director_name']) ?><?= $director['is_deleted'] ? ' (የተሰረዘ)' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group col-md-3">
                            <label for="dossier-state">የሠራተኛ ሁኔታ</label>
                            <select id="dossier-state" name="state" class="form-control">
                                <?php foreach (EmployeeDossier::STATES as $value => $label): ?>
                                    <option value="<?= $esc($value) ?>" <?= $filters['state'] === $value ? 'selected' : '' ?>><?= $esc($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group col-md-3">
                            <label for="dossier-search">ፍለጋ</label>
                            <input id="dossier-search" type="search" name="q" class="form-control" maxlength="120"
                                   value="<?= $esc($filters['q']) ?>" placeholder="ስም፣ መለያ፣ መደብ">
                        </div>
                        <div class="form-group col-md-2 align-self-end d-flex">
                            <button type="submit" class="btn btn-primary flex-grow-1 mr-1"><i class="fas fa-search mr-1" aria-hidden="true"></i>ፈልግ</button>
                            <a href="<?= $esc($base . '/employee-dossier') ?>" class="btn btn-outline-secondary" title="ማጣሪያ አጽዳ" aria-label="ማጣሪያ አጽዳ"><i class="fas fa-eraser" aria-hidden="true"></i></a>
                        </div>
                    </div>
                </form>
                <div class="border rounded bg-light p-3 mb-3 d-flex flex-wrap align-items-center justify-content-between">
                    <div class="mr-3 mb-2">
                        <strong><?= (int) $result['total'] ?> ሠራተኞች</strong>
                        <div class="small text-muted">የተመረጠው ሙሉ ዝርዝር፣ የሥራ ታሪክ፣ ደብዳቤዎችና ሰነዶች</div>
                    </div>
                    <?php if ($result['total'] > 0): ?>
                        <div class="d-flex flex-wrap">
                            <a class="btn btn-success mr-2 mb-2" data-dossier-download data-no-request-loader href="<?= $esc($export('xlsx', $filters)) ?>">
                                <i class="fas fa-file-excel mr-1" aria-hidden="true"></i>ሙሉ Excel
                            </a>
                            <a class="btn btn-primary mr-2 mb-2" data-dossier-download data-no-request-loader href="<?= $esc($export('zip', $filters)) ?>">
                                <i class="fas fa-file-archive mr-1" aria-hidden="true"></i>ሙሉ ማህደር ZIP
                            </a>
                            <a class="btn btn-outline-primary mb-2" target="_blank" rel="noopener" href="<?= $esc($url('employee-dossier-print', $filters)) ?>">
                                <i class="fas fa-print mr-1" aria-hidden="true"></i>ሙሉ ህትመት / PDF
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
                <p id="dossier-download-status" class="text-muted small" role="status" hidden></p>
                <?php if (!$result['rows']): ?>
                    <p class="text-muted mb-0">የሠራተኛ መረጃ አልተገኘም።</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover">
                            <thead class="thead-light">
                                <tr><th>ሠራተኛ</th><th>ዳይሬክቶሬት</th><th>የሥራ መደብ</th><th>ሁኔታ</th><th>ሙሉ ማህደር</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($result['rows'] as $row): ?>
                                    <?php $person = ['employee' => $row['uuid'], 'state' => 'all']; ?>
                                    <tr>
                                        <td><strong><?= $esc(DossierExport::name($row)) ?></strong><br><small class="text-muted"><?= $esc($row['employee_id']) ?></small></td>
                                        <td><?= $esc($row['director_name'] ?? '—') ?></td>
                                        <td><?= $esc($row['job_name'] ?? '—') ?></td>
                                        <td>
                                            <?php if ($row['separation_id']): ?>
                                                <span class="badge badge-secondary"><?= $esc(EmployeeSeparation::REASONS[$row['separation_reason']] ?? 'የለቀቀ') ?></span>
                                            <?php elseif (in_array((int) $row['is_deleted'], [1, 2], true)): ?>
                                                <span class="badge badge-danger">የተሰረዘ</span>
                                            <?php else: ?>
                                                <?= $esc(match ($row['status']) {
                                                    'Active' => 'በአገልግሎት ላይ', 'On Leave' => 'በእረፍት ላይ',
                                                    'Study Leave' => 'በትምህርት ላይ', 'Onboarding' => 'ማጽደቅ የሚጠብቅ',
                                                    default => $row['status'],
                                                }) ?>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-nowrap">
                                            <a class="btn btn-sm btn-outline-primary mb-1" target="_blank" rel="noopener" href="<?= $esc($url('employee-dossier-print', $person)) ?>">
                                                <i class="fas fa-eye mr-1" aria-hidden="true"></i>ዝርዝር / PDF
                                            </a>
                                            <a class="btn btn-sm btn-outline-success mb-1" data-dossier-download data-no-request-loader href="<?= $esc($export('xlsx', $person)) ?>"><i class="fas fa-file-excel mr-1" aria-hidden="true"></i>Excel</a>
                                            <a class="btn btn-sm btn-outline-secondary mb-1" data-dossier-download data-no-request-loader href="<?= $esc($export('zip', $person)) ?>"><i class="fas fa-file-archive mr-1" aria-hidden="true"></i>ZIP</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <nav class="d-flex justify-content-between align-items-center" aria-label="የገጽ ማሰሻ">
                        <span>ገጽ <?= (int) $result['page'] ?> / <?= (int) $result['lastPage'] ?></span>
                        <div>
                            <?php if ($result['page'] > 1): ?><a class="btn btn-sm btn-outline-secondary" href="<?= $esc($url('employee-dossier', $filters + ['page' => $result['page'] - 1])) ?>"><i class="fas fa-chevron-left mr-1"></i>ቀዳሚ</a><?php endif; ?>
                            <?php if ($result['page'] < $result['lastPage']): ?><a class="btn btn-sm btn-outline-secondary" href="<?= $esc($url('employee-dossier', $filters + ['page' => $result['page'] + 1])) ?>">ቀጣይ <i class="fas fa-chevron-right ml-1"></i></a><?php endif; ?>
                        </div>
                    </nav>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>
<script src="<?= $esc($base . '/public/js/employee-dossier.js') ?>" defer></script>
