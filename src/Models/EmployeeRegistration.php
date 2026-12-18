<?php
// Employee CRUD, position assignment, onboarding and deletion approval/restoration. EmployeeRegistrationController supplies requests; EmployeeSalary adds current pay to profile data.
namespace App\Models;
use App\Helpers\AmharicNormalizer;
use App\Models\EmployeeGuarantor;
use PDO;
class EmployeeRegistration {
    private $db;

    public function __construct($db) {
        $this->db = $db;
    }
// Reserve an available job property for the selected employee during registration.
public function assignJob(string $newJobId, string $branchId, ?string $oldJobId = null): void
{
    if ($newJobId === $oldJobId) {
        return;
    }

    $jobIds = $oldJobId ? [$oldJobId, $newJobId] : [$newJobId];
    sort($jobIds, SORT_STRING);
    $stmt = $this->db->prepare("
        SELECT id, allow_multiple, vacancy_count, current_filled, is_deleted, status
        FROM job_property
        WHERE id = ? AND branch_id = ?
        FOR UPDATE
    ");
    $jobs = [];
    foreach ($jobIds as $id) {
        $stmt->execute([$id, $branchId]);
        $jobs[$id] = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
    }

    $newJob = $jobs[$newJobId];
    if (!$newJob || (int) $newJob['is_deleted'] !== 0 || $newJob['status'] !== 'active') {
        throw new \Exception("Invalid job");
    }

    // 🚨 enforce rules BEFORE increment
    if ((int)$newJob['allow_multiple'] === 0) {
        if ($newJob['current_filled'] > 0) {
            throw new \Exception("Job already taken");
        }
    }

    if ((int)$newJob['allow_multiple'] === 1 && $newJob['vacancy_count'] !== null) {
        if ($newJob['current_filled'] >= (int)$newJob['vacancy_count']) {
            throw new \Exception("Job is full");
        }
    }

    if ($oldJobId && $jobs[$oldJobId]) {
        $this->db->prepare('UPDATE job_property SET current_filled = GREATEST(COALESCE(current_filled, 0) - 1, 0) WHERE id = ?')
            ->execute([$oldJobId]);
    }
    $stmt = $this->db->prepare("
        UPDATE job_property
        SET current_filled = GREATEST(COALESCE(current_filled, 0), 0) + 1
        WHERE id = ?
    ");
    $stmt->execute([$newJobId]);
}
 // Insert the employee profile and its related registration records.
 public function createEmployee(array $data, ?array $guarantorData = null): bool {
        try {
            $fullNameRaw = $data['first_name'] . ' ' . $data['father_name'] . ' ' . $data['g_father_name'];
            $normalizedFullName = AmharicNormalizer::normalize($fullNameRaw);
            // Start transaction
            $this->db->beginTransaction();

$this->assignJob($data['job_property_id'], $data['branch_id']);            // Insert employee
            $sql = "INSERT INTO employees_table (
                uuid, employee_id, first_name, father_name, g_father_name, mother_name,
                sex, birth_date, phone_number, yegabcha_huneta, organization_id,
                branch_id, job_property_id, date_of_employed, level_of_education,
                department, employment_situation, immidate_boss, experience, pension_number, annual_rest,
                displin_situation, competency_situation, effeciency, level_of_effeciency,
                no_of_files_in_folder, employee_image, employee_file201, remark, reg_by, full_name_normalized
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
            )";

            $stmt = $this->db->prepare($sql);
            $result1 = $stmt->execute([
                $data['uuid'],
                $data['employee_id'],
                $data['first_name'],
                $data['father_name'],
                $data['g_father_name'],
                $data['mother_name'],
                $data['sex'],
                $data['birth_date'],
                $data['phone_number'],
                $data['yegabcha_huneta'],
                $data['organization_id'],
                $data['branch_id'],
                $data['job_property_id'],
                $data['date_of_employed'],
                $data['level_of_education'],
                $data['department'],
                $data['employment_situation'],
                $data['immidate_boss'],
                $data['experience'],
                $data['pension_number'],
                $data['annual_rest'],
                $data['displin_situation'],
                $data['competency_situation'],
                $data['effeciency'],
                $data['level_of_effeciency'],
                $data['no_of_files_in_folder'],
                $data['employee_image'],
                $data['employee_file201'],
                $data['remark'],
                $data['reg_by'],
                $normalizedFullName,
            ]);

            if (!$result1) {
                throw new \Exception("Failed to insert employee");
            }

            /* Update job_property status to 'reserved'
            $updateSql = "UPDATE job_property SET status = 'reserved' WHERE id = ?";
            $updateStmt = $this->db->prepare($updateSql);
            $result2 = $updateStmt->execute([$data['job_property_id']]);

            if (!$result2) {
                throw new \Exception("Failed to update job status");
            }
*/
 if ($guarantorData !== null) {
            $guarantorModel = new EmployeeGuarantor($this->db);
            $guarantorModel->insertGurantor($guarantorData);
        }
            // Commit transaction
            $this->db->commit();
            return true;

        } catch (\Exception $e) {
            // Rollback transaction on error
            $this->db->rollBack();
            error_log("Employee registration transaction failed: " . $e->getMessage());
            return false;
        }
    } 

    // Read employees scoped to the organization and branch for the employee list.
    public function getEmployeesByBranch(string $organizationId, string $branchId) {
        $sql = "
            SELECT 
                e.uuid,
                e.employee_id,
                e.first_name,
                e.father_name,
                e.g_father_name,
                e.sex,
                e.birth_date,
                e.phone_number,
                e.yegabcha_huneta,
                e.organization_id,
                e.branch_id,
                e.job_property_id,
                jp.job_name,
                jp.status as job_status,
                e.status,
                e.rdate,
                e.is_deleted
            FROM employees_table e
            LEFT JOIN job_property jp ON e.job_property_id = jp.id
            WHERE e.organization_id = ?
              AND e.branch_id = ?
              AND e.status != 'Onboarding' 
            AND e.is_deleted != 2 
            ORDER BY e.rdate DESC
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([$organizationId, $branchId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    // Load the profile with job/related data and the salary breakdown shared by the letters.
    public function getEmployeeByUuid(string $uuid) {
        $hireDate = EmployeeSeparation::originalHireDateSql();
        $approvedDate = self::approvedAssignmentStartSql();
        $sql = "
            SELECT 
                e.*,
                {$hireDate} AS original_hire_date,
                {$approvedDate} AS approved_assignment_start_date,
                jp.job_name,
                jp.salary,
                jp.dereja,
                jp.job_identifier_no,
                jp.status as job_status
            FROM employees_table e
            INNER JOIN job_property jp ON e.job_property_id = jp.id
            WHERE e.uuid = ? AND e.is_deleted != 1
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([$uuid]);
        $employee = $stmt->fetch(\PDO::FETCH_ASSOC);
        // Add the current total salary and step for profiles and letters using the shared benefits calculation.
        return $employee ? array_replace($employee, (new EmployeeSalary($this->db))->breakdown($employee)) : false;
    }

    // Choose the recorded effective assignment start for employees with an approved move.
    private static function approvedAssignmentStartSql(): string
    {
        return "(SELECT s.effective_date FROM employee_separations s
            WHERE s.employee_uuid = e.uuid AND s.organization_id = e.organization_id AND s.branch_id = e.branch_id
              AND s.movement = 'internal' AND s.status = 'completed'
            ORDER BY s.effective_date DESC, s.registered_date DESC, s.id DESC LIMIT 1)";
    }

    // Update the employee profile and related job assignment within a transaction.
    public function updateEmployee(
        string $uuid,
        array $data,
        ?array $guarantorData = null,
        bool $removeGuarantor = false,
        ?string $expectedJobId = null
    ): bool {
        try {
            // Start transaction
            $this->db->beginTransaction();

            $lock = $this->db->prepare('SELECT branch_id, job_property_id, status FROM employees_table WHERE uuid = ? FOR UPDATE');
            $lock->execute([$uuid]);
            $currentEmployee = $lock->fetch(PDO::FETCH_ASSOC);
            $lock->closeCursor();
            if (!$currentEmployee) {
                throw new \Exception("Employee not found");
            }
            $fullNameRaw = $data['first_name'] . ' ' . $data['father_name'] . ' ' . $data['g_father_name'];
            $normalizedFullName = AmharicNormalizer::normalize($fullNameRaw);
            $oldJobId = $currentEmployee['job_property_id'];
            $newJobId = $data['job_property_id'];
            if ($expectedJobId !== null && $expectedJobId !== $oldJobId) {
                throw new \Exception("Employee position changed since the edit form was opened");
            }
            if ($oldJobId !== $newJobId) {
                if ($currentEmployee['status'] === 'inactive') {
                    throw new \Exception("Inactive employee cannot occupy another position");
                }
                $this->assignJob($newJobId, $currentEmployee['branch_id'], $oldJobId);
            }

            $approvedDate = self::approvedAssignmentStartSql();
            $period = $this->db->prepare("SELECT {$approvedDate} FROM employees_table e WHERE e.uuid = ?");
            $period->execute([$uuid]);
            $assignmentStart = $period->fetchColumn() ?: $data['date_of_employed'];
            $period->closeCursor();

            // Update employee
            $sql = "UPDATE employees_table SET
                employee_id = ?, pension_number = ?, first_name = ?, father_name = ?, g_father_name = ?, mother_name = ?,
                sex = ?, birth_date = ?, phone_number = ?, yegabcha_huneta = ?, job_property_id = ?,
                date_of_employed = ?, level_of_education = ?, department = ?, employment_situation = ?,
                immidate_boss = ?, experience = ?, annual_rest = ?, displin_situation = ?,
                competency_situation = ?, effeciency = ?, level_of_effeciency = ?,
                no_of_files_in_folder = ?, employee_image = ?, employee_file201 = ?, remark = ?, full_name_normalized = ?
                WHERE uuid = ?";

            $stmt = $this->db->prepare($sql);
            $result1 = $stmt->execute([
                $data['employee_id'],
                $data['pension_number'],
                $data['first_name'],
                $data['father_name'],
                $data['g_father_name'],
                $data['mother_name'],
                $data['sex'],
                $data['birth_date'],
                $data['phone_number'],
                $data['yegabcha_huneta'],
                $data['job_property_id'],
                $assignmentStart,
                $data['level_of_education'],
                $data['department'],
                $data['employment_situation'],
                $data['immidate_boss'],
                $data['experience'],
                $data['annual_rest'],
                $data['displin_situation'],
                $data['competency_situation'],
                $data['effeciency'],
                $data['level_of_effeciency'],
                $data['no_of_files_in_folder'],
                $data['employee_image'],
                $data['employee_file201'],
                $data['remark'],
                $normalizedFullName,
                $uuid
            ]);

            if (!$result1) {
                throw new \Exception("Failed to update employee");
            }
            if ($oldJobId !== $newJobId) {
                // A new job assignment begins with its own salary and step history.
                (new EmployeeSalary($this->db))->changeAssignment($uuid);
            }
/*
            // Handle job change if job was changed
            if ($oldJobId != $newJobId) {
                // Set old job back to active
                $updateOldJobSql = "UPDATE job_property SET status = 'Active' WHERE id = ?";
                $updateOldJobStmt = $this->db->prepare($updateOldJobSql);
                $result2 = $updateOldJobStmt->execute([$oldJobId]);

                if (!$result2) {
                    throw new \Exception("Failed to update old job status");
                }

                // Set new job to reserved
                $updateNewJobSql = "UPDATE job_property SET status = 'reserved' WHERE id = ?";
                $updateNewJobStmt = $this->db->prepare($updateNewJobSql);
                $result3 = $updateNewJobStmt->execute([$newJobId]);

                if (!$result3) {
                    throw new \Exception("Failed to update new job status");
                }
            }
*/
            // Save or remove the guarantor in the same transaction as the employee files.
            if ($guarantorData !== null || $removeGuarantor) {
                $guarantorModel = new EmployeeGuarantor($this->db);
                $saved = $removeGuarantor
                    ? $guarantorModel->softDeleteByEmployeeId($uuid)
                    : $guarantorModel->upsertWithinTransaction($guarantorData);
                if (!$saved) {
                    throw new \Exception("Failed to update guarantor");
                }
            }
            $this->db->commit();
            return true;

        } catch (\Exception $e) {
            // Rollback transaction on error
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log("Employee update transaction failed: " . $e->getMessage());
            return false;
        }
    }



   public function countOnboardingEmployees(string $organizationId, string $branchId) {
    $sql = "
        SELECT COUNT(*) as total
        FROM employees_table 
        WHERE organization_id = ?
          AND branch_id = ? 
          AND status = 'Onboarding'
    ";

    $stmt = $this->db->prepare($sql);
    $stmt->execute([$organizationId, $branchId]);
    return $stmt->fetchColumn();
}

public function getOnboardingEmployees(string $organizationId, string $branchId) {
        $sql = "
            SELECT 
                e.uuid,
                e.employee_id,
                e.first_name,
                e.father_name,
                e.g_father_name,
                e.sex,
                e.birth_date,
                e.phone_number,
                e.yegabcha_huneta,
                e.organization_id,
                e.branch_id,
                e.job_property_id,
                jp.job_name,
                jp.status as job_status,
                e.status,
                e.rdate
            FROM employees_table e
            LEFT JOIN job_property jp ON e.job_property_id = jp.id
            WHERE e.organization_id = ?
              AND e.branch_id = ?
              AND  e.status = 'Onboarding'
            ORDER BY e.rdate DESC
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([$organizationId, $branchId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

   // Move an approved new employee out of the onboarding state.
   public function approveOnBoardingEmployee(string $uuid): bool {
    $sql = "UPDATE employees_table SET status = 'Active' WHERE uuid = ?";
    $stmt = $this->db->prepare($sql);
    return $stmt->execute([$uuid]);
}
// Apply the calling module's eligibility rule and search name/employee identifier within its scope.
public function autoSearch(string $term, string $branchId, ?string $source = null, ?string $organizationId = null): array
{
    $term = trim(preg_replace('/[\s፡]+/u', ' ', $term) ?? '');
    if ($term === '') {
        return [];
    }

    $employeeScope = match ($source) {
        'employee-separation', 'promotion' => EmployeeSeparation::IN_SERVICE_EMPLOYEE,
        // The benefits search uses the same eligibility condition as the registration form.
        'employee-benefits' => EmployeeSalary::ELIGIBLE_EMPLOYEE,
        'onleave', 'annual-leave-take' => "e.status IN ('Active', 'On Leave') AND e.is_deleted <> 2",
        default => "e.status <> 'Onboarding' AND e.is_deleted <> 2",
    };
    $scope = "e.branch_id = ? AND {$employeeScope}";
    $params = [$branchId];
    if ($organizationId !== null) {
        $scope .= ' AND e.organization_id = ?';
        $params[] = $organizationId;
    }

    $escapeLike = static fn (string $value): string => strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']);
    $name = $escapeLike($term);
    $normalized = $escapeLike(AmharicNormalizer::normalize($term));
    $stmt = $this->db->prepare("SELECT e.uuid, e.first_name, e.father_name, e.g_father_name, e.employee_id,
                   e.employee_image, e.deletion_source, e.status
            FROM employees_table e
            WHERE {$scope} AND (
                e.full_name_normalized LIKE ? ESCAPE '!'
                OR CONCAT_WS(' ', e.first_name, e.father_name, e.g_father_name) LIKE ? ESCAPE '!'
                OR e.employee_id LIKE ? ESCAPE '!'
            )
            ORDER BY CASE WHEN e.employee_id = ? THEN 0 WHEN e.first_name LIKE ? ESCAPE '!' THEN 1 ELSE 2 END,
                e.first_name, e.father_name, e.g_father_name, e.uuid
            LIMIT 10");
    $stmt->execute([...$params, "%{$normalized}%", "%{$name}%", "%{$name}%", $term, "{$name}%"]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
// ================================================================
    // STAGE 1 — Officer requests deletion
    // ================================================================
    public function findDeletionEmployee(string $uuid, string $organizationId, string $branchId): array|false
    {
        $stmt = $this->db->prepare('SELECT * FROM employees_table WHERE uuid = ? AND organization_id = ? AND branch_id = ?');
        $stmt->execute([$uuid, $organizationId, $branchId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    // Record the officer's employee deletion request for director approval.
    public function requestDeletion(string $uuid, string $organizationId, string $branchId, array $data): bool
    {
        $sql = "UPDATE employees_table SET
                    is_deleted       = 1,
                    deleted_at       = NOW(),
                    deleted_by       = :deleted_by,
                    deletion_reason  = :deletion_reason,
                    deletion_source  = 'INDIVIDUAL',
                    deletion_approved_by = NULL,
                    deletion_approved_at = NULL,
                    deletion_rejection_reason = NULL
                WHERE uuid = :uuid
                AND organization_id = :organization AND branch_id = :branch
                AND is_deleted IN (0, 3)";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            'uuid'             => $uuid,
            'organization'     => $organizationId,
            'branch'           => $branchId,
            'deleted_by'       => $data['deleted_by'],
            'deletion_reason'  => $data['deletion_reason'],
        ]);
        return $stmt->rowCount() === 1;
    }
  // Count pending deletions (for navbar badge)
    public function countPendingDeletions(string $branch_id): int
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM employees_table
             WHERE is_deleted      = 1
             AND   branch_id = :branch_id"
        );
        $stmt->execute(['branch_id' => $branch_id]);
        return (int) $stmt->fetchColumn();
    }

     // Get all pending deletion requests for director
    public function getPendingDeletions(string $branch_id): array
    {
        $stmt = $this->db->prepare(
            "SELECT e.*,
                    CONCAT(u.first_name, ' ', u.father_name)  as deleted_by_name,
                    u.role  as deleted_by_role
             FROM employees_table e
             JOIN users u ON u.id = e.deleted_by
             WHERE e.is_deleted      = 1
             AND   e.branch_id = :branch_id
             ORDER BY e.deleted_at DESC"
        );
        $stmt->execute(['branch_id' => $branch_id]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
// ================================================================
    // STAGE 2 — Director approves deletion
    // ================================================================
   // Apply an approved deletion and coordinate employee/job state in the transaction.
   public function approveDeletion(string $uuid, string $organizationId, string $branchId, array $data): bool
{
    try {

        // Only start a transaction if one doesn't already exist
        if (!$this->db->inTransaction()) {
            $this->db->beginTransaction();
            $startedTransaction = true;
        } else {
            $startedTransaction = false;
        }

        $stmt = $this->db->prepare("
            UPDATE employees_table
            SET
                is_deleted = 2,
                deletion_approved_by = :approved_by,
                deletion_approved_at = NOW()
            WHERE uuid = :uuid
              AND organization_id = :organization AND branch_id = :branch
              AND is_deleted = 1 AND deletion_source = 'INDIVIDUAL'
        ");

        $stmt->execute([
            'uuid' => $uuid,
            'organization' => $organizationId,
            'branch' => $branchId,
            'approved_by' => $data['approved_by']
        ]);

        if ($stmt->rowCount() === 0) {
            throw new \Exception("Delete approval failed");
        }

        $stmt = $this->db->prepare("
            UPDATE employees_guarantors
            SET
                deletion_source = 'CASCADE',
                is_deleted = 1
            WHERE employee_id = ?
              AND is_deleted = 0
        ");

        $stmt->execute([$uuid]);

        if ($startedTransaction) {
            $this->db->commit();
        }

        return true;

    } catch (\Throwable $e) {

        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }

        error_log("Deletion approval failed: " . $e->getMessage());

        return false;
    }
}

    // ================================================================
    // STAGE 3 — Director rejects deletion
    // ================================================================
    // Record the director's rejection and return the employee to the appropriate state.
    public function rejectDeletion(string $uuid, string $organizationId, string $branchId, array $data): bool
    {
        $sql = "UPDATE employees_table SET
                    is_deleted                = 3,
                    deletion_approved_by      = :approved_by,
                    deletion_approved_at      = NOW(),
                    deletion_rejection_reason = :rejection_reason
                WHERE uuid = :uuid
                AND organization_id = :organization AND branch_id = :branch
                AND is_deleted = 1 AND deletion_source = 'INDIVIDUAL'";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            'uuid'             => $uuid,
            'organization'     => $organizationId,
            'branch'           => $branchId,
            'approved_by'      => $data['approved_by'],
            'rejection_reason' => $data['rejection_reason'],
        ]);
        return $stmt->rowCount() === 1;
    }

    // Restore a previously approved deletion and reconcile employee and position state.
    public function restoreApprovedDeletion(string $uuid, string $organizationId, string $branchId): array|false
    {
        $scope = "uuid = ? AND organization_id = ? AND branch_id = ?
            AND is_deleted = 2 AND deletion_source = 'INDIVIDUAL'";
        $this->db->beginTransaction();
        try {
            $lookup = $this->db->prepare("SELECT is_deleted, deletion_source, deleted_by, deleted_at,
                deletion_reason, deletion_approved_by, deletion_approved_at FROM employees_table WHERE $scope FOR UPDATE");
            $lookup->execute([$uuid, $organizationId, $branchId]);
            $previous = $lookup->fetch(PDO::FETCH_ASSOC);
            $lookup->closeCursor();
            if (!$previous) {
                $this->db->rollBack();
                return false;
            }

            $this->db->prepare("UPDATE employees_table SET is_deleted = 0 WHERE $scope")
                ->execute([$uuid, $organizationId, $branchId]);
            $this->db->prepare("UPDATE employees_guarantors SET is_deleted = 0, deletion_source = 'INDIVIDUAL'
                WHERE employee_id = ? AND is_deleted = 1 AND deletion_source = 'CASCADE'")->execute([$uuid]);
            $this->db->commit();
            return $previous;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }
// Get approved deletions archive
    public function getApprovedDeletions(string $branchId): array
    {
        $stmt = $this->db->prepare(
            "SELECT e.*,
                    CONCAT(u1.first_name, ' ', u1.father_name) as deleted_by_name,
                    CONCAT(u2.first_name, ' ', u2.father_name) as approved_by_name
             FROM employees_table e
             LEFT JOIN users u1 ON u1.id = e.deleted_by
             LEFT JOIN users u2 ON u2.id = e.deletion_approved_by
             WHERE e.is_deleted      = 2
             AND   e.branch_id = :branch_id
             ORDER BY e.deletion_approved_at DESC"
        );
        $stmt->execute(['branch_id' => $branchId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    // Get rejected deletions log
    public function getRejectedDeletions(string $branchId): array
    {
        $stmt = $this->db->prepare(
            "SELECT e.*,
                    CONCAT(u1.first_name, ' ', u1.father_name) as deleted_by_name,
                    CONCAT(u2.first_name, ' ', u2.father_name) as approved_by_name
             FROM employees_table e
             LEFT JOIN users u1 ON u1.id = e.deleted_by
             LEFT JOIN users u2 ON u2.id = e.deletion_approved_by
             WHERE e.is_deleted      = 3
             AND   e.branch_id = :branch_id
             ORDER BY e.deletion_approved_at DESC"
        );
        $stmt->execute(['branch_id' => $branchId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

public function getAllEmployeesCount($branch_id = null) {
        try {
            // Strict condition assignment
            $branchCondition = !empty($branch_id) ? "branch_id = :branch_id" : "1=1";
            
            $query = "SELECT COUNT(*) as total 
                      FROM employees_table 
                      WHERE {$branchCondition} 
                        AND (status != 'inactive' AND status != 'Onboarding') 
                        AND is_deleted != 2";
            
            $stmt = $this->db->prepare($query);
            
            if (!empty($branch_id)) {
                $stmt->bindValue(':branch_id', $branch_id, \PDO::PARAM_STR);
            }
            
            $stmt->execute();
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            
            return $row ? (int)$row['total'] : 0;
            
        } catch (\PDOException $e) {
            error_log("Database Error in Employee::getAllEmployeesCount: " . $e->getMessage());
            return 0;
        }
    }

    public function getOnleaveEmployeesCount($branch_id = null) {
        try {
            $branchCondition = !empty($branch_id) ? "branch_id = :branch_id" : "1=1";
            
            $query = "SELECT COUNT(*) as total 
                      FROM employees_table 
                      WHERE {$branchCondition} 
                        AND status = 'On Leave' 
                        AND is_deleted != 2";
            
            $stmt = $this->db->prepare($query);
            
            if (!empty($branch_id)) {
                $stmt->bindValue(':branch_id', $branch_id, \PDO::PARAM_STR);
            }
            
            $stmt->execute();
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            
            return $row ? (int)$row['total'] : 0;
            
        } catch (\PDOException $e) {
            error_log("Database Error in Employee::getOnleaveEmployeesCount: " . $e->getMessage());
            return 0;
        }
    }

    public function getStudyleaveEmployeesCount($branch_id = null) {
        try {
            $branchCondition = !empty($branch_id) ? "branch_id = :branch_id" : "1=1";
            
            $query = "SELECT COUNT(*) as total 
                      FROM employees_table 
                      WHERE {$branchCondition} 
                        AND status = 'Study Leave' 
                        AND is_deleted != 2";
            
            $stmt = $this->db->prepare($query);
            
            if (!empty($branch_id)) {
                $stmt->bindValue(':branch_id', $branch_id, \PDO::PARAM_STR);
            }
            
            $stmt->execute();
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            
            return $row ? (int)$row['total'] : 0;
            
        } catch (\PDOException $e) {
            error_log("Database Error in Employee::getStudyleaveEmployeesCount: " . $e->getMessage());
            return 0;
        }
    }
    }

