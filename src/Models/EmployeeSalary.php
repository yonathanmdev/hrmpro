<?php
// Assignment-specific salary and step ledger. EmployeeBenefitsController writes adjustments and reads history; profile, separation and print workflows reuse breakdown().

namespace App\Models;

use App\Helpers\EthiopianDateHelper;
use App\Helpers\EmployeeSeparationPeriods;
use App\Helpers\EmployeeBenefitsLetter;
use DomainException;
use PDO;
use Ramsey\Uuid\Uuid;
use Throwable;

// Shared salary calculation for benefits, employee profiles, separation and experience/warranty letters.
// The schema is maintained in database/migrate-employee-benefits.php.
final class EmployeeSalary
{
    public const ELIGIBLE_EMPLOYEE = "e.is_deleted IN (0, 3) AND e.status NOT IN ('inactive', 'Onboarding')";
    // Add or change benefit reason labels here; the form, history and letter use this list.
    public const REASONS = [
        'education' => 'በትምህርት ማሻሻል',
        'career' => 'በሙያ ዕድገት',
        'performance' => 'በሥራ አፈጻጸም',
        'award' => 'በሽልማት',
        'penalty' => 'በቅጣት',
        'other' => 'በሌላ ምክንያት',
    ];
    public const DIRECTIONS = ['increase' => 'ሊጨመር', 'decrease' => 'ሊቀነስ'];
    private const MAX_CENTS = 999_999_999_999_999;
    private const MAX_STEP = 65_535;

    private ?bool $ready = null;
    private ?bool $corrections = null;

    public function __construct(private PDO $db)
    {
    }

    // Check the benefit schema so callers can also handle older database installations.
    public function isReady(): bool
    {
        return $this->ready ??= (int) $this->db->query("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('employee_salary_assignments', 'employee_salary_adjustments')")
            ->fetchColumn() === 2;
    }

    public function supportsCorrections(): bool
    {
        return $this->corrections ??= (bool) $this->db->query("SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employee_salary_adjustments' AND COLUMN_NAME = 'voided_at'")->fetchColumn();
    }

    // A new position assignment starts at step zero with its own base salary.
    // Reversing a position change restores the previous assignment ID and its adjustment history.
    public function changeAssignment(string $employee, ?string $restoreAssignment = null): void
    {
        if ($this->isReady()) {
            $assignment = $restoreAssignment ?? Uuid::uuid4()->toString();
            $stmt = $this->db->prepare('INSERT INTO employee_salary_assignments (employee_uuid, assignment_id) VALUES (?, ?)
                ON DUPLICATE KEY UPDATE assignment_id = VALUES(assignment_id)');
            $stmt->execute([$employee, $assignment]);
        }
    }

    // Join the employee to job_property for the position's base salary, within the caller's branch.
    public function findEmployee(string $organization, string $branch, string $employee, bool $lockSalary = false): array|false
    {
        $stmt = $this->db->prepare("SELECT e.uuid, e.organization_id, e.branch_id, e.job_property_id,
            TRIM(CONCAT_WS(' ', e.first_name, e.father_name, e.g_father_name)) AS employee_name, e.employee_id,
            e.date_of_employed, j.job_name, j.dereja, j.salary
            FROM employees_table e INNER JOIN job_property j ON j.id = e.job_property_id
                AND j.organization_id = e.organization_id AND j.branch_id = e.branch_id
            WHERE e.uuid = ? AND e.organization_id = ? AND e.branch_id = ? AND " . self::ELIGIBLE_EMPLOYEE
            . ($lockSalary ? ' LOCK IN SHARE MODE' : ''));
        $stmt->execute([$employee, $organization, $branch]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    // Single source of current salary: base salary + signed adjustments and cumulative steps.
    // Include only changes effective on or before the requested date (today by default).
    public function breakdown(array $employee, ?string $asOf = null): array
    {
        return $this->breakdowns([$employee], $asOf)[$employee['uuid']];
    }

    // Batch version used by the dossier export. Profile, letter and export totals
    // follow the same assignment/date calculation without one query per employee.
    public function breakdowns(array $employees, ?string $asOf = null): array
    {
        if (!$employees) {
            return [];
        }
        $assignments = $totals = [];
        if ($this->isReady()) {
            $date = $asOf ?? EmployeeSeparationPeriods::today()->format('Y-m-d');
            foreach (array_chunk(array_unique(array_column($employees, 'uuid')), 400) as $ids) {
                $marks = implode(',', array_fill(0, count($ids), '?'));
                $current = $this->db->prepare("SELECT employee_uuid, assignment_id FROM employee_salary_assignments WHERE employee_uuid IN ({$marks})");
                $current->execute($ids);
                $assignments += array_change_key_case($current->fetchAll(PDO::FETCH_KEY_PAIR), CASE_LOWER);
                $sql = "SELECT employee_uuid, assignment_id, organization_id, branch_id, position_id,
                    COALESCE(SUM(amount_change), 0) AS net, COALESCE(SUM(step_change), 0) AS step
                    FROM employee_salary_adjustments WHERE employee_uuid IN ({$marks}) AND effective_date <= ?";
                if ($this->supportsCorrections()) {
                    $sql .= ' AND voided_at IS NULL';
                }
                $sql .= ' GROUP BY employee_uuid, assignment_id, organization_id, branch_id, position_id';
                $stmt = $this->db->prepare($sql);
                $stmt->execute([...$ids, $date]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $key = strtolower(implode('|', [$row['employee_uuid'], $row['assignment_id'], $row['organization_id'], $row['branch_id'], $row['position_id']]));
                    $totals[$key] = [self::cents($row['net']), (int) $row['step']];
                }
            }
        }
        $result = [];
        foreach ($employees as $employee) {
            $base = $employee['salary'] ?? null;
            $uuid = $employee['uuid'];
            $assignment = ($assignments[strtolower($uuid)] ?? '') ?: $uuid;
            $key = strtolower(implode('|', [$uuid, $assignment, $employee['organization_id'] ?? '', $employee['branch_id'] ?? '', $employee['job_property_id'] ?? '']));
            [$net, $step] = $totals[$key] ?? [0, 0];
            $result[$uuid] = [
                'salary_base' => $base,
                'salary_adjustment' => self::decimal($net),
                'salary_step' => $step,
                'salary' => $base === null ? null : self::decimal(self::cents($base) + $net),
                'salary_assignment_id' => $assignment,
            ];
        }
        return $result;
    }

    // Read salary data preserved in a separation archive, including older records without benefits.
    public static function fromSnapshot(array $details): array
    {
        return [
            'salary_base' => $details['salary_base'] ?? $details['salary'] ?? null,
            'salary_adjustment' => $details['salary_adjustment'] ?? '0.00',
            'salary_step' => (int) ($details['salary_step'] ?? 0),
            'salary' => $details['salary'] ?? null,
        ];
    }

    // Register a benefit and recalculate the assignment's timeline as one database transaction.
    public function record(string $organization, string $branch, string $employee, string $actor, array $data): bool
    {
        if (!$this->isReady() || !$this->supportsCorrections()) {
            throw new DomainException('schema_unavailable');
        }
        if (!Uuid::isValid($data['id']) || !Uuid::isValid($data['assignment'])) {
            throw new DomainException('invalid_fields');
        }
        [$amount, $steps] = $this->adjustmentValues($data);
        $effective = $this->effectiveDate($data['effective_date'] ?? EmployeeSeparationPeriods::today()->format('Y-m-d'));

        $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare('SELECT uuid FROM employees_table WHERE uuid = ? AND organization_id = ? AND branch_id = ? FOR UPDATE');
            $lock->execute([$employee, $organization, $branch]);
            $locked = $lock->fetchColumn();
            $lock->closeCursor();
            $target = $locked ? $this->findEmployee($organization, $branch, $employee, true) : false;
            if (!$target || $target['salary'] === null) {
                throw new DomainException('employee_unavailable');
            }
            $salary = $this->breakdown($target);
            if ($salary['salary_assignment_id'] !== $data['assignment'] || $target['job_property_id'] !== $data['position']) {
                throw new DomainException('assignment_changed');
            }

            // The form's unique request ID makes retrying the same submission safe.
            $existing = $this->db->prepare('SELECT reason_type, reason, amount_change, step_change, effective_date
                FROM employee_salary_adjustments WHERE id = ? AND employee_uuid = ?
                AND organization_id = ? AND branch_id = ? AND assignment_id = ? AND registered_by = ?');
            $existing->execute([$data['id'], $employee, $organization, $branch, $data['assignment'], $actor]);
            $registered = $existing->fetch(PDO::FETCH_ASSOC);
            if ($registered) {
                if ($registered['reason_type'] !== $data['type'] || $registered['reason'] !== $data['reason']
                    || self::cents($registered['amount_change']) !== $amount || (int) $registered['step_change'] !== $steps
                    || $registered['effective_date'] !== $effective) {
                    throw new DomainException('request_changed');
                }
                $this->db->commit();
                return false;
            }

            if ($effective < $target['date_of_employed']) {
                throw new DomainException('effective_date_outside_assignment');
            }
            $stmt = $this->db->prepare('INSERT INTO employee_salary_adjustments (
                id, employee_uuid, assignment_id, organization_id, branch_id, position_id, employee_name, employee_code,
                position_name, position_grade, reason_type, reason, amount_change, step_change, base_salary, total_salary,
                step_after, effective_date, registered_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([
                $data['id'], $employee, $data['assignment'], $organization, $branch, $target['job_property_id'],
                $target['employee_name'], $target['employee_id'], $target['job_name'], $target['dereja'],
                $data['type'], $data['reason'], self::decimal($amount), $steps, $target['salary'], $target['salary'],
                0, $effective, $actor,
            ]);
            $rows = $this->assignmentRows($organization, $branch, $employee, $data['position'], $data['assignment'], true);
            $daily = $this->recalculate($rows);
            $this->validateCurrentBalances($target, $daily);
            $this->db->commit();
            return true;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    // Retrieve adjustment and institution names for the history, correction form and letter.
    public function findAdjustment(string $organization, string $branch, string $id): array|false
    {
        $stmt = $this->db->prepare('SELECT a.*, b.name AS branch_name, o.name AS organization_name
            FROM employee_salary_adjustments a
            LEFT JOIN branches b ON b.id = a.branch_id AND b.organization_id = a.organization_id
            LEFT JOIN organizations o ON o.id = a.organization_id
            WHERE a.organization_id = ? AND a.branch_id = ? AND a.id = ?');
        $stmt->execute([$organization, $branch, $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function saveLetter(string $organization, string $branch, string $id, string $actor, int $revision, int $version, array $content): void
    {
        $content = EmployeeBenefitsLetter::validate($content);
        $record = $this->findAdjustment($organization, $branch, $id);
        if (!$record || !array_key_exists('letter_version', $record)) {
            throw new DomainException('schema_unavailable');
        }
        // Retain just the manually changed wording. Generated defaults follow the salary record.
        $custom = array_diff_assoc($content, EmployeeBenefitsLetter::defaults($record));
        $stmt = $this->db->prepare('UPDATE employee_salary_adjustments SET letter_content = ?, letter_version = letter_version + 1,
            letter_updated_at = CURRENT_TIMESTAMP(6), letter_updated_by = ?
            WHERE organization_id = ? AND branch_id = ? AND id = ? AND revision = ? AND letter_version = ?');
        $stmt->execute([json_encode($custom, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $actor, $organization, $branch, $id, $revision, $version]);
        if ($stmt->rowCount() !== 1) {
            throw new DomainException('request_changed');
        }
    }

    // Amend a recorded adjustment or void it when data is null, retaining its audit information.
    public function correct(string $organization, string $branch, string $id, string $actor, int $revision, string $note, ?array $data): array
    {
        if (!$this->supportsCorrections()) {
            throw new DomainException('schema_unavailable');
        }
        if ($note === '' || mb_strlen($note, 'UTF-8') > 500) {
            throw new DomainException('correction_note_required');
        }
        $lookup = $this->findAdjustment($organization, $branch, $id);
        if (!$lookup) {
            throw new DomainException('adjustment_unavailable');
        }
        $employee = $lookup['employee_uuid'];
        $assignment = [$organization, $branch, $employee, $lookup['position_id'], $lookup['assignment_id']];

        $this->db->beginTransaction();
        try {
            // Match the employee-first lock in registration and position changes.
            $lock = $this->db->prepare('SELECT uuid FROM employees_table WHERE uuid = ? FOR UPDATE');
            $lock->execute([$employee]);
            $lock->closeCursor();
            $rows = $this->assignmentRows(...[...$assignment, true]);
            $old = array_column($rows, null, 'id')[$id] ?? null;
            if (!$old || $old['voided_at'] !== null || (int) $old['revision'] !== $revision) {
                throw new DomainException('request_changed');
            }

            if ($data === null) {
                $stmt = $this->db->prepare('UPDATE employee_salary_adjustments SET voided_at = CURRENT_TIMESTAMP(6),
                    updated_at = CURRENT_TIMESTAMP(6), updated_by = ?, correction_reason = ?, revision = revision + 1 WHERE id = ?');
                $stmt->execute([$actor, $note, $id]);
            } else {
                [$amount, $steps] = $this->adjustmentValues($data);
                $effective = $this->effectiveDate($data['effective_date'] ?? $old['effective_date']);
                if ($effective !== $old['effective_date']) {
                    $this->validateAssignmentDate($old, $effective);
                }
                $stmt = $this->db->prepare('UPDATE employee_salary_adjustments
                    SET reason_type = ?, reason = ?, amount_change = ?, step_change = ?, effective_date = ?, updated_at = CURRENT_TIMESTAMP(6),
                    updated_by = ?, correction_reason = ?, revision = revision + 1 WHERE id = ?');
                $stmt->execute([$data['type'], $data['reason'], self::decimal($amount), $steps, $effective, $actor, $note, $id]);
            }

            $rows = $this->assignmentRows(...[...$assignment, true]);
            $dailyBalances = $this->recalculate($rows);
            $live = $this->findEmployee($organization, $branch, $employee, true);
            if ($live && $live['salary'] !== null) {
                $salary = $this->breakdown($live);
                if ($salary['salary_assignment_id'] === $old['assignment_id'] && $live['job_property_id'] === $old['position_id']) {
                    $this->validateCurrentBalances($live, $dailyBalances);
                }
            }
            $this->updateSeparationSalaries($old, $dailyBalances);
            $updated = $this->findAdjustment($organization, $branch, $id);
            $this->db->commit();
            return [$old, $updated];
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    // Preserve a consistent chronological order even when multiple adjustments share a date.
    public function assignmentRows(string $organization, string $branch, string $employee, string $position, string $assignment, bool $lock = false): array
    {
        if (!$this->isReady()) {
            return [];
        }
        $stmt = $this->db->prepare('SELECT * FROM employee_salary_adjustments WHERE organization_id = ? AND branch_id = ?
            AND employee_uuid = ? AND position_id = ? AND assignment_id = ?
            ORDER BY effective_date, registered_at, id' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$organization, $branch, $employee, $position, $assignment]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Send only the date and numeric changes needed by public/js/employee-benefits.js.
    public function previewTimeline(array $rows): array
    {
        return array_values(array_map(static fn (array $row): array => array_intersect_key($row, array_flip([
            'id', 'effective_date', 'registered_at', 'amount_change', 'step_change',
        ])), array_filter($rows, static fn (array $row): bool => empty($row['voided_at']))));
    }

    // The Ethiopian calendar sends a Gregorian date for storage and chronological comparisons.
    private function effectiveDate(mixed $value): string
    {
        $date = EthiopianDateHelper::parseGregorianDate($value);
        if (!$date) {
            throw new DomainException('invalid_effective_date');
        }
        return $date->format('Y-m-d');
    }

    // Keep corrected effective dates within the employee's recorded assignment period.
    private function validateAssignmentDate(array $record, string $effective): void
    {
        $live = $this->findEmployee($record['organization_id'], $record['branch_id'], $record['employee_uuid'], true);
        if ($live && $live['job_property_id'] === $record['position_id']
            && $this->breakdown($live)['salary_assignment_id'] === $record['assignment_id']) {
            if ($effective < $live['date_of_employed']) {
                throw new DomainException('effective_date_outside_assignment');
            }
            return;
        }
        $stmt = $this->db->prepare("SELECT assignment_start_date, effective_date, form_details FROM employee_separations
            WHERE employee_uuid = ? AND organization_id = ? AND branch_id = ? AND old_position_id = ?
              AND status IN ('approved', 'completed')");
        $stmt->execute([$record['employee_uuid'], $record['organization_id'], $record['branch_id'], $record['position_id']]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $period) {
            $details = json_decode($period['form_details'], true);
            if (($details['salary_assignment_id'] ?? null) === $record['assignment_id']
                && ($effective < $period['assignment_start_date'] || $effective > $period['effective_date'])) {
                throw new DomainException('effective_date_outside_assignment');
            }
        }
    }

    // Validate both present salary and future scheduled balances against the current position's base salary.
    private function validateCurrentBalances(array $employee, array $daily): void
    {
        $base = self::cents($employee['salary']);
        $today = EmployeeSeparationPeriods::today()->format('Y-m-d');
        $current = [0, 0];
        foreach ($daily as $date => [$amount, $steps]) {
            if ($date <= $today) {
                $current = [$amount, $steps];
            } else {
                $this->assertBalances($base + $amount, $steps);
            }
        }
        $this->assertBalances($base + $current[0], $current[1]);
    }

    // Rebuild cumulative totals and steps after an insertion, correction or void operation.
    private function recalculate(array $rows): array
    {
        $update = $this->db->prepare('UPDATE employee_salary_adjustments SET step_after = ?, total_salary = ? WHERE id = ?');
        $amount = $steps = 0;
        $daily = [];
        foreach ($rows as $row) {
            if ($row['voided_at'] === null) {
                $amount += self::cents($row['amount_change']);
                $steps += (int) $row['step_change'];
            }
            $total = self::cents($row['base_salary']) + $amount;
            if ($row['voided_at'] === null) {
                $this->assertBalances($total, $steps);
            }
            $daily[$row['effective_date']] = [$amount, $steps];
            $update->execute([$steps, self::decimal($total), $row['id']]);
        }
        return $daily;
    }

    // Refresh archived salary snapshots affected by a historical correction.
    private function updateSeparationSalaries(array $adjustment, array $daily): void
    {
        $stmt = $this->db->prepare("SELECT id, effective_date, form_details FROM employee_separations
            WHERE employee_uuid = ? AND organization_id = ? AND branch_id = ? AND old_position_id = ?
              AND status IN ('approved', 'completed') FOR UPDATE");
        $stmt->execute([$adjustment['employee_uuid'], $adjustment['organization_id'], $adjustment['branch_id'], $adjustment['position_id']]);
        $update = $this->db->prepare('UPDATE employee_separations SET form_details = ? WHERE id = ?');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $details = json_decode($row['form_details'], true);
            if (($details['salary_assignment_id'] ?? null) !== $adjustment['assignment_id'] || !isset($details['salary_base'])) {
                continue;
            }
            $amount = $steps = 0;
            foreach ($daily as $date => $balance) {
                if ($date > $row['effective_date']) {
                    break;
                }
                [$amount, $steps] = $balance;
            }
            $total = self::cents($details['salary_base']) + $amount;
            $this->assertBalances($total, $steps);
            $details['salary'] = self::decimal($total);
            $details['salary_adjustment'] = self::decimal($amount);
            $details['salary_step'] = $steps;
            $update->execute([json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $row['id']]);
        }
    }

    // Validate user inputs and apply the selected direction to both money and steps.
    private function adjustmentValues(array $data): array
    {
        $direction = $data['direction'] ?? ($data['type'] === 'penalty' ? 'decrease' : 'increase');
        if (!isset(self::REASONS[$data['type']], self::DIRECTIONS[$direction])
            || !preg_match('/\A[0-9]{1,13}(?:\.[0-9]{1,2})?\z/', $data['amount'])
            || !preg_match('/\A[0-9]{1,5}\z/', $data['steps'])
            || $data['reason'] === '' || mb_strlen($data['reason'], 'UTF-8') > 500) {
            throw new DomainException('invalid_fields');
        }
        $amount = self::cents($data['amount']);
        $steps = (int) $data['steps'];
        if (($amount === 0 && $steps === 0) || $steps > self::MAX_STEP) {
            throw new DomainException('invalid_fields');
        }
        $sign = $direction === 'decrease' ? -1 : 1;
        return [$amount * $sign, $steps * $sign];
    }

    // Salary and cumulative steps must stay within their valid database ranges.
    private function assertBalances(int $total, int $step): void
    {
        if ($total < 0 || $total > self::MAX_CENTS || $step < 0 || $step > self::MAX_STEP) {
            throw new DomainException('invalid_result');
        }
    }

    // A branch-wide search shows one row per employee; individual history shows each adjustment.
    public function history(string $organization, string $branch, ?string $employee, string $search, int $page): array
    {
        $conditions = 'a.organization_id = ? AND a.branch_id = ?';
        $params = [$organization, $branch];
        if ($employee !== null) {
            $conditions .= ' AND a.employee_uuid = ?';
            $params[] = $employee;
        }
        if ($search !== '') {
            $conditions .= " AND CONCAT_WS(' ', a.employee_name, a.employee_code, a.position_name, a.reason) LIKE ? ESCAPE '!'";
            $params[] = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        }
        $amount = $employee === null ? 'COUNT(DISTINCT a.employee_uuid)' : 'COUNT(*)';
        $count = $this->db->prepare("SELECT {$amount} FROM employee_salary_adjustments a WHERE {$conditions}");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $perPage = 20;
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);
        $offset = ($page - 1) * $perPage;
        if ($employee === null) {
            $sql = "SELECT * FROM (
                SELECT a.*, COUNT(*) OVER (PARTITION BY a.employee_uuid) AS adjustment_count,
                    ROW_NUMBER() OVER (PARTITION BY a.employee_uuid ORDER BY a.registered_at DESC, a.id DESC) AS person_row
                FROM employee_salary_adjustments a WHERE {$conditions}
            ) person WHERE person_row = 1";
        } else {
            $sql = "SELECT a.*, TRIM(CONCAT_WS(' ', u.first_name, u.father_name)) AS registered_by_name
                FROM employee_salary_adjustments a LEFT JOIN users u ON u.id = a.registered_by WHERE {$conditions}";
        }
        $stmt = $this->db->prepare("{$sql} ORDER BY registered_at DESC, id DESC LIMIT {$perPage} OFFSET {$offset}");
        $stmt->execute($params);
        return ['rows' => $stmt->fetchAll(PDO::FETCH_ASSOC)] + compact('total', 'page', 'lastPage');
    }

    // Calculate money in integer cents and convert back to a decimal string for storage.
    private static function cents(mixed $value): int
    {
        return (int) round((float) $value * 100);
    }

    private static function decimal(int $cents): string
    {
        return ($cents < 0 ? '-' : '') . intdiv(abs($cents), 100) . '.' . sprintf('%02d', abs($cents) % 100);
    }
}
