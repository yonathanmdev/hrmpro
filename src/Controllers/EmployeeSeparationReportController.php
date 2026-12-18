<?php
// Parse period and demographic filters, scope the query, and prepare chart and name-list data for employee-separation-report.php using EmployeeSeparationReport.

namespace App\Controllers;

use App\Helpers\AuthHelper;
use App\Helpers\EmployeeSeparationPeriods;
use App\Helpers\EthiopianDateHelper;
use App\Models\DashboardOverview;
use App\Models\EmployeeSeparation;
use App\Models\EmployeeSeparationReport;
use PDOException;

class EmployeeSeparationReportController extends BaseController
{
    private const PERIODS = [
        'all' => 'ሁሉም ጊዜያት',
        'fiscal' => 'የበጀት ዓመት',
        'week' => 'ሳምንት',
        'month' => 'ወር',
        'quarter' => 'ሩብ ዓመት',
        'half' => 'ስድስት ወር',
        'year' => 'የዘመን መቁጠሪያ ዓመት',
        'custom' => 'የተመረጡ ቀናት',
    ];

    // HTTP route /employee-separation-report (registered in the router).
    public function index(): void
    {
        AuthHelper::checkRole(['hr_director', 'hr_officer']);
        $organization = $_SESSION['user']['organization_id'] ?? '';
        $branch = $_SESSION['user']['branch_id'] ?? '';
        if ($organization === '' || $branch === '') {
            $_SESSION['error'] = 'ሪፖርቱን ለማየት የቅርንጫፍ ምደባ ያስፈልጋል።';
            header('Location: ' . rtrim($_ENV['BASE_URL'], '/') . '/dashboard', true, 303);
            return;
        }
        header('Cache-Control: private, no-store');

        $periods = self::PERIODS;
        $filterOptions = [
            'reason' => EmployeeSeparation::REASONS,
            'movement' => ['internal' => 'የውስጥ ሽግግር', 'external' => 'ከተቋሙ መልቀቅ'],
            'sex' => ['male' => 'ወንድ', 'female' => 'ሴት', 'unknown' => 'ያልተመዘገበ'],
            'tenure' => [
                'under5' => 'ከ5 ዓመት በታች', '5to9' => '5–9 ዓመት', '10to19' => '10–19 ዓመት',
                '20plus' => '20 ዓመትና በላይ', 'unknown' => 'ያልተመዘገበ',
            ],
            'status' => ['finalized' => 'የተፈጸሙ ሽግግሮችና መልቀቂያዎች', 'all' => 'ሁሉም ሁኔታዎች',
                'approved' => 'የጸደቁ የውጭ መልቀቂያዎች', 'completed' => 'የተፈጸሙ የውስጥ ሽግግሮች'] + EmployeeSeparation::STATUSES,
            'education' => [],
        ];
        $period = $this->choice('period', $periods, 'all');
        $anchorInput = $this->text('anchor');
        $anchor = EthiopianDateHelper::parseGregorianDate($anchorInput);
        $today = EmployeeSeparationPeriods::today();
        $currentFiscalYear = EmployeeSeparationPeriods::fiscalYear($today);
        $fiscalYears = [$currentFiscalYear => $currentFiscalYear . ' ዓ.ም.'];
        $loadError = false;
        $model = new EmployeeSeparationReport($this->db);
        try {
            [$firstDate, $lastDate] = $model->recordedDateRange($organization, $branch);
            $first = EthiopianDateHelper::parseGregorianDate($firstDate);
            $last = EthiopianDateHelper::parseGregorianDate($lastDate);
            $firstYear = $first ? min($currentFiscalYear, EmployeeSeparationPeriods::fiscalYear($first)) : $currentFiscalYear;
            $lastYear = $last ? max($currentFiscalYear, EmployeeSeparationPeriods::fiscalYear($last)) : $currentFiscalYear;
            $fiscalYears = [];
            foreach (range($lastYear, $firstYear) as $year) {
                $fiscalYears[$year] = $year . ' ዓ.ም.';
            }
        } catch (PDOException $error) {
            error_log('Could not load employee separation years: ' . $error->getMessage());
            $loadError = true;
            http_response_code(500);
        }
        $requestedFiscalYear = $this->text('fiscal_year');
        $fiscalYear = isset($fiscalYears[$requestedFiscalYear]) ? (int) $requestedFiscalYear : $currentFiscalYear;
        $filterError = null;
        $from = $to = null;
        if ($period === 'fiscal') {
            [$from, $to] = EmployeeSeparationPeriods::fiscalRange($fiscalYear);
            if ($requestedFiscalYear !== '' && !isset($fiscalYears[$requestedFiscalYear])) {
                $filterError = 'ከሚገኙት የበጀት ዓመታት አንዱን ይምረጡ።';
            }
        } elseif ($period === 'custom') {
            $from = EthiopianDateHelper::parseGregorianDate($this->text('from'));
            $to = EthiopianDateHelper::parseGregorianDate($this->text('to'));
            if (!$from || !$to || $from > $to) {
                $filterError = 'የመጀመሪያና የመጨረሻ ቀናትን በትክክለኛው ቅደም ተከተል ይምረጡ።';
            }
        } elseif ($period !== 'all') {
            [$from, $to] = EmployeeSeparationPeriods::range($period, $anchor ?? $today);
            if ($anchorInput !== '' && !$anchor) {
                $filterError = 'ለተመረጠው ጊዜ ትክክለኛ መነሻ ቀን ይምረጡ።';
            }
        }

        $rangeStart = $from?->format('Y-m-d');
        $rangeEnd = $to?->format('Y-m-d');
        $pageSize = (int) $this->text('page_size');
        $pageSize = in_array($pageSize, [10, 20, 50, 100], true) ? $pageSize : 20;
        $page = max(1, (int) $this->text('page'));
        $filters = [
            'period' => $period,
            'fiscal_year' => $fiscalYear,
            'anchor' => ($anchor ?? $today)->format('Y-m-d'),
            'from' => $rangeStart ?? '',
            'to' => $rangeEnd ?? '',
            'reason' => $this->choice('reason', $filterOptions['reason']),
            'movement' => $this->choice('movement', $filterOptions['movement']),
            'sex' => $this->choice('sex', $filterOptions['sex']),
            'education' => mb_substr($this->text('education'), 0, 100, 'UTF-8'),
            'tenure' => $this->choice('tenure', $filterOptions['tenure']),
            'status' => $this->choice('status', $filterOptions['status'], 'finalized'),
            'q' => mb_substr($this->text('q'), 0, 120, 'UTF-8'),
            'page_size' => $pageSize,
        ];

        $report = [
            'summary' => array_fill_keys(['people', 'records', 'internal', 'external', 'promotion', 'retirement'], 0) + ['workforce' => null],
            'breakdowns' => [], 'timeline' => [], 'rows' => [], 'education_options' => [],
            'pagination' => ['page' => 1, 'page_size' => $pageSize, 'total' => 0, 'pages' => 1],
        ];
        if (!$filterError && !$loadError) {
            try {
                $buckets = $from && $to ? EmployeeSeparationPeriods::buckets($from, $to) : null;
                $report = $model->report($organization, $branch, $filters, $buckets, $page, $pageSize);
                $report['summary']['workforce'] = (new DashboardOverview($this->db))->countEmployees($organization, $branch);
            } catch (PDOException $error) {
                error_log('Could not load employee separation report: ' . $error->getMessage());
                $loadError = true;
                http_response_code(500);
            }
        }

        $education = $report['education_options'];
        if ($filters['education'] !== '' && !in_array($filters['education'], $education, true)) {
            $education[] = $filters['education'];
        }
        foreach ($education as $value) {
            $filterOptions['education'][$value] = $value === 'unknown' ? 'ያልተመዘገበ' : str_replace('_', ' ', $value);
        }
        $query = array_filter($filters, static fn (mixed $value): bool => $value !== '');
        $formatDate = EmployeeSeparationPeriods::formatDate(...);
        $formatInputDate = EmployeeSeparationPeriods::formatInputDate(...);
        $this->render('employee-separation-report', compact('report', 'filters', 'periods', 'fiscalYears', 'filterOptions', 'rangeStart',
            'rangeEnd', 'filterError', 'loadError', 'query', 'formatDate', 'formatInputDate'));
    }

    private function text(string $key): string
    {
        $value = $_GET[$key] ?? '';
        return is_string($value) && mb_check_encoding($value, 'UTF-8') ? trim($value) : '';
    }

    private function choice(string $key, array $options, string $fallback = ''): string
    {
        $value = $this->text($key);
        return isset($options[$value]) ? $value : $fallback;
    }
}
