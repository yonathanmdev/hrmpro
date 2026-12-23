<?php /* Role-specific module navigation. Each menu URL maps to a controller method in src/Routes; data-source on employee search opens the relevant employee form. */ ?>
  <!-- Main Sidebar Container -->
  <aside class="main-sidebar sidebar-dark-primary elevation-4">
    <!-- Brand Logo -->
    <a href="javascript:void(0)" class="brand-link">
      <img src="images/logo.png" alt="Warka Hub Logo" class="brand-image img-circle elevation-3" style="opacity: .8">
      <span class="brand-text font-weight-light small">HRMS</span>
    </a>
<?php
$first_name  = $_SESSION['user']['first_name'] ?? '';
$father_name = $_SESSION['user']['father_name'] ?? '';

$full_name    = $first_name . ' ' . $father_name;
$display_name = trim($full_name) ?: 'Guest';

// Get initials
$first_initial  = mb_strtoupper(mb_substr(trim($first_name), 0, 1, "UTF-8"), "UTF-8");
$father_initial = mb_strtoupper(mb_substr(trim($father_name), 0, 1, "UTF-8"), "UTF-8");
$initials       = $first_initial . $father_initial ?: 'GU';
?>

<!-- Sidebar -->
<div class="sidebar">
  <div class="user-panel mt-3 pb-3 mb-3 d-flex">
    <div class="image">
      <!-- Initials avatar instead of image -->
      <div class="img-circle elevation-2 d-flex align-items-center justify-content-center"
           style="width:35px; height:35px; background-color:#007bff; color:#fff; font-weight:bold; font-size:14px; line-height:35px; text-align:center;">
        <?php echo $initials; ?>
      </div>
    </div>
    <div class="info ml-2">
      <a href="javascript:void(0)" class="d-block">
        <?php echo mb_convert_case($display_name, MB_CASE_TITLE, "UTF-8"); ?>
      </a>
    </div>
  </div>

      <!-- SidebarSearch Form -->
      <div class="form-inline">
        <div class="input-group" data-widget="sidebar-search">
          <input class="form-control form-control-sidebar" type="search" placeholder="Search" aria-label="Search">
          <div class="input-group-append">
            <button class="btn btn-sidebar" type="button" aria-label="ሜኑ ፈልግ" title="ሜኑ ፈልግ">
              <i class="fas fa-search fa-fw" aria-hidden="true"></i>
            </button>
          </div>
        </div>
      </div>

      <!-- Sidebar Menu -->
      <nav class="mt-2">
        <ul class="nav nav-pills nav-sidebar flex-column" data-widget="treeview" role="menu" data-accordion="false">
          <!-- Add icons to the links using the .nav-icon class
               with font-awesome or any other icon font library -->
          <li class="nav-item menu-open small">
            <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/dashboard" class="nav-link active">
              <i class="nav-icon fas fa-tachometer-alt"></i>
              <p>
                Dashboard
              </p>
            </a>

          </li>
          
         
         <?php 
        $userRole = $_SESSION['user']['role'] ?? null; 

        if (in_array($userRole, ['system_admin', 'org_admin'], true)): ?>
          <li class="nav-item small">
            <a href="<?= htmlspecialchars(rtrim($_ENV['BASE_URL'], '/') . '/database-backups') ?>"
               class="nav-link<?= str_starts_with($_GET['action'] ?? '', 'database-backup') ? ' active' : '' ?>">
              <i class="nav-icon fas fa-database" aria-hidden="true"></i>
              <p>ባካፕ እና ሪስቶር</p>
            </a>
          </li>
        <?php endif;

        // 1. Only show the "Registration" menu if the user has one of these three roles
          if (in_array($userRole, ['system_admin', 'org_admin', 'hr_director', 'hr_officer'])): 
          ?>
           <?php if ($userRole === 'system_admin' || $userRole === 'org_admin'): ?>
     <li class="nav-item small">
    <a href="javascript:void(0)" class="nav-link">
      <i class="nav-icon fas fa-folder-plus" aria-hidden="true"></i>
      <p>
        መመዝገብ
        <i class="fas fa-angle-left right"></i>
      </p>
    </a>
    <ul class="nav nav-treeview">
      
      <?php if ($userRole === 'system_admin'): ?>
        <li class="nav-item">
            <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/register-developer" class="nav-link">
              <i class="nav-icon fas fa-laptop-code" aria-hidden="true"></i>
              <p>
                register-developer
                <span class="right badge badge-danger">New</span>
              </p>
            </a>
          </li>
          
        <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/register-organization" class="nav-link">
            <i class="nav-icon fas fa-building" aria-hidden="true"></i>
            <p>ድርጅት</p>
          </a>
        </li>
        
      <?php elseif ($userRole === 'org_admin'): ?>
        <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/register-branch" class="nav-link">
            <i class="nav-icon fas fa-code-branch" aria-hidden="true"></i>
            <p>ቅርንጫፍ</p>
          </a>
        </li>
      <?php endif; ?>
         <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/register-user" class="nav-link">
            <i class="nav-icon fas fa-user-shield" aria-hidden="true"></i>
            <p>ተቆጣጣሪ</p>
          </a>
        </li>
         

    </ul>
  </li>
  <?php endif; ?>
  <?php if ($userRole === 'system_admin'): ?>
  <li class="nav-item small">
    <a href="javascript:void(0)" class="nav-link">
      <i class="nav-icon fas fa-sliders-h" aria-hidden="true"></i>
      <p>
        BSC / Efficiency Settings
        <i class="fas fa-angle-left right"></i>
      </p>
    </a>
    <ul class="nav nav-treeview">
       <?php if ($userRole === 'system_admin'): ?>
<li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/evaluation-settings" class="nav-link">
            <i class="nav-icon fas fa-sliders-h" aria-hidden="true"></i>
            <p>BSC / Efficiency Settings</p>
          </a>
        </li>
<?php endif; ?>
    </ul>
  </li>
  <?php endif; ?>
 <?php if ($userRole === 'hr_director' || $userRole === 'hr_officer'): ?>

  <li class="nav-item small">
    <a href="javascript:void(0)" class="nav-link">
      <i class="nav-icon fas fa-sitemap" aria-hidden="true"></i>
      <p>
        ዳይሬክተር እና መደብ
        <i class="fas fa-angle-left right"></i>
      </p>
    </a>
    <ul class="nav nav-treeview">
              <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/register-director" class="nav-link">
            <i class="nav-icon fas fa-user-tie" aria-hidden="true"></i>
            <p>ዲይሬክተር</p>
          </a>
        </li>

        <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/register-position" class="nav-link">
            <i class="nav-icon fas fa-id-badge" aria-hidden="true"></i>
            <p>መደብ</p>
          </a>
        </li>
    </ul>
  </li>
<li class="nav-item small">
    <a href="javascript:void(0)" class="nav-link">
      <i class="nav-icon fas fa-users" aria-hidden="true"></i>
      <p>
       ሰራተኛ
        <i class="fas fa-angle-left right"></i>
      </p>
    </a>
    <ul class="nav nav-treeview">

        <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/employee-registration" class="nav-link">
            <i class="nav-icon fas fa-user-plus" aria-hidden="true"></i>
            <p>መመዝገብ</p>
          </a>
        </li>

        <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/employee-active" class="nav-link">
            <i class="nav-icon fas fa-address-book" aria-hidden="true"></i>
            <p>ዝርዝር</p>
          </a>
        </li>

    </ul>
  </li>

  <li class="nav-item small">
    <a href="javascript:void(0)" class="nav-link">
        <i class="nav-icon fas fa-briefcase" aria-hidden="true"></i>
        <p>
            ስራ ልምድ
            <i class="fas fa-angle-left right"></i>
        </p>
    </a>
    <ul class="nav nav-treeview">
        <li class="nav-item">
            <!-- This link triggers the modal by ID -->
            <a href="javascript:void(0)" class="nav-link" data-toggle="modal" data-target="#employeeSearchModal">
                <i class="nav-icon fas fa-file-signature" aria-hidden="true"></i>
                <p>መመዝገብ/መረጃ</p>
            </a>
        </li>
    </ul>
</li>
<li class="nav-item small">
    <a href="javascript:void(0)" class="nav-link">
        <i class="nav-icon fas fa-chart-line" aria-hidden="true"></i>
        <p>
            BSC እቅድ እና አፈጻጸም
            <i class="fas fa-angle-left right"></i>
        </p>
    </a>
    <ul class="nav nav-treeview">

        <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/bsc-plan-management" class="nav-link">
            <i class="nav-icon fas fa-file-upload" aria-hidden="true"></i>
            <p>እቅድ ማያያዝ</p>
          </a>
        </li>

        <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/efficiency-management" class="nav-link">
            <i class="nav-icon fas fa-chart-bar" aria-hidden="true"></i>
            <p>አፈጻጻም</p>
          </a>
        </li> 

    </ul>
</li>

  <li class="nav-item small">
    <a href="javascript:void(0)" class="nav-link">
      <i class="nav-icon fas fa-graduation-cap" aria-hidden="true"></i>
      <p>
        የትምህርት እድል
        <i class="fas fa-angle-left right"></i>
      </p>
    </a>
     <ul class="nav nav-treeview">
               <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/employee-scholarship-onleave" class="nav-link">
            <i class="nav-icon fas fa-file-signature" aria-hidden="true"></i>
            <p>መመዝገቢያ</p>
          </a>
        </li>
    </ul>
    <ul class="nav nav-treeview">
               <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/employee-scholarship" class="nav-link">
            <i class="nav-icon fas fa-book-reader" aria-hidden="true"></i>
            <p>በት/ት ላይ ያሉ</p>
          </a>
        </li>
    

    </ul>

   <ul class="nav nav-treeview">
    <li class="nav-item">
        <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/employee-scholarship-returnee" class="nav-link">
            <i class="nav-icon fas fa-user-graduate" aria-hidden="true"></i>
            <p>የተጠናቀቁ የትምህርት እድሎች</p>
        </a>
    </li>
</ul>

  </li>

<?php $hrAction = explode('/', trim($_GET['action'] ?? '', '/'), 2)[0]; ?>
<li class="nav-item small<?= in_array($hrAction, ['employee-promotion', 'employee-promotion-requests'], true) ? ' menu-open' : '' ?>">
    <a href="#" class="nav-link">
        <i class="nav-icon fas fa-level-up-alt" aria-hidden="true"></i>
        <p>ደረጃ ዕድገት <i class="fas fa-angle-left right" aria-hidden="true"></i></p>
    </a>
    <ul class="nav nav-treeview">
        <?php if ($userRole === 'hr_officer'): ?>
            <li class="nav-item">
                <a href="#" class="nav-link<?= $hrAction === 'employee-promotion' ? ' active' : '' ?>"
                   data-toggle="modal" data-target="#employeeSearchModal" data-source="promotion">
                    <i class="nav-icon fas fa-level-up-alt" aria-hidden="true"></i>
                    <p>መመዝገብ</p>
                </a>
            </li>
        <?php endif; ?>
        <li class="nav-item">
            <a href="<?= htmlspecialchars(rtrim($_ENV['BASE_URL'], '/') . '/employee-promotion-requests') ?>"
               class="nav-link<?= $hrAction === 'employee-promotion-requests' ? ' active' : '' ?>">
                <i class="nav-icon fas fa-clipboard-list" aria-hidden="true"></i>
                <p>የደረጃ ዕድገት ጥያቄዎች</p>
            </a>
        </li>
    </ul>
</li>

<li class="nav-item small">
    <a href="javascript:void(0)" class="nav-link">
      <i class="nav-icon fas fa-shield-alt" aria-hidden="true"></i>
      <p>
        ዋስትና
        <i class="fas fa-angle-left right"></i>
      </p>
    </a>
     <ul class="nav nav-treeview">
               <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/employee-warranty" class="nav-link">
            <i class="nav-icon fas fa-file-signature" aria-hidden="true"></i>
            <p>መመዝገቢያ</p>
          </a>
        </li>
    </ul>
    <ul class="nav nav-treeview">
               <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/employee-has-warranty" class="nav-link">
            <i class="nav-icon fas fa-user-check" aria-hidden="true"></i>
            <p>ዋስትና ያለባቸው</p>
          </a>
        </li>
    

    </ul>
  </li>


<li class="nav-item small">
    <a href="javascript:void(0)" class="nav-link">
      <i class="nav-icon fas fa-hand-holding-usd" aria-hidden="true"></i>
      <p>
        እዳ እገዳ
        <i class="fas fa-angle-left right"></i>
      </p>
    </a>
    <ul class="nav nav-treeview">
            <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/employee-debt-suspension-pending" class="nav-link">
            <i class="nav-icon fas fa-file-invoice-dollar" aria-hidden="true"></i>
            <p>መመዝገቢያ</p>
          </a>
        </li>
    </ul>
    <ul class="nav nav-treeview">
            <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/employee-debt-suspension" class="nav-link">
            <i class="nav-icon fas fa-clipboard-list" aria-hidden="true"></i>
            <p>ያለባቸው</p>
          </a>
  </li>
   </ul>
  </li>

<li class="nav-item small<?= in_array($hrAction, ['employee-leave', 'employee-leave-list', 'employee-leave-take', 'employee-leave-edit', 'employee-leave-tracking'], true) ? ' menu-open' : '' ?>">
    <a href="javascript:void(0)" class="nav-link">
        <i class="nav-icon fas fa-calendar-alt" aria-hidden="true"></i>
        <p>
            እረፍት
            <i class="fas fa-angle-left right"></i>
        </p>
    </a>
    <ul class="nav nav-treeview">
        <li class="nav-item">
          
            <a href="javascript:void(0)" class="nav-link" data-toggle="modal" data-target="#employeeSearchModal" data-source="onleave">
                <i class="nav-icon fas fa-calendar-plus" aria-hidden="true"></i>
                <p>መመዝገብ</p>
            </a>
        </li>
        <li class="nav-item">
            <a href="<?= htmlspecialchars(rtrim($_ENV['BASE_URL'], '/') . '/employee-leave-list') ?>" class="nav-link<?= $hrAction === 'employee-leave-list' ? ' active' : '' ?>"
               <?= $hrAction === 'employee-leave-list' ? 'aria-current="page"' : '' ?>>
                <i class="nav-icon fas fa-list" aria-hidden="true"></i>
                <p>የተመዘገበ ዝርዝር</p>
            </a>
        </li>
        <li class="nav-item">
            <a href="<?= htmlspecialchars(rtrim($_ENV['BASE_URL'], '/') . '/employee-leave-tracking') ?>"
               class="nav-link<?= $hrAction === 'employee-leave-tracking' ? ' active' : '' ?>"
               <?= $hrAction === 'employee-leave-tracking' ? 'aria-current="page"' : '' ?>>
                <i class="nav-icon fas fa-calendar-check" aria-hidden="true"></i>
                <p>የዓመት እረፍት መከታተያ</p>
            </a>
        </li>
    </ul>
 </li>

<?php $separationRequestsActive = in_array($hrAction, ['employee-separation-requests', 'employee-separation-request',
    'employee-separation-archive', 'employee-separation-edit'], true); ?>
<?php // Benefits navigation uses employee_search.js to open the form for the chosen employee. ?>
<?php $benefitsHistory = in_array($hrAction, ['employee-benefits-list', 'employee-benefits-history'], true); ?>
<li class="nav-item small<?= $hrAction === 'employee-benefits' || $benefitsHistory ? ' menu-open' : '' ?>">
    <a href="#" class="nav-link">
        <i class="nav-icon fas fa-coins" aria-hidden="true"></i>
        <p>ጥቅማ ጥቅም <i class="fas fa-angle-left right" aria-hidden="true"></i></p>
    </a>
    <ul class="nav nav-treeview">
        <li class="nav-item">
            <a href="<?= htmlspecialchars(rtrim($_ENV['BASE_URL'], '/') . '/employee-benefits') ?>"
               class="nav-link<?= $hrAction === 'employee-benefits' ? ' active' : '' ?>"
               data-toggle="modal" data-target="#employeeSearchModal" data-source="employee-benefits">
                <i class="nav-icon fas fa-plus-circle" aria-hidden="true"></i>
                <p>ጥቅማ ጥቅም መመዝገቢያ</p>
            </a>
        </li>
        <li class="nav-item">
            <a href="<?= htmlspecialchars(rtrim($_ENV['BASE_URL'], '/') . '/employee-benefits-list') ?>"
               class="nav-link<?= $benefitsHistory ? ' active' : '' ?>">
                <i class="nav-icon fas fa-money-check-alt" aria-hidden="true"></i>
                <p>ጥቅማ ጥቅም የተሰጣቸው</p>
            </a>
        </li>
    </ul>
</li>
<li class="nav-item small<?= in_array($hrAction, ['employee-separation', 'employee-separation-report'], true) || $separationRequestsActive ? ' menu-open' : '' ?>">
    <a href="#" class="nav-link">
        <i class="nav-icon fas fa-exchange-alt" aria-hidden="true"></i>
        <p>መልቀቂያ <i class="fas fa-angle-left right" aria-hidden="true"></i></p>
    </a>
    <ul class="nav nav-treeview">
        <?php if ($userRole === 'hr_officer'): ?>
            <li class="nav-item">
                <a href="#" class="nav-link<?= $hrAction === 'employee-separation' ? ' active' : '' ?>"
                   data-toggle="modal" data-target="#employeeSearchModal" data-source="employee-separation"
                   <?= $hrAction === 'employee-separation' ? 'aria-current="page"' : '' ?>>
                    <i class="nav-icon fas fa-file-export" aria-hidden="true"></i>
                    <p>መልቀቂያ መሙያ</p>
                </a>
            </li>
        <?php endif; ?>
        <li class="nav-item">
            <a href="<?= htmlspecialchars(rtrim($_ENV['BASE_URL'], '/') . '/employee-separation-requests') ?>"
               class="nav-link<?= $separationRequestsActive ? ' active' : '' ?>"
               <?= $hrAction === 'employee-separation-requests' ? 'aria-current="page"' : '' ?>>
                <i class="nav-icon fas fa-clipboard-list" aria-hidden="true"></i>
                <p>የመልቀቂያ ጥያቄዎች</p>
            </a>
        </li>
        <li class="nav-item">
            <a href="<?= htmlspecialchars(rtrim($_ENV['BASE_URL'], '/') . '/employee-separation-report') ?>"
               class="nav-link<?= $hrAction === 'employee-separation-report' ? ' active' : '' ?>"
               <?= $hrAction === 'employee-separation-report' ? 'aria-current="page"' : '' ?>>
                <i class="nav-icon fas fa-chart-bar" aria-hidden="true"></i>
                <p>የመልቀቂያ ሪፖርት</p>
            </a>
        </li>
    </ul>
</li>

  <li class="nav-item small">
    <a href="javascript:void(0)" class="nav-link">
      <i class="nav-icon fas fa-chart-pie" aria-hidden="true"></i>
      <p>
        ሪፖርት
        <i class="fas fa-angle-left right"></i>
      </p>
    </a>
    <ul class="nav nav-treeview">
            <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/report" class="nav-link">
            <i class="nav-icon fas fa-file-alt" aria-hidden="true"></i>
            <p>ማየት</p>
          </a>
        </li>
    </ul>
    
  </li>
  <li class="nav-item small">
    <a href="<?= htmlspecialchars(rtrim($_ENV['BASE_URL'], '/') . '/employee-dossier', ENT_QUOTES, 'UTF-8') ?>"
       class="nav-link<?= in_array($hrAction, ['employee-dossier', 'employee-dossier-print'], true) ? ' active' : '' ?>">
        <i class="nav-icon fas fa-folder-open" aria-hidden="true"></i>
        <p>ሙሉ የሠራተኛ ማህደር</p>
    </a>
  </li>
  <?php endif; ?>
<?php endif; ?>
     
<li class="nav-item small<?= ($hrAction ?? '') === 'employee-deletion-requests' ? ' menu-open' : '' ?>">
    <a href="javascript:void(0)" class="nav-link text-warning">
      <i class="nav-icon fas fa-trash-restore"></i>
      <p>
        የተሰረዙ
        <i class="fas fa-angle-left right"></i>
      </p>
    </a>
    <ul class="nav nav-treeview">
      <?php if ($userRole === 'hr_director'): ?>
        <li class="nav-item">
          <a href="<?= htmlspecialchars(rtrim($_ENV['BASE_URL'], '/') . '/employee-deletion-requests?status=approved') ?>"
             class="nav-link<?= ($hrAction ?? '') === 'employee-deletion-requests' ? ' active' : '' ?>"
             <?= ($hrAction ?? '') === 'employee-deletion-requests' ? 'aria-current="page"' : '' ?>>
            <i class="fas fa-users nav-icon text-warning" aria-hidden="true"></i>
            <p>ሠራተኞች</p>
          </a>
        </li>
      <?php endif; ?>
       <?php if ($userRole === 'system_admin'): ?>
        <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/organization-deleted-lists" class="nav-link">
            <i class="far fa-building nav-icon text-warning"></i>
            <p>ድርጅቶች</p>
          </a>
        </li>
        <?php endif; ?>
      <?php if ($userRole === 'org_admin'): ?>
         <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/deleted-branches" class="nav-link">
            <i class="fas fa-code-branch nav-icon text-warning"></i>
            <p>ቅርንጫፎች</p>
          </a>
        </li>
      <?php endif; ?>
       <?php if ($userRole === 'org_admin' || $userRole === 'system_admin'): ?>
         <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/deleted-users" class="nav-link">
            <i class="nav-icon fas fa-user-shield text-warning" aria-hidden="true"></i>
            <p>ተቆጣጣሪዎች</p>
          </a>
        </li>
        <?php elseif ($userRole === 'hr_director' || $userRole === 'hr_officer'): ?>
         <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/deleted-directors" class="nav-link">
            <i class="nav-icon fas fa-user-tie text-warning" aria-hidden="true"></i>
            <p>ዳይሬክተር</p>
          </a>
        </li>
        <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/deleted-positions" class="nav-link">
            <i class="nav-icon fas fa-id-badge text-warning" aria-hidden="true"></i>
            <p>መደብ</p>
          </a>
        </li>
       <?php endif; ?>
    </ul>
</li>

<?php if ($userRole === 'system_admin'): ?>
    <li class="nav-item small">
    <a href="javascript:void(0)" class="nav-link text-info">
      <i class="nav-icon fas fa-archive"></i>
      <p>
        Archived
        <i class="fas fa-angle-left right"></i>
      </p>
    </a>
    <ul class="nav nav-treeview">

        <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/archived-organizations" class="nav-link">
            <i class="far fa-building nav-icon text-info"></i>
            <p>Organizations</p>
          </a>
        </li>
    <li class="nav-item">
          <a href="<?= rtrim($_ENV['BASE_URL'], '/') ?>/archived-branches" class="nav-link">
             <i class="fas fa-code-branch nav-icon text-info"></i>
            <p>Branches</p>
          </a>
        </li>
        
    </ul>
</li>   
     <?php endif; ?>    
      </nav>
      <!-- /.sidebar-menu -->
    </div>
    <!-- /.sidebar -->
  </aside>
