<?php
// Annual leave database logic used by EmployeeOnleaveController. Stores yearly entitlement, allocates usage across eligible years and updates employee return/status.

namespace App\Models;

use App\Helpers\EthiopianDateHelper;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;

class Anual_rest_Model
{
    private const EMPLOYEE_SCOPE = 'uuid = :employee AND organization_id = :organization
        AND branch_id = :branch AND is_deleted <> 2';
    private const ACTIVE_RECORD = 'rest_table_id = :id AND employee_id = :employee AND is_deleted = 0';
    private const ACTIVE_ALLOCATIONS = 'FROM annual_leave_allocations a
        LEFT JOIN annual_leave_usage_dispositions d ON d.usage_id = a.usage_id
        WHERE a.balance_id = r.rest_table_id AND d.usage_id IS NULL';
    private const ALLOCATED_DAYS = 'COALESCE((SELECT SUM(a.days) ' . self::ACTIVE_ALLOCATIONS . '), 0)';
    private const HAS_USAGE_HISTORY = 'EXISTS (SELECT 1 FROM annual_leave_allocations a WHERE a.balance_id = r.rest_table_id)';

    public function __construct(private PDO $db)
    {
    }

    public function findEmployee(string $organization, string $branch, string $employee): array|false
    {
        $stmt = $this->db->prepare('SELECT uuid, employee_id, first_name, father_name, g_father_name
            FROM employees_table WHERE ' . self::EMPLOYEE_SCOPE);
        $stmt->execute(compact('employee', 'organization', 'branch'));
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    // Read the branch's yearly entitlements for the grouped employee list.
    public function fetchForBranch(string $organization, string $branch): array
    {
        $stmt = $this->db->prepare("SELECT e.uuid AS employee_uuid, e.employee_id AS employee_code,
                   CONCAT_WS(' ', e.first_name, e.father_name, e.g_father_name) AS employee_name,
                   COUNT(DISTINCT r.budget_year) AS year_count, MAX(r.registered_date) AS latest_registered_date
            FROM employees_table e
            INNER JOIN anual_rest r ON r.employee_id = e.uuid
            WHERE e.organization_id = :organization AND e.branch_id = :branch
              AND e.is_deleted <> 2 AND r.is_deleted = 0
            GROUP BY e.uuid, e.employee_id, e.first_name, e.father_name, e.g_father_name
            ORDER BY latest_registered_date DESC, e.uuid");
        $stmt->execute(compact('organization', 'branch'));
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Read one employee's yearly entitlement and used/remaining balance.
    public function fetchForEmployee(string $organization, string $branch, string $employee, bool $includeArchived = false): array
    {
        return $this->fetchForEmployees($organization, $branch, [$employee], $includeArchived)[strtolower($employee)] ?? [];
    }

    // Fetch identical entitlement and remaining balances for a batch of authorized employees.
    public function fetchForEmployees(string $organization, string $branch, array $employees, bool $includeArchived = false): array
    {
        $employeeTable = $includeArchived ? 'employee_records' : 'employees_table';
        $result = [];
        foreach (array_chunk(array_unique($employees), 400) as $ids) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->db->prepare("SELECT e.uuid AS employee_uuid, r.rest_table_id, r.budget_year, r.restaamout, r.registered_date, r.registered_by,
                   TRIM(CONCAT_WS(' ', u.first_name, u.father_name, u.grand_father_name)) AS registered_by_name,
                   " . self::ALLOCATED_DAYS . " AS used_days, " . self::HAS_USAGE_HISTORY . " AS has_usage_history
            FROM anual_rest r
            INNER JOIN {$employeeTable} e ON e.uuid = r.employee_id
            LEFT JOIN users u ON u.id = r.registered_by
            WHERE e.uuid IN ({$marks}) AND e.organization_id = ? AND e.branch_id = ?
              AND e.is_deleted <> 2 AND r.is_deleted = 0
            ORDER BY e.uuid, r.budget_year DESC, r.registered_date DESC, r.rest_table_id DESC");
            $stmt->execute([...$ids, $organization, $branch]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $uuid = strtolower($row['employee_uuid']);
                unset($row['employee_uuid']);
                $row['used_days'] = (int) $row['used_days'];
                $row['remaining_days'] = (int) $row['restaamout'] - $row['used_days'];
                $row['has_usage_history'] = (bool) $row['has_usage_history'];
                $result[$uuid][] = $row;
            }
        }
        return $result;
    }

    // Return the current Ethiopian fiscal year and its two predecessors using the shared fiscal-year helper.
    public static function eligibleYears(?DateTimeImmutable $date = null): array
    {
        $date ??= new DateTimeImmutable('today', new DateTimeZone(EthiopianDateHelper::TIME_ZONE));
        $currentYear = EthiopianDateHelper::toEthCalendar($date->format('j'), $date->format('n'), $date->format('Y'))['year'];
        return range($currentYear, $currentYear - 2);
    }

    // Total remaining entitlement only for the eligible fiscal years.
    public static function availableDays(array $records, array $eligibleYears): int
    {
        $yearCounts = array_count_values(array_column($records, 'budget_year'));
        $available = 0;
        foreach ($records as $record) {
            $year = (int) $record['budget_year'];
            if ($yearCounts[$year] === 1 && in_array($year, $eligibleYears, true)) {
                $available += max(0, (int) $record['remaining_days']);
            }
        }
        return $available;
    }

    public function availableDaysForEmployee(
        string $organization, string $branch, string $employee, ?DateTimeImmutable $date = null
    ): int {
        return self::availableDays($this->fetchForEmployee($organization, $branch, $employee), self::eligibleYears($date));
    }

    // Return recorded leave usage and disposition history, optionally including archived employees.
    public function fetchUsageHistory(string $organization, string $branch, ?string $employee = null, bool $includeArchived = false): array
    {
        return $this->fetchUsages($organization, $branch, $employee, null, $includeArchived);
    }

    public function findUsageForEdit(string $organization, string $branch, string $id): array|false
    {
        return $this->fetchUsages($organization, $branch, null, $id)[0] ?? false;
    }

    private function fetchUsages(
        string $organization, string $branch, ?string $employee, ?string $editableId, bool $includeArchived = false
    ): array
    {
        $employeeTable = $includeArchived ? 'employee_records' : 'employees_table';
        $canReturn = $includeArchived ? '0' : 'e.is_deleted <> 2';
        $from = "FROM annual_leave_usages l INNER JOIN {$employeeTable} e ON e.uuid = l.employee_id
            LEFT JOIN annual_leave_usage_dispositions disposition ON disposition.usage_id = l.id";
        $scope = 'WHERE e.organization_id = :organization AND e.branch_id = :branch AND disposition.deleted_at IS NULL';
        $params = compact('organization', 'branch');
        if ($employee !== null) {
            $scope .= ' AND l.employee_id = :employee';
            $params['employee'] = $employee;
        }
        if ($editableId !== null) {
            $scope .= ' AND l.id = :editableId AND e.is_deleted <> 2 AND disposition.usage_id IS NULL';
            $params['editableId'] = $editableId;
        }

        $query = "SELECT l.id, e.uuid AS employee_uuid, e.employee_id AS employee_code, {$canReturn} AS employee_can_return,
                   CONCAT_WS(' ', e.first_name, e.father_name, e.g_father_name) AS employee_name,
                   l.start_date, l.return_date, l.returned_date, l.registered_date, l.registered_by, l.returned_by,
                   disposition.cancelled_at, disposition.cancelled_by,
                   TRIM(CONCAT_WS(' ', u.first_name, u.father_name, u.grand_father_name)) AS registered_by_name,
                   TRIM(CONCAT_WS(' ', v.first_name, v.father_name, v.grand_father_name)) AS returned_by_name,
                   TRIM(CONCAT_WS(' ', c.first_name, c.father_name, c.grand_father_name)) AS cancelled_by_name,
                   r.budget_year AS allocated_year, a.days AS allocated_days, a.balance_id AS allocated_balance_id
            {$from}
            LEFT JOIN annual_leave_allocations a ON a.usage_id = l.id
            LEFT JOIN anual_rest r ON r.rest_table_id = a.balance_id
            LEFT JOIN users u ON u.id = l.registered_by
            LEFT JOIN users v ON v.id = l.returned_by
            LEFT JOIN users c ON c.id = disposition.cancelled_by
            {$scope}
            ORDER BY l.start_date DESC, l.registered_date DESC, l.id, r.budget_year DESC";
        $stmt = $this->db->prepare($query);
        $stmt->execute($params);

        $history = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $year = $row['allocated_year'];
            $days = (int) $row['allocated_days'];
            $balanceId = $row['allocated_balance_id'];
            unset($row['allocated_year'], $row['allocated_days'], $row['allocated_balance_id']);
            $id = $row['id'];
            $history[$id] ??= $row + ['days' => 0, 'allocations' => [], 'excluded_dates' => []];
            if ($editableId !== null) {
                $history[$id]['balance_ids'] ??= [];
            }
            if ($year !== null) {
                $history[$id]['allocations'][(int) $year] = $days;
                $history[$id]['days'] += $days;
                if ($editableId !== null) {
                    $history[$id]['balance_ids'][(int) $year] = $balanceId;
                }
            }
        }

        if ($history) {
            $excluded = $this->db->prepare("SELECT d.usage_id, d.off_date
                {$from}
                INNER JOIN annual_leave_excluded_dates d ON d.usage_id = l.id
                {$scope}
                ORDER BY d.usage_id, d.off_date");
            $excluded->execute($params);
            while ($date = $excluded->fetch(PDO::FETCH_ASSOC)) {
                if (isset($history[$date['usage_id']])) {
                    $history[$date['usage_id']]['excluded_dates'][] = $date['off_date'];
                }
            }
        }

        return array_values($history);
    }

    // Lock the employee, validate period and allocations, create the usage and record its year-by-year deductions.
    public function recordUsage(
        string $organization,
        string $branch,
        string $employee,
        string $id,
        string $startDate,
        string $returnDate,
        string $registeredBy,
        array $allocations,
        array $eligibleYears,
        array $excludedDates = []
    ): bool {
        $excludedDates = $this->validateUsagePeriod($startDate, $returnDate, $allocations, $excludedDates);
        foreach (array_keys($allocations) as $year) {
            if (!in_array($year, $eligibleYears, true)) {
                throw new DomainException('ineligible_year');
            }
        }

        return $this->withEmployeeLock($organization, $branch, $employee, function () use ($employee, $id, $startDate, $returnDate, $registeredBy, $allocations, $excludedDates): bool {
            if ($this->hasUsageOverlap($employee, $startDate, $returnDate, $id)) {
                throw new DomainException('overlapping_leave');
            }

            $charges = $this->resolveCharges($employee, $allocations);
            $usage = $this->db->prepare('INSERT INTO annual_leave_usages
                (id, employee_id, start_date, return_date, registered_by)
                VALUES (:id, :employee, :startDate, :returnDate, :registeredBy)');
            $usage->execute(compact('id', 'employee', 'startDate', 'returnDate', 'registeredBy'));
            $this->writeUsageCharges($id, $charges, $excludedDates);
            $this->db->prepare("UPDATE employees_table SET status = 'On Leave'
                WHERE uuid = :employee AND status IN ('Active', 'On Leave Pending')")->execute(compact('employee'));
            return true;
        });
    }

    // Reconcile the original charges with corrected allocations in a transaction so balances stay consistent.
    public function editUsage(
        string $organization,
        string $branch,
        string $employee,
        string $id,
        string $startDate,
        string $returnDate,
        ?string $returnedDate,
        string $today,
        array $allocations,
        array $eligibleYears,
        array $departureEligibleYears,
        array $excludedDates = []
    ): bool {
        $excludedDates = $this->validateUsagePeriod($startDate, $returnDate, $allocations, $excludedDates);

        return $this->withEmployeeLock($organization, $branch, $employee, function () use (
            $employee, $id, $startDate, $returnDate, $returnedDate, $today, $allocations, $eligibleYears, $departureEligibleYears, $excludedDates
        ): bool {
            $usage = $this->findActiveUsagePeriod($employee, $id);
            if (!$usage) {
                return false;
            }

            if (($usage['returned_date'] === null) !== ($returnedDate === null)
                || ($returnedDate !== null && (!EthiopianDateHelper::parseGregorianDate($returnedDate)
                    || $returnedDate < $startDate || $returnedDate > $today))) {
                throw new DomainException('invalid_return_date');
            }
            $endDate = $returnedDate ?? $returnDate;
            if ($endDate > $startDate && $this->hasUsageOverlap($employee, $startDate, $endDate, $id)) {
                throw new DomainException('overlapping_leave');
            }

            $previousCharges = $this->fetchBalanceCharges($employee, $id);
            foreach ($allocations as $year => $days) {
                if (in_array($year, $eligibleYears, true)) {
                    continue;
                }
                $previousDays = $previousCharges[$year]['days'] ?? 0;
                if ($days > $previousDays || ($startDate !== $usage['start_date'] && !in_array($year, $departureEligibleYears, true))) {
                    throw new DomainException('ineligible_year');
                }
            }
            $charges = $this->resolveCharges($employee, $allocations, $previousCharges);

            $update = $this->db->prepare('UPDATE annual_leave_usages SET start_date = :startDate,
                return_date = :returnDate, returned_date = :returnedDate WHERE id = :id AND employee_id = :employee');
            $update->execute(compact('startDate', 'returnDate', 'returnedDate', 'id', 'employee'));
            $this->db->prepare('DELETE FROM annual_leave_allocations WHERE usage_id = :id')->execute(compact('id'));
            $this->db->prepare('DELETE FROM annual_leave_excluded_dates WHERE usage_id = :id')->execute(compact('id'));
            $this->writeUsageCharges($id, $charges, $excludedDates);
            return true;
        });
    }

    // Check start/return dates, deducted days and selected off-days before saving.
    private function validateUsagePeriod(string $startDate, string $returnDate, array $allocations, array $excludedDates): array
    {
        $start = EthiopianDateHelper::parseGregorianDate($startDate);
        $return = EthiopianDateHelper::parseGregorianDate($returnDate);
        if (!$start || !$return || $return <= $start) {
            throw new DomainException('invalid_dates');
        }
        if (!$allocations) {
            throw new DomainException('invalid_allocation');
        }
        foreach ($allocations as $days) {
            if (!is_int($days) || $days < 1) {
                throw new DomainException('invalid_allocation');
            }
        }
        $excludedDates = EthiopianDateHelper::excludedWeekdays($start, $return, $excludedDates);
        $chargeableDays = EthiopianDateHelper::countWeekdays($start, $return) - count($excludedDates);
        if (array_sum($allocations) > $chargeableDays) {
            throw new DomainException('invalid_allocation');
        }
        return $excludedDates;
    }

    private function fetchBalanceCharges(string $employee, string $id): array
    {
        $stmt = $this->db->prepare('SELECT r.budget_year, a.balance_id, a.days
            FROM annual_leave_allocations a INNER JOIN anual_rest r ON r.rest_table_id = a.balance_id
            WHERE a.usage_id = :id AND r.employee_id = :employee');
        $stmt->execute(compact('id', 'employee'));
        $charges = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $year = (int) $row['budget_year'];
            if (isset($charges[$year])) {
                throw new DomainException('duplicate_balance');
            }
            $charges[$year] = ['balance_id' => $row['balance_id'], 'days' => (int) $row['days']];
        }
        return $charges;
    }

    // Resolve each fiscal-year allocation against available balances, accounting for existing charges when editing.
    private function resolveCharges(string $employee, array $allocations, array $previousCharges = []): array
    {
        $balance = $this->db->prepare('SELECT r.rest_table_id, r.restaamout, ' . self::ALLOCATED_DAYS . ' AS used_days
            FROM anual_rest r WHERE r.employee_id = :employee AND r.budget_year = :year AND r.is_deleted = 0');
        $charges = [];
        foreach ($allocations as $year => $days) {
            $balance->execute(compact('employee', 'year'));
            $matches = $balance->fetchAll(PDO::FETCH_ASSOC);
            if (isset($previousCharges[$year])) {
                $previousId = $previousCharges[$year]['balance_id'];
                $matches = array_values(array_filter($matches, static fn (array $row): bool => $row['rest_table_id'] === $previousId));
            }
            if (!$matches) {
                throw new DomainException('balance_missing');
            }
            if (count($matches) > 1) {
                throw new DomainException('duplicate_balance');
            }
            $record = $matches[0];
            $available = (int) $record['restaamout'] - (int) $record['used_days'] + ($previousCharges[$year]['days'] ?? 0);
            if ($days > $available) {
                throw new DomainException('insufficient_balance');
            }
            $charges[$record['rest_table_id']] = $days;
        }
        return $charges;
    }

    // Persist yearly usage allocations and selected excluded dates for the usage record.
    private function writeUsageCharges(string $id, array $charges, array $excludedDates): void
    {
        $allocation = $this->db->prepare('INSERT INTO annual_leave_allocations (usage_id, balance_id, days)
            VALUES (:id, :balanceId, :days)');
        foreach ($charges as $balanceId => $days) {
            $allocation->execute(compact('id', 'balanceId', 'days'));
        }

        if ($excludedDates) {
            $excluded = $this->db->prepare('INSERT INTO annual_leave_excluded_dates (usage_id, off_date)
                VALUES (:id, :offDate)');
            foreach ($excludedDates as $offDate) {
                $excluded->execute(compact('id', 'offDate'));
            }
        }
    }

    // Record the actual return and release the employee from annual leave when appropriate.
    public function markReturned(
        string $organization,
        string $branch,
        string $id,
        string $returnedDate,
        string $returnedBy,
        string $today
    ): bool {
        if (!EthiopianDateHelper::parseGregorianDate($returnedDate) || $returnedDate > $today) {
            throw new DomainException('invalid_return_date');
        }

        $employee = $this->findUsageEmployee($organization, $branch, $id);
        if ($employee === false) {
            return false;
        }

        return $this->withEmployeeLock($organization, $branch, $employee, function () use ($employee, $id, $returnedDate, $returnedBy): bool {
            $usage = $this->findActiveUsagePeriod($employee, $id);
            if (!$usage) {
                return false;
            }
            if ($usage['returned_date'] !== null) {
                throw new DomainException('already_returned');
            }
            if ($returnedDate < $usage['start_date']) {
                throw new DomainException('invalid_return_date');
            }
            if ($returnedDate > $usage['return_date'] && $this->hasUsageOverlap($employee, $usage['return_date'], $returnedDate, $id)) {
                throw new DomainException('overlapping_leave');
            }

            $update = $this->db->prepare('UPDATE annual_leave_usages SET returned_date = :returnedDate, returned_by = :returnedBy
                WHERE id = :id AND employee_id = :employee AND returned_date IS NULL');
            $update->execute(compact('id', 'employee', 'returnedDate', 'returnedBy'));
            if ($update->rowCount() !== 1) {
                return false;
            }
            $this->releaseEmployeeFromAnnualLeave($employee);
            return true;
        });
    }

    // Cancel or delete a leave usage and adjust its disposition/balance according to the requested action.
    public function changeUsageStatus(string $organization, string $branch, string $id, string $action, string $userId): bool
    {
        if (!in_array($action, ['cancel', 'delete'], true)) {
            return false;
        }

        $employee = $this->findUsageEmployee($organization, $branch, $id);
        if ($employee === false) {
            return false;
        }

        return $this->withEmployeeLock($organization, $branch, $employee, function () use ($employee, $id, $action, $userId): bool {
            $find = $this->db->prepare('SELECT l.returned_date, d.usage_id, d.deleted_at
                FROM annual_leave_usages l
                LEFT JOIN annual_leave_usage_dispositions d ON d.usage_id = l.id
                WHERE l.id = :id AND l.employee_id = :employee');
            $find->execute(compact('id', 'employee'));
            $usage = $find->fetch(PDO::FETCH_ASSOC);
            $find->closeCursor();
            if (!$usage || $usage['deleted_at'] !== null) {
                return false;
            }

            if ($usage['usage_id'] !== null) {
                if ($action === 'cancel') {
                    return false;
                }
                $stmt = $this->db->prepare('UPDATE annual_leave_usage_dispositions
                    SET deleted_at = CURRENT_TIMESTAMP, deleted_by = :userId
                    WHERE usage_id = :id AND deleted_at IS NULL');
            } elseif ($action === 'cancel') {
                $stmt = $this->db->prepare('INSERT INTO annual_leave_usage_dispositions
                    (usage_id, cancelled_at, cancelled_by) VALUES (:id, CURRENT_TIMESTAMP, :userId)');
            } else {
                $stmt = $this->db->prepare('INSERT INTO annual_leave_usage_dispositions
                    (usage_id, deleted_at, deleted_by) VALUES (:id, CURRENT_TIMESTAMP, :userId)');
            }

            $stmt->execute(compact('id', 'userId'));
            if ($stmt->rowCount() !== 1) {
                return false;
            }
            if ($usage['usage_id'] === null && $usage['returned_date'] === null) {
                $this->releaseEmployeeFromAnnualLeave($employee);
            }
            return true;
        });
    }

    // Restore employee status to Active when there is no remaining active annual leave usage.
    private function releaseEmployeeFromAnnualLeave(string $employee): void
    {
        $stmt = $this->db->prepare("UPDATE employees_table e SET status = 'Active'
            WHERE e.uuid = :employee AND e.status = 'On Leave' AND NOT EXISTS (
                SELECT 1 FROM annual_leave_usages l
                LEFT JOIN annual_leave_usage_dispositions d ON d.usage_id = l.id
                WHERE l.employee_id = e.uuid AND l.returned_date IS NULL AND d.usage_id IS NULL
            )");
        $stmt->execute(compact('employee'));
    }

    private function findUsageEmployee(string $organization, string $branch, string $id): string|false
    {
        $stmt = $this->db->prepare('SELECT l.employee_id FROM annual_leave_usages l
            INNER JOIN employees_table e ON e.uuid = l.employee_id
            WHERE l.id = :id AND e.organization_id = :organization AND e.branch_id = :branch');
        $stmt->execute(compact('id', 'organization', 'branch'));
        $employee = $stmt->fetchColumn();
        $stmt->closeCursor();
        return $employee;
    }

    private function findActiveUsagePeriod(string $employee, string $id): array|false
    {
        $stmt = $this->db->prepare('SELECT l.start_date, l.return_date, l.returned_date
            FROM annual_leave_usages l
            LEFT JOIN annual_leave_usage_dispositions d ON d.usage_id = l.id
            WHERE l.id = :id AND l.employee_id = :employee AND d.usage_id IS NULL');
        $stmt->execute(compact('id', 'employee'));
        $usage = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $usage;
    }

    // Check for another active usage with a conflicting date range.
    private function hasUsageOverlap(string $employee, string $startDate, string $returnDate, string $id): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM annual_leave_usages l
            LEFT JOIN annual_leave_usage_dispositions d ON d.usage_id = l.id
            WHERE l.employee_id = :employee AND l.id <> :id AND d.usage_id IS NULL
              AND l.start_date < :returnDate AND COALESCE(l.returned_date, l.return_date) > :startDate
              AND COALESCE(l.returned_date, l.return_date) > l.start_date
            LIMIT 1');
        $stmt->execute(compact('employee', 'startDate', 'returnDate', 'id'));
        return $stmt->fetchColumn() !== false;
    }

    // Create or update yearly entitlement; enforce the allowed years and employee/year uniqueness.
    public function save(
        string $organization,
        string $branch,
        string $employee,
        string $id,
        int $year,
        int $days,
        ?string $registeredBy,
        array $eligibleYears
    ): bool {
        return $this->withEmployeeLock($organization, $branch, $employee, function () use ($employee, $id, $year, $days, $registeredBy, $eligibleYears): bool {
            $stmt = $this->db->prepare('SELECT 1 FROM anual_rest
                WHERE employee_id = :employee AND budget_year = :year AND is_deleted = 0
                  AND rest_table_id <> :id LIMIT 1');
            $stmt->execute(compact('employee', 'year', 'id'));
            if ($stmt->fetchColumn() !== false) {
                throw new DomainException('Annual leave is already registered for this employee and budget year.');
            }

            if ($registeredBy === null) {
                return $this->update($employee, $id, $year, $days, min($eligibleYears), max($eligibleYears));
            }
            $stmt = $this->db->prepare('INSERT INTO anual_rest
                    (rest_table_id, budget_year, restaamout, employee_id, registered_by)
                VALUES (:id, :year, :days, :employee, :registeredBy)');
            return $stmt->execute(compact('id', 'year', 'days', 'employee', 'registeredBy'));
        });
    }

    private function update(string $employee, string $id, int $year, int $days, int $earliestYear, int $latestYear): bool
    {
        $editableRecord = self::ACTIVE_RECORD . ' AND budget_year BETWEEN :earliestYear AND :latestYear';
        $params = compact('employee', 'id', 'earliestYear', 'latestYear');
        $current = $this->db->prepare('SELECT budget_year, ' . self::ALLOCATED_DAYS . ' AS used_days,
            ' . self::HAS_USAGE_HISTORY . ' AS has_usage_history FROM anual_rest r WHERE ' . $editableRecord);
        $current->execute($params);
        $record = $current->fetch(PDO::FETCH_ASSOC);
        $current->closeCursor();
        if (!$record) {
            return false;
        }
        $usedDays = (int) $record['used_days'];
        if ($record['has_usage_history'] && $year !== (int) $record['budget_year']) {
            throw new DomainException('balance_has_usage');
        }
        if ($days < $usedDays) {
            throw new DomainException('balance_below_used_days');
        }

        $update = $this->db->prepare('UPDATE anual_rest SET budget_year = :year, restaamout = :days WHERE ' . $editableRecord);
        return $update->execute($params + compact('year', 'days'));
    }

    public function delete(string $organization, string $branch, string $employee, string $id): bool
    {
        return $this->withEmployeeLock($organization, $branch, $employee, function () use ($employee, $id): bool {
            $allocated = $this->db->prepare('SELECT 1 FROM anual_rest r WHERE ' . self::ACTIVE_RECORD . '
                AND EXISTS (SELECT 1 ' . self::ACTIVE_ALLOCATIONS . ')');
            $allocated->execute(compact('employee', 'id'));
            if ($allocated->fetchColumn() !== false) {
                throw new DomainException('balance_has_usage');
            }

            $stmt = $this->db->prepare('UPDATE anual_rest SET is_deleted = 1 WHERE ' . self::ACTIVE_RECORD);
            $stmt->execute(compact('employee', 'id'));
            return $stmt->rowCount() === 1;
        });
    }

    // Serialize leave changes for one employee and commit or roll back the operation.
    private function withEmployeeLock(string $organization, string $branch, string $employee, callable $write): bool
    {
        $this->db->beginTransaction();
        try {
            // Lock a row that exists even before the employee has any leave records.
            $stmt = $this->db->prepare('SELECT uuid FROM employees_table WHERE ' . self::EMPLOYEE_SCOPE . ' FOR UPDATE');
            $stmt->execute(compact('employee', 'organization', 'branch'));
            $lockedEmployee = $stmt->fetchColumn();
            $stmt->closeCursor();
            if ($lockedEmployee === false) {
                return false;
            }

            $saved = $write();
            $this->db->commit();
            return $saved;
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
        }
    }
}
