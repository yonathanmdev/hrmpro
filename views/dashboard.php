<?php
// DashboardController::index passes DashboardOverview totals. Card links open /dashboard-details/{category} for the matching records.
$is_dashboard = true;
$baseUrl = rtrim($_ENV['BASE_URL'] ?? '', '/');
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$cards = in_array($role, ['system_admin', 'org_admin'], true) ? [
    ['dashboard-details/users', 'ጠቅላላ ተጠቃሚዎች', 'users-cog', 'info', $total_users],
    ['dashboard-details/active-users', 'ንቁ ተጠቃሚዎች', 'user-check', 'success', $active_users],
    ['dashboard-details/branches', 'የቅርንጫፎች ብዛት', 'network-wired', 'secondary', $total_branches],
] : [
    ['dashboard-details/employees', 'በአገልግሎት ላይ ያሉ ሠራተኞች', 'users', 'primary', $total_employees],
    ['dashboard-details/study-leave', 'በትምህርት ላይ ያሉ', 'graduation-cap', 'success', $studyleave_employees],
    ['dashboard-details/annual-leave', 'በእረፍት ላይ ያሉ', 'calendar-check', 'warning', $onleave_employees],
    ['employee-separation-report', 'ሽግግር ወይም መልቀቂያ የተፈጸመላቸው', 'user-tag', 'info', $separationPeople],
];
?>

<section class="content">
  <div class="container-fluid">
    <div class="row mb-3">
      <div class="col-12">
        <div class="card card-default shadow-sm border-0" style="border-radius: 12px; background: #ffffff;">
          <div class="card-body py-4 px-4 d-flex align-items-center justify-content-start" style="gap: 24px;">
            <?php if (!empty($user['logo_url'])): ?>
              <img src="<?= $escape($baseUrl . '/serve-file?' . http_build_query(['file' => $user['logo_url'], 'type' => 'image'])) ?>"
                   alt="<?= $escape($user['alt_name'] ?? '') ?>"
                   class="hrm-bureau-logo" style="height: 65px; width: auto; object-fit: contain;">
            <?php else: ?>
              <img src="<?= $escape($baseUrl . '/images/logo_transparent.png') ?>"
                   alt="System Logo"
                   class="hrm-bureau-logo"
                   style="height: 65px; width: auto; object-fit: contain; background: transparent !important; flex-shrink: 0;">
            <?php endif; ?>
            <div class="hrm-title-container">
              <h1 class="hrm-title-main font-weight-bold" style="font-size: 24px; color: #1a365d; margin: 0 0 4px 0; line-height: 1.2; letter-spacing: -0.2px;">
                <?= $escape($user['alt_name'] ?? '') ?>
              </h1>
              <p class="hrm-title-sub text-muted font-weight-bold" style="font-size: 13px; color: #4a5568; letter-spacing: 0.4px; margin: 0;">
                Human Resource Management System
              </p>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div class="row">
      <?php foreach ($cards as [$path, $label, $icon, $color, $count]): ?>
        <div class="col-md-4 col-sm-6 mb-3">
          <a href="<?= $escape($baseUrl . '/' . $path) ?>"
             class="report-type-card card card-outline card-<?= $color ?> h-100 shadow-sm text-decoration-none"
             style="border-radius: 12px;">
            <div class="card-body text-center py-4 d-flex flex-column align-items-center justify-content-center position-relative">
              <span class="badge badge-<?= $color ?> position-absolute px-2 py-1" style="top: 12px; right: 12px; font-size: 12px; border-radius: 20px;">
                <?= $count !== null ? number_format($count) : '—' ?>
              </span>
              <i class="fas fa-<?= $icon ?> fa-2x text-<?= $color ?> mb-3 mt-2" aria-hidden="true"></i>
              <h2 class="h6 font-weight-bold mb-1" style="color: #1a365d;">
                <?= $escape($label) ?>
                <i class="fas fa-chevron-right fa-xs ml-1" aria-hidden="true"></i>
              </h2>
            </div>
          </a>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>
