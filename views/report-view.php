<?php
// Printable employee counts and payroll summary from ReportController/ReportModel. Change table layout here and query rules in the model.
use App\Helpers\EthiopianDateHelper; 
$is_report_view_page = true;
$branchId = $branchId ?? ($_SESSION['user']['branch_id'] ?? null);
$reportType = $reportType ?? ($_GET['type'] ?? 'employees');

// ─── ከባክኤንድ የመጣውን የብራንች ስም መውሰጃ ───
$branchName = $genderSummary['branch_name'] ?? 'የሥራና ሥልጠና ቢሮ';
$reportTitle = match($reportType) {
    'employees' => 'የሰራተኞች ብዛት ማጠቃለያ ሪፖርት (በጾታ እና ቅጥር ሁኔታ)',
    'payroll'   => 'የደመወዝ ሪፖርት ማጠቃለያ',
    default     => 'ሪፖርት'
};

// ቁጥሮች
$kuwend = $genderSummary['permanent_male'] ?? 0;
$kuset  = $genderSummary['permanent_female'] ?? 0;
$sumk   = $kuwend + $kuset;

$giwend = $genderSummary['temporary_male'] ?? 0;
$giset  = $genderSummary['temporary_female'] ?? 0;
$sumg   = $giwend + $giset;
$totalMale = $genderSummary['total_male'] ?? ($kuwend + $giwend);
$totalFemale = $genderSummary['total_female'] ?? ($kuset + $giset);
$totalEmployees = $genderSummary['total_count'] ?? ($totalMale + $totalFemale);

// የባለሙያ መረጃ
$hr_firstnameu  = $_SESSION['user']['first_name'] ?? 'ያልታወቀ';
$hr_middlenameu = $_SESSION['user']['father_name'] ?? 'ባለሙያ';

$today      = date('Y-m-d');
              $endParts   = explode('-', $today);
              $endEth     = EthiopianDateHelper::toEthCalendar($endParts[2], $endParts[1], $endParts[0]);

?>

<style>
  .report-page-container { background: #f4f6f9; padding: 20px; font-family: 'Segoe UI', sans-serif; }
  .table-summary-wrapper { padding: 24px; max-width: 1000px; margin: 20px auto; background: #fff; box-shadow: 0 0 10px rgba(0,0,0,0.05); }
  
  #customers {
    width: 100%;
    border-collapse: collapse;
    color: #000;
    font-size: 14px;
    margin-top: 15px;
  }
  #customers th, #customers td {
    border: 1px solid #333 !important;
    text-align: center;
    padding: 10px;
    vertical-align: middle;
  }
  #customers th {
    background-color: #f2f2f2;
    font-weight: bold;
  }
</style>

<div class="report-page-container">

  <div class="table-summary-wrapper">

    <div class="text-center mb-4 pt-2">
      <h4 class="font-weight-bold" style="color: #222;"><?= htmlspecialchars($reportTitle) ?></h4>
      <p class="text-muted small mb-1">የመስሪያ ቤቱ ስም፦ <b><?= htmlspecialchars($branchName) ?></b></p>
      <p class="text-muted small">የተዘጋጀበት ቀን: <?= EthiopianDateHelper::getMonthName($endEth['month']) ?> <?= $endEth['day'] ?> /<?= $endEth['year'] ?> ዓ.ም
</p>
      
    </div>

    <table border="1" cellspacing="0" cellpadding="12" id="customers">
      <thead>
        <tr>
          <th rowspan="3">ተ.ቁ</th>
          <th rowspan="3">የመስሪያ ቤቱ ሥም</th>
          <th colspan="6">በቢሮው ውስጥ የሚገኙ ቋሚና ጊዚያዊ እንዲሁም የኩንትራት ሠራተኞች ብዛት</th>
          <th rowspan="2" colspan="3">በቢሮው የሚገኙ ጠቅላላ ሠራተኞች ብዛት</th>
        </tr>
        <tr>
          <th colspan="3">ቋሚ</th>
          <th colspan="3">ጊዜያዊ /ኩንትራት/</th>
        </tr>
        <tr>
          <th>ወንድ</th>
          <th>ሴት</th>
          <th>ድምር</th>
          <th>ወንድ</th>
          <th>ሴት</th>
          <th>ድምር</th>
          <th>ወንድ</th>
          <th>ሴት</th>
          <th>ድምር</th>
        </tr>
      </thead>
      <tbody>
        <tr>
          <td>01</td>
          <td style="text-align: left; padding-left: 15px; font-weight: bold;">
            <?= htmlspecialchars($branchName) ?>
          </td>
          <td><?= number_format($kuwend) ?></td>
          <td><?= number_format($kuset) ?></td>
          <td style="font-weight: bold; background-color: #fcfcfc;"><?= number_format($sumk) ?></td>
          <td><?= number_format($giwend) ?></td>
          <td><?= number_format($giset) ?></td>
          <td style="font-weight: bold; background-color: #fcfcfc;"><?= number_format($sumg) ?></td>
          <td style="font-weight: bold; color: #0056b3;"><?= number_format($totalMale) ?></td>
          <td style="font-weight: bold; color: #28a745;"><?= number_format($totalFemale) ?></td>
          <td style="font-weight: bold; color: #dc3545; background-color: #f5f5f5;"><?= number_format($totalEmployees) ?></td>
        </tr>
      </tbody>
    </table>

    <div class="mt-5 pt-4 clearfix" style="font-size: 14px; color: #000;">
      <div style="float: right; text-align: right; width: 100%;">
        <center>ያዘጋጀዉ ባለሙያ ስም፦ <b><?= htmlspecialchars($hr_firstnameu . " " . $hr_middlenameu) ?></b> &nbsp;&nbsp;&nbsp;&nbsp;
        ፊርማ፦ ......................... &nbsp;&nbsp;&nbsp;&nbsp;
        ቀን፦ <b><?= EthiopianDateHelper::getMonthName($endEth['month']) ?> <?= $endEth['day'] ?>/ <?= $endEth['year'] ?>
</b> ዓ.ም</center>
      </div>
    </div>

  </div>
</div>
