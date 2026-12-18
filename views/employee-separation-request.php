<?php
// EmployeeSeparationController::showRequest supplies status, details and permitted approval/cancel/restore actions. The model enforces the workflow.
use App\Helpers\EthiopianDateHelper;

$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$formatDate = $formatDate ?? static fn ($value): string => $value ? substr($value, 0, 10) : '—';
$baseUrl = rtrim($_ENV['BASE_URL'], '/');
$status = $record['status'];
$promotion = $record['reason'] === 'promotion';
$requestsUrl = $baseUrl . ($promotion ? '/employee-promotion-requests' : '/employee-separation-requests');
$details = $record['form_details'] ?? [];
$trainingProfession = trim($details['training_profession'] ?? '');
$unusedLeaveDays = $details['unused_leave_days'] ?? null;
$badges = [
    'pending' => 'warning',
    'completed' => 'info',
    'approved' => 'success',
    'rejected' => 'secondary',
    'cancelled' => 'secondary',
    'reopened' => 'warning',
];
$internal = $record['movement'] === 'internal';
$title = $promotion ? 'የደረጃ ዕድገት ዝርዝር' : ($internal ? 'የመደብ ሽግግር ዝርዝር' : 'የመልቀቂያ ዝርዝር');
$appliedInternal = $internal && $status === 'completed';
$canApprove = $canApprove ?? true;
$effectiveDate = EthiopianDateHelper::parseGregorianDate($record['effective_date']);
$previousEnd = $effectiveDate?->modify('-1 day')->format('Y-m-d');
$printUrl = $baseUrl . '/employee-separation-print/' . rawurlencode($record['id']);
$editUrl = $baseUrl . '/employee-separation-edit/' . rawurlencode($record['id']);
$manageUrl = $baseUrl . '/employee-separation-manage';
$revocationReason = $record['revocation_reason'] ?? '';
$revocationDate = $record['revoked_at'] ?? null;
$assignedCode = $record['applied_employee_code'] ?? null;
$actions = [];
if (!empty($canCancel)) {
    $actions['cancel'] = [
        'label' => 'ጥያቄውን አቋርጥ',
        'description' => 'ጥያቄው ከማጽደቂያ ዝርዝሩ ይወጣል። በመልቀቂያ መዝገቡ ውስጥ ይቆያል።',
        'color' => 'secondary',
        'icon' => 'ban',
    ];
}
if (!empty($canDelete)) {
    $actions['delete'] = [
        'label' => 'ጥያቄውን ሙሉ በሙሉ ሰርዝ',
        'description' => 'ይህ ጥያቄ ከመልቀቂያ መዝገቡ ሙሉ በሙሉ ይወገዳል።',
        'color' => 'danger',
        'icon' => 'trash-alt',
    ];
}
if (!empty($canRevoke)) {
    $actions['revoke'] = [
        'label' => 'ማጽደቂያውን ሻር',
        'description' => 'የሠራተኛው መዝገብ ወደ ቀድሞ ሁኔታው ይመለሳል። ጥያቄው ለኦፊሰሩ ማስተካከያ ይመለሳል።',
        'color' => 'danger',
        'icon' => 'undo',
    ];
}
$positionLabel = static function (?string $name, ?string $code): string {
    return $name ? $name . ($code ? ' (' . $code . ')' : '') : '—';
};
?>

<section class="content" lang="am">
    <div class="container-fluid">
        <div class="card card-primary card-outline">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center">
                <h1 class="h6 m-0 font-weight-bold"><?= $escape($title) ?></h1>
                <div class="mt-2 mt-sm-0">
                    <a href="<?= $escape($requestsUrl) ?>" class="btn btn-sm btn-outline-secondary"><i class="fas fa-arrow-left mr-1" aria-hidden="true"></i> ወደ መዝገብ ተመለስ</a>
                    <?php if (!$internal && $status === 'approved' && !empty($hasArchive)): ?>
                        <a href="<?= $escape($baseUrl . '/employee-separation-archive/' . rawurlencode($record['id'])) ?>" class="btn btn-sm btn-outline-primary">
                            <i class="fas fa-archive mr-1" aria-hidden="true"></i> የሠራተኛውን ማህደር እይ
                        </a>
                    <?php endif; ?>
                    <a href="<?= $escape($printUrl) ?>" class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener">
                        <i class="fas fa-print mr-1" aria-hidden="true"></i> <?= $internal ? 'የመደብ ሽግግር ቅጽ አትም' : 'የመልቀቂያ ቅጽ አትም' ?>
                    </a>
                </div>
            </div>
            <div class="card-body">
                <dl class="row mb-0">
                    <div class="col-md-4 mb-3">
                        <dt>ሠራተኛ</dt>
                        <dd class="mb-0"><?= $escape($record['employee_name']) ?></dd>
                        <dd class="small text-muted mb-0"><?= $escape($record['employee_code'] ?? '') ?></dd>
                        <?php if ($appliedInternal && $assignedCode): ?>
                            <dd class="small mb-0">አዲሱ መለያ <?= $escape($assignedCode) ?></dd>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-4 mb-3">
                        <dt>መሥሪያ ቤት</dt>
                        <dd class="mb-0"><?= $escape($record['organization_name']) ?></dd>
                        <dd class="small text-muted mb-0"><?= $escape($record['branch_name'] ?? '') ?></dd>
                    </div>
                    <div class="col-md-4 mb-3">
                        <dt>ሁኔታ</dt>
                        <dd class="mb-0"><span class="badge badge-<?= $badges[$status] ?? 'secondary' ?>"><?= $escape($statuses[$status] ?? '—') ?></span></dd>
                    </div>
                    <?php if ($status === 'pending'): ?>
                        <div class="col-md-4 mb-3">
                            <dt>የማጽደቂያ ተቀባይ</dt>
                            <dd class="mb-0">የ«<?= $escape($record['branch_name']) ?>» HR ዳይሬክተር</dd>
                            <?php if ($record['organization_name'] !== $record['branch_name']): ?>
                                <dd class="small text-muted mb-0"><?= $escape($record['organization_name']) ?></dd>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <div class="col-md-4 mb-3">
                        <dt>የቀድሞ የሥራ መደብ</dt>
                        <dd class="mb-0"><?= $escape($positionLabel($record['old_position_name'] ?? null, $record['old_position_code'] ?? null)) ?></dd>
                    </div>
                    <?php if ($internal): ?>
                        <div class="col-md-4 mb-3">
                            <dt><?= $appliedInternal ? 'አዲሱ የሥራ መደብ' : 'የታቀደው የሥራ መደብ' ?></dt>
                            <dd class="mb-0"><?= $escape($positionLabel($record['target_position_name'] ?? null, $record['target_position_code'] ?? null)) ?></dd>
                        </div>
                    <?php elseif (!empty($record['destination_organization'])): ?>
                        <div class="col-md-4 mb-3">
                            <dt>የሚሄድበት መሥሪያ ቤት</dt>
                            <dd class="mb-0"><?= $escape($record['destination_organization']) ?></dd>
                        </div>
                    <?php endif; ?>
                    <div class="col-md-4 mb-3">
                        <dt>ምክንያት</dt>
                        <dd class="mb-0"><?= $escape($reasons[$record['reason']] ?? '—') ?></dd>
                        <?php if (!empty($record['reason_detail'])): ?>
                            <dd class="mb-0"><?= nl2br($escape($record['reason_detail'])) ?></dd>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-4 mb-3">
                        <dt>የሚፀናበት ቀን (ዓ.ም.)</dt>
                        <dd class="mb-0"><?= $escape($formatDate($record['effective_date'])) ?></dd>
                    </div>
                    <?php if ($appliedInternal && !empty($record['experience_id'])): ?>
                        <div class="col-md-4 mb-3">
                            <dt>የተመዘገበው የቀድሞ መደብ ልምድ (ዓ.ም.)</dt>
                            <dd class="mb-0">
                                ከ <?= $escape($formatDate($record['assignment_start_date'] ?? null)) ?>
                                እስከ <?= $escape($formatDate($previousEnd)) ?>
                            </dd>
                        </div>
                    <?php endif; ?>
                    <div class="col-md-4 mb-3">
                        <dt>መዝጋቢ</dt>
                        <dd class="mb-0"><?= $escape(($record['registered_by_name'] ?? '') ?: ($record['registered_by'] ?? '—')) ?></dd>
                        <dd class="small text-muted mb-0"><?= $escape($formatDate($record['registered_date'] ?? null)) ?></dd>
                    </div>
                    <?php if (!empty($record['decided_by'])): ?>
                        <div class="col-md-4 mb-3">
                            <dt>ውሳኔ የሰጠ</dt>
                            <dd class="mb-0"><?= $escape(($record['decided_by_name'] ?? '') ?: $record['decided_by']) ?></dd>
                            <dd class="small text-muted mb-0"><?= $escape($formatDate($record['decision_date'] ?? null)) ?></dd>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($record['decision_note'])): ?>
                        <div class="col-md-8 mb-3">
                            <dt>የውሳኔ ማስታወሻ</dt>
                            <dd class="mb-0"><?= nl2br($escape($record['decision_note'])) ?></dd>
                        </div>
                    <?php endif; ?>
                    <?php if ($revocationReason !== ''): ?>
                        <div class="col-md-8 mb-3">
                            <dt>የማጽደቂያ ሽረት ምክንያት</dt>
                            <dd class="mb-0"><?= nl2br($escape($revocationReason)) ?></dd>
                            <?php if ($revocationDate || !empty($record['revoked_by_name'])): ?>
                                <dd class="small text-muted mb-0">
                                    <?= $escape(implode(' · ', array_filter([
                                        $record['revoked_by_name'] ?? '',
                                        $revocationDate ? $formatDate($revocationDate) : '',
                                    ]))) ?>
                                </dd>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <div class="col-md-4 mb-3">
                        <dt>የሰለጠኑበት ሙያ</dt>
                        <dd class="mb-0"><?= $escape($trainingProfession !== '' ? $trainingProfession : '—') ?></dd>
                    </div>
                    <div class="col-md-4 mb-3">
                        <dt>ቀሪ የዓመት ፈቃድ (ቀናት)</dt>
                        <dd class="mb-0"><?= $escape($unusedLeaveDays ?? '—') ?></dd>
                    </div>
                    <?php if (!empty($details['last_salary_paid_through'])): ?>
                        <div class="col-md-4 mb-3">
                            <dt>የመጨረሻ ደመወዝ የተከፈለበት ቀን (ዓ.ም.)</dt>
                            <dd class="mb-0"><?= $escape($formatDate($details['last_salary_paid_through'])) ?></dd>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($details['property_clearance'])): ?>
                        <div class="col-md-8 mb-3">
                            <dt>የንብረት ርክክብ</dt>
                            <dd class="mb-0"><?= nl2br($escape($details['property_clearance'])) ?></dd>
                        </div>
                    <?php endif; ?>
                </dl>

                <?php if (isset($details['salary'])): ?>
                    <p class="bg-light border rounded px-3 py-2 mb-3">
                        <strong>ጠቅላላ የወር ደመወዝ</strong> <?= number_format((float) $details['salary'], 2) ?> ብር
                    </p>
                <?php endif; ?>

                <?php if ($canDecide && $status === 'pending'): ?>
                    <form action="<?= $escape($baseUrl . '/employee-separation-decide') ?>" method="post" class="border-top pt-3">
                        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                        <input type="hidden" name="request_id" value="<?= $escape($record['id']) ?>">
                        <input type="hidden" name="revision" value="<?= $escape($record['revision'] ?? '') ?>">
                        <fieldset class="form-group">
                            <legend class="h6 font-weight-bold">የዳይሬክተር ውሳኔ</legend>
                            <?php if (!$canApprove): ?>
                                <p class="small text-muted mb-2" id="separationDecisionTiming">
                                    ጥያቄውን ከ<?= $escape($formatDate($record['effective_date'])) ?> ጀምሮ ማጽደቅ ይቻላል።
                                </p>
                            <?php endif; ?>
                            <div class="form-check form-check-inline">
                                <input type="radio" class="form-check-input" id="separationApprove" name="decision" value="approve"
                                       <?= $canApprove ? '' : 'disabled aria-describedby="separationDecisionTiming"' ?>>
                                <label class="form-check-label" for="separationApprove">አጽድቅ</label>
                            </div>
                            <div class="form-check form-check-inline">
                                <input type="radio" class="form-check-input" id="separationReject" name="decision" value="reject" required>
                                <label class="form-check-label" for="separationReject">ውድቅ አድርግ</label>
                            </div>
                        </fieldset>
                        <div class="form-group">
                            <label for="separationDecisionNote">ማስታወሻ <span class="text-muted font-weight-normal">(አማራጭ)</span></label>
                            <textarea name="decision_note" class="form-control" id="separationDecisionNote" rows="2" maxlength="500"></textarea>
                        </div>
                        <button type="submit" class="btn btn-primary"><i class="fas fa-check-circle mr-1" aria-hidden="true"></i> ውሳኔውን አስቀምጥ</button>
                    </form>
                <?php endif; ?>

                <?php if (!empty($canManage) || $actions): ?>
                    <div class="border-top pt-3 d-flex flex-wrap align-items-center">
                        <?php if (!empty($canManage)): ?>
                            <a href="<?= $escape($editUrl) ?>" class="btn btn-sm btn-primary mr-2 mb-2">
                                <i class="fas fa-edit mr-1" aria-hidden="true"></i> ጥያቄውን አስተካክል
                            </a>
                        <?php endif; ?>
                        <?php foreach ($actions as $action => $settings): ?>
                            <button type="button" class="btn btn-sm btn-outline-<?= $escape($settings['color']) ?> mr-2 mb-2"
                                    data-toggle="modal" data-target="#separation-manage-<?= $escape($action) ?>">
                                <i class="fas fa-<?= $escape($settings['icon']) ?> mr-1" aria-hidden="true"></i> <?= $escape($settings['label']) ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<?php foreach ($actions as $action => $settings): ?>
    <div class="modal fade" id="separation-manage-<?= $escape($action) ?>" tabindex="-1" role="dialog"
         aria-labelledby="separation-manage-<?= $escape($action) ?>-title" aria-hidden="true" lang="am">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <form class="modal-content" action="<?= $escape($manageUrl) ?>" method="post">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <input type="hidden" name="request_id" value="<?= $escape($record['id']) ?>">
                <input type="hidden" name="revision" value="<?= $escape($record['revision'] ?? '') ?>">
                <input type="hidden" name="action" value="<?= $escape($action) ?>">
                <div class="modal-header">
                    <h2 class="modal-title h6" id="separation-manage-<?= $escape($action) ?>-title"><?= $escape($settings['label']) ?></h2>
                    <button type="button" class="close" data-dismiss="modal" aria-label="ዝጋ"><span aria-hidden="true">&times;</span></button>
                </div>
                <div class="modal-body">
                    <p class="<?= $action === 'revoke' ? '' : 'mb-0' ?>"><?= $escape($settings['description']) ?></p>
                    <?php if ($action === 'revoke'): ?>
                        <label for="separationRevokeReason">የማጽደቂያ ሽረት ምክንያት</label>
                        <textarea name="revoke_reason" id="separationRevokeReason" class="form-control"
                                  rows="3" maxlength="500" required></textarea>
                    <?php endif; ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-dismiss="modal"><i class="fas fa-arrow-left mr-1" aria-hidden="true"></i> ተመለስ</button>
                    <button type="submit" class="btn btn-<?= $escape($settings['color']) ?>"><i class="fas fa-<?= $escape($settings['icon']) ?> mr-1" aria-hidden="true"></i> <?= $escape($settings['label']) ?></button>
                </div>
            </form>
        </div>
    </div>
<?php endforeach; ?>
