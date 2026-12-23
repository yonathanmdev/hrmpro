<?php

namespace App\Models;

use PDO;
use Throwable;

/**
 * Read-only employee export. The selected employee identities are resolved in the
 * authenticated organization/branch before any of their history is collected.
 */
final class EmployeeDossier
{
    public const STATES = [
        'all' => 'ሁሉም (ከማህደር ጋር)',
        'active' => 'በአገልግሎት ላይ',
        'archived' => 'የለቀቁ / የጡረታ ማህደር',
        'onboarding' => 'ማጽደቅ የሚጠብቁ',
        'deleted' => 'የተሰረዙ',
    ];

    public const SECTIONS = [
        'employees' => 'የሠራተኛ ሙሉ መረጃ',
        'positions' => 'የሥራ መደብ መረጃ',
        'guarantors' => 'የዋስ መረጃ',
        'experiences' => 'የሥራ ልምድ',
        'leave_balances' => 'የዓመት እረፍት ምዝገባ',
        'leave_usage' => 'የፈቃድ ታሪክ',
        'leave_allocations' => 'የፈቃድ ቅናሽ በበጀት ዓመት',
        'leave_exclusions' => 'የማይቆጠሩ ቀናት',
        'leave_dispositions' => 'የፈቃድ ስረዛ ታሪክ',
        'scholarships' => 'የትምህርት እድል',
        'warranties' => 'ዋስትና',
        'debts' => 'እዳ / እገዳ',
        'plans' => 'BSC እቅድ',
        'evaluations' => 'አፈጻጸም',
        'salary_assignments' => 'የደመወዝ ምደባ',
        'benefits' => 'የጥቅማ ጥቅም ታሪክ',
        'separations' => 'መልቀቂያና መደብ ሽግግር',
        'documents' => 'የተያያዙ ሰነዶች',
        'audit' => 'የለውጥ ታሪክ',
        'files' => 'የማህደር ፋይሎች',
        'letters' => 'ደብዳቤዎች',
    ];

    public function __construct(private PDO $db)
    {
    }

    public function directorates(string $organization, string $branch): array
    {
        // Include old directorates which can still be referenced by archived employees.
        return $this->query(
            'SELECT id, director_name, is_deleted FROM directors
             WHERE organization_id = ? AND branch_id = ? ORDER BY director_name, id',
            [$organization, $branch]
        );
    }

    public function listing(string $organization, string $branch, array $filters, int $page): array
    {
        [$from, $args] = $this->selection($organization, $branch, $filters);
        $total = (int) $this->query('SELECT COUNT(*) AS total ' . $from, $args)[0]['total'];
        $lastPage = max(1, (int) ceil($total / 25));
        $page = min(max(1, $page), $lastPage);
        $offset = ($page - 1) * 25;
        $rows = $this->query('SELECT e.uuid, e.employee_id, e.first_name, e.father_name, e.g_father_name,
            e.status, e.is_deleted, COALESCE(s.old_position_name, j.job_name) AS job_name,
            d.director_name, a.separation_id, s.reason AS separation_reason ' . $from .
            " ORDER BY e.first_name, e.father_name, e.g_father_name, e.uuid LIMIT 25 OFFSET {$offset}", $args);
        return compact('rows', 'total', 'page', 'lastPage');
    }

    private function selection(string $organization, string $branch, array $filters): array
    {
        $sql = "FROM employee_records e
            LEFT JOIN employee_separation_archive a ON a.uuid = e.uuid
                AND a.organization_id = e.organization_id AND a.branch_id = e.branch_id
            LEFT JOIN employee_separations s ON s.id = a.separation_id AND s.employee_uuid = e.uuid
                AND s.organization_id = e.organization_id AND s.branch_id = e.branch_id
            LEFT JOIN job_property j ON j.id = e.job_property_id
                AND j.organization_id = e.organization_id AND j.branch_id = e.branch_id
            LEFT JOIN directors d ON d.id = j.director_id
                AND d.organization_id = e.organization_id AND d.branch_id = e.branch_id
            LEFT JOIN organizations o ON o.id = e.organization_id
            LEFT JOIN branches b ON b.id = e.branch_id AND b.organization_id = e.organization_id
            WHERE e.organization_id = ? AND e.branch_id = ?
              AND (a.uuid IS NULL OR (s.status = 'approved' AND s.movement = 'external'))";
        $args = [$organization, $branch];
        $sql .= match ($filters['state'] ?? 'all') {
            'active' => " AND a.uuid IS NULL AND e.is_deleted IN (0, 3) AND e.status NOT IN ('Onboarding', 'inactive')",
            'archived' => ' AND a.uuid IS NOT NULL',
            'onboarding' => " AND a.uuid IS NULL AND e.status = 'Onboarding'",
            'deleted' => ' AND a.uuid IS NULL AND e.is_deleted IN (1, 2)',
            default => '',
        };
        if (!empty($filters['director'])) {
            $sql .= ' AND j.director_id = ?';
            $args[] = $filters['director'];
        }
        if (!empty($filters['employee'])) {
            $sql .= ' AND e.uuid = ?';
            $args[] = $filters['employee'];
        }
        if (!empty($filters['q'])) {
            $sql .= " AND CONCAT_WS(' ', e.first_name, e.father_name, e.g_father_name,
                      e.full_name_normalized, e.employee_id, j.job_name, d.director_name) LIKE ? ESCAPE '!'";
            $args[] = '%' . strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        }
        return [$sql, $args];
    }

    /**
     * Capture every available related record, including voided/cancelled records.
     * A consistent read prevents a position change halfway through the export.
     */
    public function snapshot(string $organization, string $branch, array $filters): array
    {
        [$from, $args] = $this->selection($organization, $branch, $filters);
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->exec('START TRANSACTION READ ONLY');
        try {
            $hireDate = EmployeeSeparation::originalHireDateSql();
            $employees = $this->query("SELECT e.*, {$hireDate} AS original_hire_date,
                o.name AS organization_name, b.name AS branch_name, d.director_name,
                COALESCE(s.old_position_name, j.job_name) AS job_name,
                COALESCE(s.old_position_code, j.job_identifier_no) AS job_identifier_no,
                COALESCE(s.old_position_grade, j.dereja) AS dereja, j.salary,
                a.separation_id, a.archived_at, s.effective_date AS separation_date,
                s.reason AS separation_reason, s.form_details AS archive_details " . $from .
                ' ORDER BY e.first_name, e.father_name, e.g_father_name, e.uuid', $args);
            $salary = new EmployeeSalary($this->db);
            $leave = new Anual_rest_Model($this->db);
            $salaryTotals = $salary->breakdowns(array_filter($employees, static fn (array $row): bool => empty($row['separation_id'])));
            $employeeBalances = $leave->fetchForEmployees($organization, $branch, array_column($employees, 'uuid'), true);
            $balanceDetails = [];
            $eligibleYears = Anual_rest_Model::eligibleYears();
            foreach ($employees as &$employee) {
                $archiveDetails = json_decode($employee['archive_details'] ?? '', true) ?: [];
                $breakdown = !empty($employee['separation_id'])
                    ? EmployeeSalary::fromSnapshot($archiveDetails)
                    : $salaryTotals[$employee['uuid']];
                $employee = array_replace($employee, $breakdown);
                $balances = $employeeBalances[strtolower($employee['uuid'])] ?? [];
                foreach ($balances as $balance) {
                    $balanceDetails[$balance['rest_table_id']] = [
                        'used_days' => $balance['used_days'], 'remaining_days' => $balance['remaining_days'],
                        'eligible_year' => in_array((int) $balance['budget_year'], $eligibleYears, true),
                    ];
                }
                $employee['available_annual_leave_days'] = !empty($employee['separation_id'])
                    ? ($archiveDetails['unused_leave_days'] ?? null)
                    : Anual_rest_Model::availableDays($balances, $eligibleYears);
                unset($employee['archive_details']);
            }
            unset($employee);

            $sections = array_fill_keys(array_keys(self::SECTIONS), []);
            $sections['employees'] = $employees;
            $sections['positions'] = $this->query('SELECT e.uuid AS dossier_employee, j.*, d.director_name ' .
                $from . ' AND j.id IS NOT NULL', $args);
            $ids = array_column($employees, 'uuid');
            // Every history query is keyed by an already-authorized employee UUID.
            $tables = [
                'guarantors' => ['employees_guarantors', 'employee_id'],
                'experiences' => ['employee_experiences', 'employee_uuid'],
                'leave_balances' => ['anual_rest', 'employee_id'],
                'leave_usage' => ['annual_leave_usages', 'employee_id'],
                'scholarships' => ['employee_scholarships', 'emp_id'],
                'warranties' => ['warranty', 'emp_id'],
                'debts' => ['debt_suspension', 'emp_id'],
                'plans' => ['bsc_plan_files', 'employee_id'],
                'evaluations' => ['efficiency_files', 'employee_id'],
                'salary_assignments' => ['employee_salary_assignments', 'employee_uuid'],
                'benefits' => ['employee_salary_adjustments', 'employee_uuid'],
                'separations' => ['employee_separations', 'employee_uuid'],
                'documents' => ['employee_documents', 'emp_id'],
            ];
            foreach (array_chunk($ids, 400) as $chunk) {
                $marks = implode(',', array_fill(0, count($chunk), '?'));
                foreach ($tables as $section => [$table, $key]) {
                    $scope = '';
                    $params = $chunk;
                    if (in_array($section, ['benefits', 'separations'], true)) {
                        $scope = ' AND t.organization_id = ? AND t.branch_id = ?';
                        array_push($params, $organization, $branch);
                    } elseif (in_array($section, ['plans', 'evaluations'], true)) {
                        $scope = ' AND t.branch_id = ?';
                        $params[] = $branch;
                    }
                    $extra = in_array($section, ['plans', 'evaluations'], true)
                        ? ', season.season_name, season.fiscal_year' : '';
                    $join = $extra ? ' LEFT JOIN evaluation_seasons season ON season.id = t.season_id' : '';
                    array_push($sections[$section], ...$this->query(
                        "SELECT t.`{$key}` AS dossier_employee, t.*{$extra} FROM `{$table}` t{$join}
                         WHERE t.`{$key}` IN ({$marks}){$scope}", $params
                    ));
                }
                foreach (['leave_allocations' => 'annual_leave_allocations', 'leave_exclusions' => 'annual_leave_excluded_dates',
                    'leave_dispositions' => 'annual_leave_usage_dispositions'] as $section => $table) {
                    $extra = $section === 'leave_allocations' ? ', balance.budget_year' : '';
                    $join = $extra ? ' LEFT JOIN anual_rest balance ON balance.rest_table_id = t.balance_id AND balance.employee_id = u.employee_id' : '';
                    array_push($sections[$section], ...$this->query(
                        "SELECT u.employee_id AS dossier_employee, t.*{$extra} FROM `{$table}` t
                         JOIN annual_leave_usages u ON u.id = t.usage_id{$join}
                         WHERE u.employee_id IN ({$marks})", $chunk
                    ));
                }
            }
            foreach ($sections['leave_balances'] as &$balance) {
                $balance += $balanceDetails[$balance['rest_table_id']] ?? [];
            }
            unset($balance);
            $sections['audit'] = $this->auditHistory($sections);
            $this->addActorNames($sections);
            $this->db->commit();
            return $sections;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    private function auditHistory(array $sections): array
    {
        // Include employee actions and actions recorded against a related module record.
        $references = [];
        foreach ($sections['employees'] as $row) {
            $references['employee'][$row['uuid']] = $row['uuid'];
        }
        foreach (['experiences' => ['employee_experience', 'id'], 'leave_usage' => ['annual_leave_usage', 'id'],
            'leave_balances' => ['anual_rest', 'rest_table_id'], 'separations' => ['employee_separation', 'id'],
            'documents' => ['archive', 'id']] as $section => [$type, $key]) {
            foreach ($sections[$section] as $row) {
                $references[$type][$row[$key]] = $row['dossier_employee'];
            }
        }
        foreach ($sections['documents'] as $row) {
            // The archive module uses both entity types when logging document changes.
            $references['document'][$row['id']] = $row['dossier_employee'];
        }
        $rows = [];
        foreach ($references as $type => $reference) {
            foreach (array_chunk(array_keys($reference), 400) as $ids) {
                $marks = implode(',', array_fill(0, count($ids), '?'));
                $events = $this->query("SELECT pid, entity_type, entity_id, action, user_id, old_values, new_values,
                    metadata, created_at FROM audit_logs WHERE entity_type = ? AND entity_id IN ({$marks})
                    ORDER BY created_at, pid", [$type, ...$ids]);
                foreach ($events as $event) {
                    $rows[] = ['dossier_employee' => $reference[$event['entity_id']]] + $event;
                }
            }
        }
        return $rows;
    }

    private function addActorNames(array &$sections): void
    {
        $fields = ['reg_by', 'reg_approve_by', 'registered_by', 'returned_by', 'approved_by',
            'decided_by', 'revoked_by', 'cancelled_by', 'deleted_by', 'updated_by', 'cleared_by',
            'uploaded_by', 'letter_updated_by', 'deletion_approved_by', 'user_id'];
        $actors = [];
        foreach ($sections as $rows) {
            foreach ($rows as $row) {
                foreach ($fields as $field) {
                    if (!empty($row[$field])) {
                        $actors[$row[$field]] = null;
                    }
                }
            }
        }
        foreach (array_chunk(array_keys($actors), 400) as $ids) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            foreach ($this->query("SELECT id, CONCAT_WS(' ', first_name, father_name, grand_father_name) AS name
                FROM users WHERE id IN ({$marks})", $ids) as $user) {
                $actors[$user['id']] = $user['name'];
            }
        }
        foreach ($sections as &$rows) {
            foreach ($rows as &$row) {
                foreach ($fields as $field) {
                    if (isset($row[$field], $actors[$row[$field]])) {
                        $row[$field . '_name'] = $actors[$row[$field]];
                    }
                }
            }
            unset($row);
        }
        unset($rows);
    }

    private function query(string $sql, array $params): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
