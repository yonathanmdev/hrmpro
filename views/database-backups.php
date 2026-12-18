<?php
// DatabaseBackupController renders the backup catalogue, key retrieval, creation and restore mode forms. BackupData and BackupArchive implement the database/archive operations.
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$base = rtrim($_ENV['BASE_URL'], '/');
?>
<section class="content">
    <div class="container-fluid">
        <h2 class="h4 font-weight-bold">የዳታቤዝ ባካፕ እና ሪስቶር</h2>
        <p class="text-muted"><?= $scope === null ? 'የሲስተሙ ዳታቤዝ' : 'የእርስዎ ቅርንጫፍና ንዑስ ቅርንጫፎቹ' ?></p>
        <?php if (!$ready): ?>
            <p class="alert alert-warning">የባካፕ ቁልፍ ማስቀመጫው ገና አልተዘጋጀም።</p>
        <?php else: ?>
            <?php if ($key !== null): ?>
                <div class="alert alert-info">
                    <label for="backup-key-value">የባካፑ ZIP ቁልፍ</label>
                    <input id="backup-key-value" class="form-control font-weight-bold" readonly value="<?= $escape($key['value']) ?>">
                    <p class="mb-0 mt-2"><small>የባካፕ መለያ <?= $escape($key['id']) ?>። ቁልፉን በደህንነት ያስቀምጡ።</small></p>
                </div>
            <?php endif; ?>
            <div class="row">
                <div class="col-lg-4">
                    <div class="card card-outline card-primary">
                        <div class="card-header"><h3 class="card-title">የዳታቤዝ ZIP ባካፕ</h3></div>
                        <div class="card-body">
                            <p>ለዚህ ወሰን የተመዘገበውን ዳታ በቁልፍ የሚከፈት ZIP ውስጥ ያስቀምጡ።</p>
                            <form method="post" action="<?= $escape($base . '/database-backup-create') ?>">
                                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                                <button type="submit" class="btn btn-primary"><i class="fas fa-database mr-1" aria-hidden="true"></i> ባካፕ ፍጠር</button>
                            </form>
                        </div>
                    </div>
                </div>
                <div class="col-lg-8">
                    <div class="card card-outline card-warning">
                        <div class="card-header"><h3 class="card-title">ሪስቶር</h3></div>
                        <div class="card-body">
                            <form method="post" enctype="multipart/form-data" action="<?= $escape($base . '/database-backup-restore') ?>">
                                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                                <div class="form-row">
                                    <div class="form-group col-md-6">
                                        <label for="backup-existing">የተቀመጠ ZIP ይምረጡ</label>
                                        <select id="backup-existing" name="backup_id" class="form-control">
                                            <option value="">ይምረጡ</option>
                                            <?php foreach ($backups as $backup): ?>
                                                <option value="<?= $escape($backup['id']) ?>"><?= $escape($backup['created_at'] . ' · ' . substr($backup['id'], 0, 8)) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="form-group col-md-6">
                                        <label for="backup-file">ወይም ZIP ፋይል ይጫኑ</label>
                                        <input class="form-control-file" id="backup-file" name="archive" type="file" accept=".zip,application/zip">
                                    </div>
                                </div>
                                <div class="form-row">
                                    <div class="form-group col-md-6">
                                        <label for="backup-restore-key">የZIP ቁልፍ</label>
                                        <input id="backup-restore-key" name="key" type="password" autocomplete="off" minlength="48" maxlength="48" class="form-control" required>
                                    </div>
                                    <div class="form-group col-md-6">
                                        <label for="backup-restore-password">የአስተዳዳሪው የይለፍ ቃል</label>
                                        <input id="backup-restore-password" name="confirm_password" type="password" autocomplete="current-password" class="form-control" required>
                                    </div>
                                </div>
                                <fieldset class="form-group">
                                    <legend class="h6 font-weight-bold">የሪስቶር ዘዴ</legend>
                                    <div class="custom-control custom-radio">
                                        <input id="backup-merge" type="radio" name="mode" value="merge" class="custom-control-input" checked>
                                        <label for="backup-merge" class="custom-control-label">አዘምንና የጎደለውን መልስ</label>
                                    </div>
                                    <div class="custom-control custom-radio">
                                        <input id="backup-replace" type="radio" name="mode" value="replace" class="custom-control-input">
                                        <label for="backup-replace" class="custom-control-label">በባካፑ ሙሉ በሙሉ ተካ</label>
                                    </div>
                                </fieldset>
                                <div class="custom-control custom-checkbox mb-3">
                                    <input id="backup-replace-confirmation" name="confirm_replace" value="yes" type="checkbox" class="custom-control-input">
                                    <label for="backup-replace-confirmation" class="custom-control-label">ሙሉ በሙሉ መተካት ስመርጥ በባካፑ የሌሉት መዝገቦች እንዲወገዱ አረጋግጣለሁ።</label>
                                </div>
                                <button type="submit" class="btn btn-warning"><i class="fas fa-undo mr-1" aria-hidden="true"></i> ሪስቶር አድርግ</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-header"><h3 class="card-title">የተቀመጡ ባካፖች</h3></div>
                <div class="card-body table-responsive">
                    <?php if (!$backups): ?>
                        <p class="text-muted mb-0">ባካፕ አልተዘጋጀም።</p>
                    <?php else: ?>
                        <table class="table table-hover mb-0">
                            <thead><tr><th>መለያ</th><th>የተዘጋጀበት ጊዜ</th><th>መጠን</th><th>ተግባር</th></tr></thead>
                            <tbody>
                                <?php foreach ($backups as $backup): ?>
                                    <tr>
                                        <td><code><?= $escape($backup['id']) ?></code></td>
                                        <td><?= $escape($backup['created_at']) ?></td>
                                        <td><?= number_format($backup['size_bytes'] / 1024, 1) ?> KB</td>
                                        <td>
                                            <a class="btn btn-sm btn-outline-primary" href="<?= $escape($base . '/database-backup-download/' . $backup['id']) ?>"><i class="fas fa-file-archive mr-1" aria-hidden="true"></i> ZIP አውርድ</a>
                                            <details class="mt-1">
                                                <summary><i class="fas fa-key mr-1" aria-hidden="true"></i> የZIP ቁልፍ አሳይ</summary>
                                                <form method="post" action="<?= $escape($base . '/database-backup-key') ?>" class="form-inline mt-2">
                                                    <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                                                    <input type="hidden" name="backup_id" value="<?= $escape($backup['id']) ?>">
                                                    <label class="sr-only" for="backup-password-<?= $escape($backup['id']) ?>">የአስተዳዳሪ የይለፍ ቃል</label>
                                                    <input class="form-control form-control-sm mr-2" id="backup-password-<?= $escape($backup['id']) ?>"
                                                           name="confirm_password" type="password" autocomplete="current-password" placeholder="የይለፍ ቃል" required>
                                                    <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="fas fa-eye mr-1" aria-hidden="true"></i> አሳይ</button>
                                                </form>
                                            </details>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>
