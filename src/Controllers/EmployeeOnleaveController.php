<?php
// Annual leave balances, usage registration/correction, return tracking, cancellation and reports. Anual_rest_Model owns balances; EthiopianDateHelper and EmployeeSeparationPeriods handle dates.

namespace App\Controllers;

use App\Helpers\AnnualLeaveReport;
use App\Helpers\AuditHelper;
use App\Helpers\AuthHelper;
use App\Helpers\EthiopianDateHelper;
use App\Models\Anual_rest_Model;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDOException;
use Ramsey\Uuid\Uuid;
use Throwable;

class EmployeeOnleaveController extends BaseController
{
    private const TRACKING_FILTERS = [
        'all' => 'ሙሉ ታሪክ',
        'active' => 'በእረፍት ላይ / ያልተመለሱ',
        'tomorrow' => 'ነገ የሚመለሱ',
        'three_days' => 'በ3 ቀናት ውስጥ',
        'week' => 'በ7 ቀናት ውስጥ',
        'returned' => 'የተመለሱ',
        'cancelled' => 'የተሰረዙ ፈቃዶች',
    ];

    // HTTP route /employee-leave-list (registered in the router).
    public function showRegisteredLeaves(): void
    {
        [$organization, $branch] = $this->leaveScope();
        $model = new Anual_rest_Model($this->db);
        $records = [];
        $loadError = false;

        try {
            $records = $model->fetchForBranch($organization, $branch);
        } catch (PDOException $e) {
            error_log('Could not load registered annual leave: ' . $e->getMessage());
            $loadError = true;
            http_response_code(500);
        }

        $this->render('employee-leave-list', compact('records', 'loadError'));
    }

    // HTTP route /employee-leave (registered in the router).
    public function showOnLeavePage(array $params = []): void
    {
        [$organization, $branch] = $this->leaveScope();
        $uuid = $params['uuid'] ?? '';
        $model = new Anual_rest_Model($this->db);

        try {
            $employee = Uuid::isValid($uuid) ? $model->findEmployee($organization, $branch, $uuid) : false;
            if (!$employee) {
                $_SESSION['error'] = 'የሠራተኛው መረጃ አልተገኘም።';
                $this->redirectToLeave();
            }
            $anualRestData = $model->fetchForEmployee($organization, $branch, $uuid);
        } catch (PDOException $e) {
            error_log('Could not load employee annual leave: ' . $e->getMessage());
            $_SESSION['error'] = 'የእረፍት መረጃውን መጫን አልተቻለም።';
            $this->redirectToLeave();
        }

        $csrfToken = $this->leaveCsrfToken();
        $eligibleYears = Anual_rest_Model::eligibleYears();
        $availableDays = Anual_rest_Model::availableDays($anualRestData, $eligibleYears);
        $this->render('employee-leave', compact('employee', 'anualRestData', 'csrfToken', 'eligibleYears', 'availableDays'));
    }

    // HTTP route /employee-leave-take (registered in the router).
    public function showLeaveTakePage(array $params = []): void
    {
        [$organization, $branch] = $this->leaveScope();
        $uuid = $params['uuid'] ?? '';
        $model = new Anual_rest_Model($this->db);
        try {
            $employee = Uuid::isValid($uuid) ? $model->findEmployee($organization, $branch, $uuid) : false;
            if (!$employee) {
                $_SESSION['error'] = 'የሠራተኛው መረጃ አልተገኘም።';
                $this->redirectToTracking();
            }
            $this->renderLeaveUsageForm($model, $organization, $branch, $employee);
        } catch (PDOException $e) {
            error_log('Could not load balances for annual leave usage: ' . $e->getMessage());
            $_SESSION['error'] = 'የእረፍት መረጃውን መጫን አልተቻለም።';
            $this->redirectToTracking();
        }
    }

    // HTTP route /employee-leave-edit (registered in the router).
    public function showLeaveEditPage(array $params = []): void
    {
        [$organization, $branch] = $this->leaveScope();
        [$trackingFilter, $employeeFilter] = $this->trackingContext($_GET);
        $id = $params['uuid'] ?? '';
        $model = new Anual_rest_Model($this->db);
        try {
            $usage = Uuid::isValid($id) ? $model->findUsageForEdit($organization, $branch, $id) : false;
            $employee = $usage ? $model->findEmployee($organization, $branch, $usage['employee_uuid']) : false;
            if ($usage && $employee) {
                $this->renderLeaveUsageForm($model, $organization, $branch, $employee, $usage, $trackingFilter, $employeeFilter);
                return;
            }
            $_SESSION['error'] = 'ለማስተካከል የሚቻል የፈቃድ መዝገብ አልተገኘም።';
        } catch (PDOException $e) {
            error_log('Could not open annual leave usage for editing: ' . $e->getMessage());
            $_SESSION['error'] = 'የፈቃድ መረጃውን መጫን አልተቻለም።';
        }
        $this->redirectToTracking($trackingFilter, $employeeFilter);
    }

    // Build the shared take/edit form from available yearly entitlements and the existing usage, if any.
    private function renderLeaveUsageForm(
        Anual_rest_Model $model,
        string $organization,
        string $branch,
        array $employee,
        ?array $usage = null,
        string $trackingFilter = 'all',
        ?string $employeeFilter = null
    ): void {
        $records = $model->fetchForEmployee($organization, $branch, $employee['uuid']);
        $eligibleYears = Anual_rest_Model::eligibleYears();
        $yearCounts = array_count_values(array_column($records, 'budget_year'));
        $balances = [];
        foreach ($records as $record) {
            $year = (int) $record['budget_year'];
            $allocated = ($usage['balance_ids'][$year] ?? null) === $record['rest_table_id']
                ? (int) ($usage['allocations'][$year] ?? 0) : 0;
            $capacity = max(0, (int) $record['remaining_days'] + $allocated);
            $canIncrease = $yearCounts[$year] === 1 && in_array($year, $eligibleYears, true);
            $editableDays = $canIncrease ? $capacity : min($capacity, $allocated);
            if ($editableDays > 0) {
                $balances[] = $record + ['editable_days' => $editableDays, 'allocated_days' => $allocated];
            }
        }
        $draftKey = $usage['id'] ?? $employee['uuid'];
        $draft = $_SESSION['annual_leave_usage_draft'][$draftKey] ?? [];
        unset($_SESSION['annual_leave_usage_draft'][$draftKey]);
        $csrfToken = $this->leaveCsrfToken();
        $today = $this->leaveToday()->format('Y-m-d');
        $this->render('employee-leave-take', compact('employee', 'balances', 'today', 'csrfToken', 'draft',
            'usage', 'trackingFilter', 'employeeFilter'));
    }

    // HTTP route /employee-leave-take-store (registered in the router).
    public function storeLeaveUsage(): void
    {
        $this->saveLeaveUsage(false);
    }

    // HTTP route /employee-leave-edit-store (registered in the router).
    public function updateLeaveUsage(): void
    {
        $this->saveLeaveUsage(true);
    }

    // Read dates, allocations and exclusions, validate the request and pass it to recordUsage/editUsage.
    private function saveLeaveUsage(bool $editing): void
    {
        [$organization, $branch, $employee] = $this->leavePost();
        [$filter, $employeeFilter] = $editing ? $this->trackingContext($_POST) : ['all', $employee];
        $model = new Anual_rest_Model($this->db);
        $id = $editing ? ($_POST['usage_id'] ?? null) : Uuid::uuid4()->toString();
        $usage = null;
        if ($editing) {
            try {
                $usage = is_string($id) && Uuid::isValid($id) ? $model->findUsageForEdit($organization, $branch, $id) : false;
            } catch (PDOException $e) {
                error_log('Could not load annual leave usage for editing: ' . $e->getMessage());
                $_SESSION['error'] = 'የፈቃድ መረጃውን መጫን አልተቻለም።';
                $this->redirectToTracking($filter, $employeeFilter);
            }
            if (!$usage || $usage['employee_uuid'] !== $employee) {
                $_SESSION['error'] = 'ለማስተካከል የሚቻል የፈቃድ መዝገብ አልተገኘም።';
                $this->redirectToTracking($filter, $employeeFilter);
            }
        }

        $reject = function (array $draft, string $message) use ($employee, $editing, $id, $filter, $employeeFilter): void {
            $this->rejectLeaveUsage($employee, $draft, $message, $editing ? $id : null, $filter, $employeeFilter);
        };
        $today = $this->leaveToday();
        $currentYears = Anual_rest_Model::eligibleYears($today);
        $start = EthiopianDateHelper::parseGregorianDate($_POST['start_date'] ?? null);
        $return = EthiopianDateHelper::parseGregorianDate($_POST['return_date'] ?? null);
        $rawReturned = $_POST['returned_date'] ?? null;
        $returned = EthiopianDateHelper::parseGregorianDate($rawReturned);
        $daysByYear = $_POST['days'] ?? null;
        $allocations = [];
        $possibleYears = array_unique(array_merge($currentYears, array_keys($usage['allocations'] ?? [])));
        $validDays = is_array($daysByYear) && count($daysByYear) <= count($possibleYears);
        if ($validDays) {
            foreach ($daysByYear as $year => $input) {
                if ($input === '') {
                    continue;
                }
                $days = filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 30]]);
                if (!is_int($year) || $days === false) {
                    $validDays = false;
                    break;
                }
                if ($days > 0) {
                    $allocations[$year] = $days;
                }
            }
        }

        $startDate = $start?->format('Y-m-d');
        $returnDate = $return?->format('Y-m-d');
        $offDates = $_POST['excluded_dates'] ?? [];
        $selectedOffDates = [];
        $validOffDates = is_array($offDates);
        if ($validOffDates) {
            foreach ($offDates as $value) {
                if (EthiopianDateHelper::parseGregorianDate($value)) {
                    $selectedOffDates[$value] = true;
                } else {
                    $validOffDates = false;
                }
            }
        }

        $draft = [
            'start_date' => $startDate,
            'return_date' => $returnDate,
            'returned_date' => $returned?->format('Y-m-d'),
            'automatic_return' => ($_POST['automatic_return'] ?? '') === '1',
            'days' => $allocations,
            'excluded_dates' => array_keys($selectedOffDates),
        ];
        if (!$start || !$return || $return <= $start) {
            $reject($draft, 'የመመለሻ ቀን ከመውጫ ቀን በኋላ መሆን አለበት።');
        }
        if ($editing && $usage['returned_date'] !== null && (!$returned || $returned < $start || $returned > $today)) {
            $reject($draft, 'የተመለሰበት ቀን ከመውጫው ቀን እስከ ዛሬ ባለው ጊዜ ውስጥ መሆን አለበት።');
        }
        if ($editing && $usage['returned_date'] === null && $rawReturned !== null && $rawReturned !== '') {
            $reject($draft, 'የተመለሰበትን ቀን ለመጀመሪያ ጊዜ ከመከታተያው ገጽ ይመዝግቡ።');
        }
        if (!$validDays || !$allocations) {
            $reject($draft, 'ከየበጀት ዓመቱ የሚቀነሱትን ቀናት በትክክል ያስገቡ።');
        }
        if (!$validOffDates) {
            $reject($draft, 'የማይቆጠሩትን ቀናት ከቀን መምረጫው ይምረጡ።');
        }
        $excludedDates = EthiopianDateHelper::excludedWeekdays($start, $return, $draft['excluded_dates']);
        $workdays = EthiopianDateHelper::countWeekdays($start, $return) - count($excludedDates);
        $totalDays = array_sum($allocations);
        if ($totalDays > $workdays) {
            $reject($draft, "በተመረጠው ጊዜ {$workdays} የሥራ ቀናት አሉ። {$totalDays} ቀናት ለመቀነስ የመመለሻ ቀኑን ያራዝሙ ወይም የሚቀነሱትን ቀናት ይቀንሱ።");
        }

        $departureEligibleYears = Anual_rest_Model::eligibleYears($start);
        $eligibleYears = array_values(array_intersect($currentYears, $departureEligibleYears));
        try {
            $saved = $editing
                ? $model->editUsage($organization, $branch, $employee, $id, $startDate, $returnDate, $draft['returned_date'],
                    $today->format('Y-m-d'), $allocations, $eligibleYears, $departureEligibleYears, $excludedDates)
                : $model->recordUsage($organization, $branch, $employee, $id, $startDate, $returnDate,
                    $_SESSION['user']['id'], $allocations, $eligibleYears, $excludedDates);
            if (!$saved) {
                $_SESSION['error'] = $editing
                    ? 'ለማስተካከል የሚቻል የፈቃድ መዝገብ አልተገኘም።'
                    : 'የሠራተኛው መረጃ አልተገኘም።';
                $this->redirectToTracking($filter, $employeeFilter);
            }
        } catch (DomainException $e) {
            $message = match ($e->getMessage()) {
                'ineligible_year' => 'የተመረጠው የበጀት ዓመት የእረፍት ቀናት በመውጫው ቀን መጠቀም አይቻልም።',
                'balance_missing', 'insufficient_balance' => 'ከተመረጠው የበጀት ዓመት በቂ የእረፍት ቀናት አልቀሩም።',
                'duplicate_balance' => 'በተመሳሳይ በጀት ዓመት የተደጋገሙ መዝገቦችን ያጣሩ።',
                'overlapping_leave' => 'ለሠራተኛው በዚህ ቀን ክልል ሌላ እረፍት ተመዝግቧል።',
                'invalid_return_date' => 'የተመለሰበትን ቀን ከመውጫው ቀን እስከ ዛሬ ባለው ጊዜ ውስጥ ይምረጡ።',
                default => 'የእረፍት ቀኖቹንና ከየዓመቱ የሚቀነሰውን ብዛት ያረጋግጡ።',
            };
            $reject($draft, $message);
        } catch (PDOException $e) {
            error_log('Could not save annual leave usage: ' . $e->getMessage());
            $reject($draft, 'ፈቃዱን ማስቀመጥ አልተቻለም።');
        }

        $audit = [
            'employee_id' => $employee, 'start_date' => $startDate, 'return_date' => $returnDate, 'allocations' => $allocations,
            'excluded_dates' => $excludedDates,
        ];
        if ($editing) {
            $audit['returned_date'] = $draft['returned_date'];
        }
        AuditHelper::log($editing ? 'annual_leave_usage_updated' : 'annual_leave_taken', 'annual_leave_usage', $id, null, $audit);
        $_SESSION['success'] = $editing
            ? 'የፈቃድ መዝገቡ ተስተካክሏል። የቀሪ እረፍት ብዛቱም ተዘምኗል።'
            : 'የፈቃድ መውጫው ተመዝግቦ ቀናቱ ከቀሪ እረፍቱ ተቀንሰዋል።';
        $this->redirectToTracking($filter, $employeeFilter);
    }

    // HTTP route /employee-leave-tracking (registered in the router).
    public function showLeaveTracking(): void
    {
        $this->render('employee-leave-tracking', $this->trackingData());
    }

    // HTTP route /employee-leave-return (registered in the router).
    public function recordLeaveReturn(): void
    {
        [$organization, $branch] = $this->requireLeavePost();
        [$filter, $employee] = $this->trackingContext($_POST);
        $id = $_POST['usage_id'] ?? null;
        $returned = EthiopianDateHelper::parseGregorianDate($_POST['returned_date'] ?? null);
        $today = $this->leaveToday();
        if (!is_string($id) || !Uuid::isValid($id) || !$returned || $returned > $today) {
            $_SESSION['error'] = 'ትክክለኛ የተመለሰበትን ቀን ያስገቡ።';
            $this->redirectToTracking($filter, $employee);
        }

        $date = $returned->format('Y-m-d');
        try {
            $model = new Anual_rest_Model($this->db);
            if ($model->markReturned($organization, $branch, $id, $date, $_SESSION['user']['id'], $today->format('Y-m-d'))) {
                AuditHelper::log('annual_leave_returned', 'annual_leave_usage', $id, null, ['returned_date' => $date]);
                $_SESSION['success'] = 'ሠራተኛው የተመለሰበት ቀን ተመዝግቧል።';
            } else {
                $_SESSION['error'] = 'የፈቃድ መዝገቡ አልተገኘም።';
            }
        } catch (DomainException $e) {
            $_SESSION['error'] = match ($e->getMessage()) {
                'already_returned' => 'የሠራተኛው መመለሻ አስቀድሞ ተመዝግቧል።',
                'overlapping_leave' => 'የተመለሰበት ቀን ከሌላ የተመዘገበ እረፍት ጋር ይደራረባል።',
                default => 'የተመለሰበት ቀን ከመውጫው ቀን እስከ ዛሬ ባለው ጊዜ ውስጥ መሆን አለበት።',
            };
        } catch (PDOException $e) {
            error_log('Could not record annual leave return: ' . $e->getMessage());
            $_SESSION['error'] = 'የተመለሰበትን ቀን መመዝገብ አልተቻለም።';
        }
        $this->redirectToTracking($filter, $employee);
    }

    // HTTP route /employee-leave-change-status (registered in the router).
    public function changeLeaveUsageStatus(): void
    {
        [$organization, $branch] = $this->requireLeavePost();
        [$filter, $employee] = $this->trackingContext($_POST);
        $id = $_POST['usage_id'] ?? null;
        $action = $_POST['action'] ?? null;
        if (!is_string($id) || !Uuid::isValid($id) || !in_array($action, ['cancel', 'delete'], true)) {
            $_SESSION['error'] = 'ትክክለኛ የፈቃድ መዝገብና እርምጃ ይምረጡ።';
            $this->redirectToTracking($filter, $employee);
        }

        $cancelling = $action === 'cancel';
        try {
            $model = new Anual_rest_Model($this->db);
            if ($model->changeUsageStatus($organization, $branch, $id, $action, $_SESSION['user']['id'])) {
                AuditHelper::log($cancelling ? 'annual_leave_cancelled' : 'annual_leave_usage_deleted',
                    'annual_leave_usage', $id, null, ['status' => $cancelling ? 'cancelled' : 'deleted']);
                $_SESSION['success'] = $cancelling
                    ? 'ፈቃዱ ተሰርዟል። የተቀነሱት ቀናት ወደ ቀሪ እረፍቱ ተመልሰዋል።'
                    : 'የፈቃድ መዝገቡ ከዝርዝሩ ተወግዷል። የቀናት ቅናሹ ተሰርዟል።';
            } else {
                $_SESSION['error'] = 'መዝገቡ አልተገኘም ወይም እርምጃው አስቀድሞ ተፈጽሟል።';
            }
        } catch (PDOException $e) {
            error_log('Could not change annual leave usage status: ' . $e->getMessage());
            $_SESSION['error'] = 'የፈቃድ መዝገቡን መቀየር አልተቻለም።';
        }
        $this->redirectToTracking($filter, $employee);
    }

    // HTTP route /employee-leave-report (registered in the router).
    public function leaveReport(): void
    {
        $format = $_GET['format'] ?? 'print';
        $data = $this->trackingData();
        if ($data['loadError']) {
            echo 'የእረፍት ሪፖርቱን መጫን አልተቻለም።';
            return;
        }
        if (!in_array($format, ['print', 'pdf', 'docx'], true)) {
            http_response_code(400);
            echo 'የሪፖርት አይነቱ ትክክል አይደለም።';
            return;
        }

        $records = $data['records'];
        foreach ($records as &$record) {
            $record['start_date'] = $record['start_date_label'];
            $record['return_date'] = $record['return_date_label'];
            $record['returned_date'] = $record['returned_date_label'];
            if ($record['excluded_date_labels']) {
                $record['allocations'] .= ' · ያልተቆጠሩ ቀናት ' . implode('፣ ', $record['excluded_date_labels']);
            }
            if ($record['status'] === 'cancelled') {
                $record['allocations'] .= ' · ቀናቱ ተመልሰዋል';
                $record['status_label'] .= ' · ' . $record['cancelled_date_label'];
            }
        }
        unset($record);
        $title = 'የዓመት እረፍት መከታተያ';
        $branchName = $_SESSION['user']['branch_name'] ?? '';
        $label = self::TRACKING_FILTERS[$data['filter']];
        if ($data['employeeName'] !== '') {
            $label .= ' · ' . $data['employeeName'];
        }
        header('Cache-Control: private, no-store');
        try {
            if ($format === 'print') {
                echo AnnualLeaveReport::printable($records, $title, $branchName, $label);
                return;
            }
            AnnualLeaveReport::download($format, $records, $title, $branchName, $label);
        } catch (Throwable $e) {
            error_log('Could not export annual leave history: ' . $e->getMessage());
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: text/plain; charset=UTF-8');
            }
            echo 'የእረፍት ሪፖርቱን ማዘጋጀት አልተቻለም።';
        }
    }

    // HTTP route /employee-rest-store (registered in the router).
    public function anualRestRegstration(): void
    {
        $this->saveLeave(false);
    }

    // HTTP route /employee-rest-update (registered in the router).
    public function updateLeave(): void
    {
        $this->saveLeave(true);
    }

    // HTTP route /employee-rest-delete (registered in the router).
    public function deleteLeave(): void
    {
        [$organization, $branch, $employee] = $this->leavePost();
        $id = $this->postedLeaveId($employee);
        $model = new Anual_rest_Model($this->db);

        try {
            if ($model->delete($organization, $branch, $employee, $id)) {
                AuditHelper::log('annual_leave_deleted', 'anual_rest', $id, null, [
                    'employee_id' => $employee,
                    'is_deleted' => 1,
                ]);
                $_SESSION['success'] = 'የእረፍት መዝገቡ ተሰርዟል።';
            } else {
                $_SESSION['error'] = 'የእረፍት መዝገቡ አልተገኘም።';
            }
        } catch (DomainException $e) {
            $_SESSION['error'] = $e->getMessage() === 'balance_has_usage'
                ? 'ከዚህ መዝገብ ቀናት ተቀንሰዋል። መዝገቡን መሰረዝ አይቻልም።'
                : 'የእረፍት መዝገቡን መሰረዝ አልተቻለም።';
        } catch (PDOException $e) {
            error_log('Could not delete annual leave: ' . $e->getMessage());
            $_SESSION['error'] = 'የእረፍት መዝገቡን መሰረዝ አልተቻለም።';
        }

        $this->redirectToLeave($employee);
    }

    // Pass a new or corrected yearly entitlement to the model after validating the eligible fiscal years.
    private function saveLeave(bool $editing): void
    {
        [$organization, $branch, $employee] = $this->leavePost();
        $id = $editing ? $this->postedLeaveId($employee) : Uuid::uuid4()->toString();
        $year = filter_var($_POST['budget_year'] ?? null, FILTER_VALIDATE_INT);
        $days = filter_var($_POST['leave_days'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 30],
        ]);
        $eligibleYears = Anual_rest_Model::eligibleYears();
        if (!in_array($year, $eligibleYears, true)) {
            $_SESSION['error'] = 'ከተፈቀዱት የበጀት ዓመታት አንዱን ይምረጡ፦ ' . implode('፣ ', $eligibleYears) . '።';
            $this->redirectToLeave($employee);
        }
        if ($days === false) {
            $_SESSION['error'] = 'የእረፍት ቀናትን ከ1 እስከ 30 ያስገቡ።';
            $this->redirectToLeave($employee);
        }

        $registeredBy = $_SESSION['user']['id'];
        $model = new Anual_rest_Model($this->db);

        try {
            $saved = $model->save($organization, $branch, $employee, $id, $year, $days, $editing ? null : $registeredBy, $eligibleYears);
            if ($saved) {
                $values = [
                    'budget_year' => $year,
                    'leave_days' => $days,
                    'employee_id' => $employee,
                ];
                if (!$editing) {
                    $values['registered_by'] = $registeredBy;
                }
                AuditHelper::log($editing ? 'annual_leave_updated' : 'anual_rest_registration', 'anual_rest', $id, null, $values);
                $_SESSION['success'] = $editing ? 'የእረፍት መዝገቡ ተሻሽሏል።' : 'የዓመት እረፍቱ ተመዝግቧል።';
            } else {
                $_SESSION['error'] = $editing
                    ? 'መዝገቡ አልተገኘም ወይም ለማስተካከል ከተፈቀደው ጊዜ ውጭ ነው።'
                    : 'መዝገቡ አልተገኘም።';
            }
        } catch (DomainException $e) {
            $_SESSION['error'] = match ($e->getMessage()) {
                'balance_has_usage' => 'ከመዝገቡ ቀናት ተቀንሰዋል። የበጀት ዓመቱን መቀየር አይቻልም።',
                'balance_below_used_days' => 'የተመዘገበው ብዛት ከተቀነሱት ቀናት ማነስ የለበትም።',
                default => "ለዚህ ሠራተኛ በ{$year} በጀት ዓመት የእረፍት መዝገብ አስቀድሞ ተመዝግቧል።",
            };
        } catch (PDOException $e) {
            error_log('Could not save annual leave: ' . $e->getMessage());
            $_SESSION['error'] = 'የእረፍት መዝገቡን ማስቀመጥ አልተቻለም።';
        }

        $this->redirectToLeave($employee);
    }

    // Prepare leave usage history and return reminder filters for the list and exported report.
    private function trackingData(): array
    {
        [$organization, $branch] = $this->leaveScope();
        $filter = $this->trackingFilter($_GET['filter'] ?? null);
        $employeeFilter = $_GET['employee'] ?? '';
        $employeeName = '';
        $todayDate = $this->leaveToday();
        $today = $todayDate->format('Y-m-d');
        $csrfToken = $this->leaveCsrfToken();
        $filters = self::TRACKING_FILTERS;
        $counts = array_fill_keys(array_keys($filters), 0);
        $records = [];
        $loadError = !is_string($employeeFilter) || ($employeeFilter !== '' && !Uuid::isValid($employeeFilter));
        if ($loadError) {
            http_response_code(400);
            $employeeFilter = '';
        } else {
            try {
                $model = new Anual_rest_Model($this->db);
                $history = $model->fetchUsageHistory($organization, $branch, $employeeFilter !== '' ? $employeeFilter : null);
                if ($employeeFilter !== '') {
                    $employeeName = $history[0]['employee_name'] ?? '';
                }
                foreach ($history as $usage) {
                    $scheduledReturn = EthiopianDateHelper::parseGregorianDate($usage['return_date']);
                    $cancelled = $usage['cancelled_at'] !== null;
                    $hasReturned = !empty($usage['returned_date']);
                    $started = $usage['start_date'] <= $today;
                    $daysUntilReturn = (int) $todayDate->diff($scheduledReturn)->format('%r%a');
                    $status = match (true) {
                        $cancelled => 'cancelled',
                        $hasReturned => 'returned',
                        !$started => 'scheduled',
                        $daysUntilReturn < 0 => 'overdue',
                        $daysUntilReturn === 0 => 'due_today',
                        default => 'on_leave',
                    };
                    $matchingFilters = ['all'];
                    if ($cancelled) {
                        $matchingFilters[] = 'cancelled';
                    } elseif ($hasReturned) {
                        $matchingFilters[] = 'returned';
                    } elseif ($started) {
                        $matchingFilters[] = 'active';
                        if ($daysUntilReturn === 1) {
                            $matchingFilters[] = 'tomorrow';
                        }
                        if ($daysUntilReturn >= 1 && $daysUntilReturn <= 3) {
                            $matchingFilters[] = 'three_days';
                        }
                        if ($daysUntilReturn >= 1 && $daysUntilReturn <= 7) {
                            $matchingFilters[] = 'week';
                        }
                    }
                    foreach ($matchingFilters as $key) {
                        $counts[$key]++;
                    }
                    if (!in_array($filter, $matchingFilters, true)) {
                        continue;
                    }

                    $breakdown = [];
                    foreach ($usage['allocations'] as $year => $days) {
                        $breakdown[] = "{$year} ዓ.ም. - {$days} ቀን";
                    }
                    $usage['usage_id'] = $usage['id'];
                    $usage['days_used'] = $usage['days'];
                    $usage['allocations'] = implode('፣ ', $breakdown);
                    $usage['status'] = $status;
                    $usage['status_label'] = match ($status) {
                        'cancelled' => 'ፈቃዱ ተሰርዟል',
                        'returned' => 'ተመልሰዋል',
                        'scheduled' => 'የታቀደ',
                        'overdue' => 'የመመለሻ ቀን አልፏል',
                        'due_today' => 'ዛሬ ይመለሳሉ',
                        default => 'በእረፍት ላይ',
                    };
                    $usage['days_until_return'] = $daysUntilReturn;
                    $usage['start_date_label'] = $this->ethiopianDateLabel($usage['start_date']);
                    $usage['return_date_label'] = $this->ethiopianDateLabel($usage['return_date']);
                    $usage['returned_date_label'] = $this->ethiopianDateLabel($usage['returned_date']);
                    if ($cancelled) {
                        $usage['cancelled_date_label'] = $this->ethiopianDateLabel(substr($usage['cancelled_at'], 0, 10));
                    }
                    $usage['excluded_date_labels'] = array_map([$this, 'ethiopianDateLabel'], $usage['excluded_dates']);
                    $records[] = $usage;
                }
            } catch (PDOException $e) {
                error_log('Could not load annual leave history: ' . $e->getMessage());
                $loadError = true;
                http_response_code(500);
            }
        }

        return compact('records', 'counts', 'filter', 'filters', 'employeeFilter', 'employeeName', 'csrfToken', 'today', 'loadError');
    }

    private function leaveToday(): DateTimeImmutable
    {
        return new DateTimeImmutable('today', new DateTimeZone(EthiopianDateHelper::TIME_ZONE));
    }

    private function ethiopianDateLabel(?string $value): string
    {
        $date = EthiopianDateHelper::parseGregorianDate($value);
        if (!$date) {
            return '—';
        }
        $converted = EthiopianDateHelper::toEthCalendar($date->format('j'), $date->format('n'), $date->format('Y'));
        return EthiopianDateHelper::getMonthName($converted['month']) . ' ' . $converted['day'] . '፣ ' . $converted['year'];
    }

    private function trackingFilter(mixed $filter): string
    {
        return is_string($filter) && isset(self::TRACKING_FILTERS[$filter]) ? $filter : 'all';
    }

    private function trackingContext(array $input): array
    {
        $filter = $this->trackingFilter($input['filter'] ?? null);
        $employee = $input['employee'] ?? null;
        return [$filter, is_string($employee) && Uuid::isValid($employee) ? $employee : null];
    }

    private function leaveCsrfToken(): string
    {
        return $_SESSION['annual_leave_csrf'] ??= bin2hex(random_bytes(32));
    }

    private function leaveScope(): array
    {
        AuthHelper::checkRole(['hr_director', 'hr_officer']);
        $organization = $_SESSION['user']['organization_id'] ?? '';
        $branch = $_SESSION['user']['branch_id'] ?? '';
        if ($organization === '' || $branch === '') {
            $_SESSION['error'] = 'ይህን ገጽ ለመክፈት የቅርንጫፍ ምደባ ያስፈልጋል።';
            header('Location: ' . rtrim($_ENV['BASE_URL'], '/') . '/dashboard');
            exit;
        }
        return [$organization, $branch];
    }

    // Require an authorized POST and a valid CSRF token before changing annual leave.
    private function requireLeavePost(): array
    {
        [$organization, $branch] = $this->leaveScope();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            http_response_code(405);
            exit;
        }

        $token = $_POST['csrf_token'] ?? null;
        if (!is_string($token) || !isset($_SESSION['annual_leave_csrf'])
            || !hash_equals($_SESSION['annual_leave_csrf'], $token)) {
            http_response_code(403);
            exit('ገጹን አድሰው እንደገና ይሞክሩ።');
        }

        return [$organization, $branch];
    }

    private function leavePost(): array
    {
        [$organization, $branch] = $this->requireLeavePost();

        $employee = $_POST['employee_uuid'] ?? null;
        if (!is_string($employee) || !Uuid::isValid($employee)) {
            $_SESSION['error'] = 'ትክክለኛ ሠራተኛ ይምረጡ።';
            $this->redirectToLeave();
        }
        return [$organization, $branch, $employee];
    }

    private function postedLeaveId(string $employee): string
    {
        $id = $_POST['rest_table_id'] ?? null;
        if (!is_string($id) || !Uuid::isValid($id)) {
            $_SESSION['error'] = 'የእረፍት መዝገቡ አልተገኘም።';
            $this->redirectToLeave($employee);
        }
        return $id;
    }

    private function redirectToLeave(?string $employee = null): void
    {
        $path = $employee === null ? '/employee-leave-list' : '/employee-leave/' . rawurlencode($employee);
        header('Location: ' . rtrim($_ENV['BASE_URL'], '/') . $path, true, 303);
        exit;
    }

    private function rejectLeaveUsage(string $employee, array $draft, string $message, ?string $usageId, string $filter, ?string $employeeFilter): void
    {
        $key = $usageId ?? $employee;
        $_SESSION['annual_leave_usage_draft'] = [$key => $draft];
        $_SESSION['error'] = $message;
        $path = $usageId === null ? '/employee-leave-take/' : '/employee-leave-edit/';
        $query = $usageId === null ? '' : $this->trackingQuery($filter, $employeeFilter);
        header('Location: ' . rtrim($_ENV['BASE_URL'], '/') . $path . rawurlencode($key) . $query, true, 303);
        exit;
    }

    private function redirectToTracking(string $filter = 'all', ?string $employee = null): void
    {
        $url = rtrim($_ENV['BASE_URL'], '/') . '/employee-leave-tracking';
        header('Location: ' . $url . $this->trackingQuery($filter, $employee), true, 303);
        exit;
    }

    private function trackingQuery(string $filter, ?string $employee): string
    {
        $query = http_build_query(array_filter(['filter' => $filter === 'all' ? null : $filter, 'employee' => $employee]));
        return $query === '' ? '' : '?' . $query;
    }
}
