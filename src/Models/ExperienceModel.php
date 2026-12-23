<?php
// Employment history, employment-type and study-overlap checks, date validation and soft deletion. ExperiencesController calls this model.
namespace App\Models;
use App\Helpers\EthiopianDateHelper;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
class ExperienceModel {
    private const ASSIGNMENT_RECORD = "(x.assignment_experience = 1 OR EXISTS (
        SELECT 1 FROM employee_separations s WHERE s.experience_id = x.id AND s.employee_uuid = x.employee_uuid
        AND s.movement = 'internal' AND s.status = 'completed'))";

    private $db;

    /**
     * ኮኔክሽኑን ከውጭ ይቀበላል (Dependency Injection)
     * ይህ በየቦታው አዲስ ኮኔክሽን እንዳይከፈት ይረዳል
     */
    public function __construct($db) {
        $this->db = $db;
    }

    /**
     * አዲስ ዳይሬክተር መመዝገቢያ
     * @param string $id በኮንትሮለር የተፈጠረ UUID
     * @param string $name የተመዘገበው የዳይሬክተሩ ስም
     * @param string $registeredBy የተመዘገበው የመ_regsitered_by ተጠቃሚ
     */
public function getEmployeeExperiences($id) {
    // 1. ኮማዎቹ ተስተካክለዋል (double commas and trailing commas removed)
    $sql = 'SELECT x.id, x.employee_uuid, x.company_name, x.job_title, x.employment_type, x.start_date, x.end_date,
                ' . self::ASSIGNMENT_RECORD . ' AS is_assignment FROM employee_experiences x
            WHERE x.employee_uuid = ? AND x.is_deleted = 0 ORDER BY x.start_date DESC';
            
    $stmt = $this->db->prepare($sql);
    $stmt->execute([$id]);

    // 2. fetch() ፋንታ fetchAll() ተጠቀም፤ ምክንያቱም አንድ ሰራተኛ ብዙ የስራ ልምድ ሊኖረው ስለሚችል
    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
}
    public function autoSearch(string $term) {
    $cleanTerm = $term; //AmharicNormalizer::normalize($term);

    $sql = "SELECT 
               company_name
            FROM employee_experiences
            WHERE company_name LIKE ? 
           LIMIT 10";

    $stmt = $this->db->prepare($sql);
    $stmt->execute(["%$cleanTerm%"]);
    
    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
}
public function jobSearch(string $term) {
    $cleanTerm = $term; //AmharicNormalizer::normalize($term);

    $sql = "SELECT 
               job_title
            FROM employee_experiences
            WHERE job_title LIKE ? 
           LIMIT 10";

    $stmt = $this->db->prepare($sql);
    $stmt->execute(["%$cleanTerm%"]);
    
    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
}
/**
 * Checks if a date range overlaps with existing records for an employee
 */
/**
 * Checks if a specific employment type overlaps with existing records
 */
private function overlapsWithScholarship(
    string $employee_uuid,
    string $start_date,
    string $comparison_end
): bool {
    $sql = "SELECT agreement_date, end_date FROM employee_scholarships
            WHERE emp_id     = :uuid
              AND is_deleted = 0
              AND status    != 'rejected'";

    $stmt = $this->db->prepare($sql);
    $stmt->execute([':uuid' => $employee_uuid]);
    $scholarships = $stmt->fetchAll(\PDO::FETCH_ASSOC);

    foreach ($scholarships as $scholarship) {
        $schStart = $scholarship['agreement_date'];
        $schEnd   = (!empty($scholarship['end_date']))
                    ? $scholarship['end_date']
                    : date('Y-m-d');

        if ($schStart < $comparison_end && $schEnd >= $start_date) {
            return true;
        }
    }

    return false;
}

// Check the entered work period against employment-type-specific overlap rules, including study leave.
public function checkEmploymentTypeOverlap(
    string $employee_uuid,
    string $start_date,
    ?string $end_date,
    string $employment_type,
    ?string $excludeUuid = null
): bool {
    // ── Normalize: accept timestamp integer or Y-m-d string ──────────────────
    $start_date     = date('Y-m-d', is_numeric($start_date) ? (int)$start_date : strtotime($start_date));
    $end_date       = $end_date
                      ? date('Y-m-d', is_numeric($end_date) ? (int)$end_date : strtotime($end_date))
                      : null;
    $comparison_end = $end_date ?: '9999-12-31';

    // ── Case 1: Delegate ──────────────────────────────────────────────────────
    // Blocked by: another Delegate in same interval + scholarship overlap
    // Allowed   : Full-time/Contract in employee_experiences + main employment
    if ($employment_type === 'Delegate') {

        // 1a. Check for another Delegate in same interval
        $sql = "SELECT COUNT(*) FROM employee_experiences 
                WHERE employee_uuid   = :uuid 
                  AND employment_type = 'Delegate'
                  AND is_deleted      = 0
                  AND start_date      < :new_end 
                  AND (end_date IS NULL OR end_date > :new_start)";

        if ($excludeUuid) {
            $sql .= " AND id != :exclude_uuid";
        }

        $params = [
            ':uuid'      => $employee_uuid,
            ':new_start' => $start_date,
            ':new_end'   => $comparison_end,
        ];

        if ($excludeUuid) {
            $params[':exclude_uuid'] = $excludeUuid;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        if ($stmt->fetchColumn() > 0) {
            return true;
        }

        // 1b. Check scholarship overlap
        return $this->overlapsWithScholarship($employee_uuid, $start_date, $comparison_end);
    }

    // ── Case 2a: Non-Delegate → blocked by other non-Delegate experiences ─────
    $sql = "SELECT COUNT(*) FROM employee_experiences 
            WHERE employee_uuid    = :uuid 
              AND employment_type != 'Delegate'
              AND is_deleted       = 0
              AND start_date       < :new_end 
              AND (end_date IS NULL OR end_date > :new_start)";

    if ($excludeUuid) {
        $sql .= " AND id != :exclude_uuid";
    }

    $params = [
        ':uuid'      => $employee_uuid,
        ':new_start' => $start_date,
        ':new_end'   => $comparison_end,
    ];

    if ($excludeUuid) {
        $params[':exclude_uuid'] = $excludeUuid;
    }

    $stmt = $this->db->prepare($sql);
    $stmt->execute($params);

    if ($stmt->fetchColumn() > 0) {
        return true;
    }

    // ── Case 2b: Non-Delegate → blocked by main employment period ─────────────
    // Join through employee_experiences to safely resolve the UUID
    $sql2 = "SELECT e.date_of_employed 
             FROM employees_table e
             JOIN employee_experiences ex ON ex.employee_uuid = e.uuid
             WHERE ex.employee_uuid = :uuid
               AND e.is_deleted     != 1
               AND e.date_of_employed IS NOT NULL
             LIMIT 1";

    $stmt2 = $this->db->prepare($sql2);
    $stmt2->execute([':uuid' => $employee_uuid]);
    $row = $stmt2->fetch(\PDO::FETCH_ASSOC);

    if ($row) {
        $hireDate = $row['date_of_employed'];
        $today    = date('Y-m-d');

        // [hireDate, today] overlaps [start_date, comparison_end]
        // ⟺ hireDate < comparison_end AND today >= start_date
        if ($hireDate < $comparison_end && $today >= $start_date) {
            return true;
        }
    }

    // ── Case 2c: Non-Delegate → blocked by scholarship overlap ────────────────
    return $this->overlapsWithScholarship($employee_uuid, $start_date, $comparison_end);
}
// Validate dates and overlaps and save the experience for the scoped employee.
public function saveExperienceData(array $experienceData, string $organization, string $branch): bool
{
    $this->validateDates($experienceData);
    $this->db->beginTransaction();
    try {
        $employee = $this->lockEmployee($experienceData['employee_uuid'], $organization, $branch);
        $this->validateExperienceRange($experienceData, $employee);
        $stmt = $this->db->prepare('INSERT INTO employee_experiences
            (id, employee_uuid, company_name, job_title, employment_type, start_date, end_date, registered_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([
            $experienceData['id'],
            $experienceData['employee_uuid'],
            $experienceData['company_name'],
            $experienceData['job_title'],
            $experienceData['employment_type'],
            $experienceData['start_date'],
            $experienceData['end_date'],
            $experienceData['registered_by']
        ]);
        return $this->db->commit();
    } finally {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }
}
public function getExperienceById(string $id) {
    $sql = "SELECT *
            FROM employee_experiences 
            WHERE id = ? AND is_deleted = 0";
            
    $stmt = $this->db->prepare($sql);
    $stmt->execute([$id]);

    return $stmt->fetch(\PDO::FETCH_ASSOC);
}

// Lock and correct an existing manual experience with the same validation rules.
public function updateExperienceData(array $experienceData, string $organization, string $branch): bool
{
    $this->db->beginTransaction();
    try {
        $employee = $this->lockEmployee($experienceData['employee_uuid'], $organization, $branch);
        $original = $this->lockManualExperience($experienceData['id'], $experienceData['employee_uuid']);
        if ($original['company_name'] !== $experienceData['company_name']
            || $original['employment_type'] !== $experienceData['employment_type']
            || $original['start_date'] !== $experienceData['start_date']
            || $original['end_date'] !== $experienceData['end_date']) {
            $this->validateDates($experienceData);
            $this->validateExperienceRange($experienceData, $employee, $original['id']);
        }
        $stmt = $this->db->prepare('UPDATE employee_experiences SET company_name = ?, job_title = ?, employment_type = ?,
            start_date = ?, end_date = ?, updated_by = ? WHERE id = ?');
        $stmt->execute([
            $experienceData['company_name'],
            $experienceData['job_title'],
            $experienceData['employment_type'],
            $experienceData['start_date'],
            $experienceData['end_date'],
            $experienceData['registered_by'],
            $experienceData['id']
        ]);
        return $this->db->commit();
    } finally {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }
}

private function validateDates(array $experience): void
{
    $start = EthiopianDateHelper::parseGregorianDate($experience['start_date']);
    $end = EthiopianDateHelper::parseGregorianDate($experience['end_date']);
    if (!$start || !$end) {
        throw new DomainException('invalid_experience_dates');
    }
    $today = new DateTimeImmutable('today', new DateTimeZone(EthiopianDateHelper::TIME_ZONE));
    if ($start > $today) {
        throw new DomainException('start_date_in_future');
    }
    if ($end > $today) {
        throw new DomainException('end_date_in_future');
    }
    if ($end <= $start) {
        throw new DomainException('end_date_before_or_equal_start_date');
    }
}

private function lockEmployee(string $uuid, string $organization, string $branch): array
{
    $stmt = $this->db->prepare('SELECT date_of_employed, organization_id, branch_id FROM employees_table
        WHERE uuid = ? AND organization_id = ? AND branch_id = ? AND is_deleted <> 2 FOR UPDATE');
    $stmt->execute([$uuid, $organization, $branch]);
    $employee = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$employee) {
        throw new DomainException('experience_employee_unavailable');
    }
    return $employee;
}

// Obtain the editable experience record while protecting automatically generated assignment history.
private function lockManualExperience(string $id, string $employee): array
{
    $stmt = $this->db->prepare('SELECT x.*, ' . self::ASSIGNMENT_RECORD . ' AS is_assignment
        FROM employee_experiences x WHERE x.id = ? AND x.employee_uuid = ? AND x.is_deleted = 0 FOR UPDATE');
    $stmt->execute([$id, $employee]);
    $experience = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$experience) {
        throw new DomainException('experience_unavailable');
    }
    if ((int) $experience['is_assignment'] === 1) {
        throw new DomainException('assignment_experience_read_only');
    }
    unset($experience['is_assignment']);
    return $experience;
}

// Check the proposed period against the employee's current and recorded assignments.
private function validateExperienceRange(array $experience, array $employee, ?string $exclude = null): void
{
    [$uuid, $company, $start, $end, $type] = [
        $experience['employee_uuid'], $experience['company_name'], $experience['start_date'],
        $experience['end_date'], $experience['employment_type'],
    ];
    $stmt = $this->db->prepare("SELECT 1 FROM employee_separations s
        JOIN organizations o ON o.id = s.organization_id JOIN branches b ON b.id = ?
        WHERE s.employee_uuid = ? AND s.organization_id = ? AND s.movement = 'internal' AND s.status = 'completed'
            AND ? IN (s.organization_name, s.branch_name, o.name, b.name)
            AND ((s.assignment_start_date <= ? AND s.effective_date > ?) OR ? <= ?)
        LIMIT 1");
    $stmt->execute([$employee['branch_id'], $uuid, $employee['organization_id'], $company,
        $end, $start, $employee['date_of_employed'], $end]);
    if ($stmt->fetchColumn()) {
        throw new DomainException('experience_assignment_overlap');
    }
    if ($this->checkEmploymentTypeOverlap($uuid, $start, $end, $type, $exclude)) {
        throw new DomainException('employment_type_overlap');
    }
}

// Mark an allowed manual experience as deleted while retaining history.
public function softDelete(
    string $id, string $userId, string $deletionReason, string $deletionSource, string $organization, string $branch
): array {
    $existing = $this->getExperienceById($id);
    if (!$existing) {
        throw new DomainException('experience_unavailable');
    }
    $this->db->beginTransaction();
    try {
        $this->lockEmployee($existing['employee_uuid'], $organization, $branch);
        $oldRecord = $this->lockManualExperience($id, $existing['employee_uuid']);

        // 2. Perform the soft delete
        $stmt = $this->db->prepare("
            UPDATE employee_experiences 
            SET deleted_by = ?, 
                deleted_at = NOW(), 
                is_deleted = 1, 
                deletion_source = ?, 
                deletion_reason = ? 
            WHERE id = ? AND is_deleted = 0
        ");
        
        $executed = $stmt->execute([$userId, $deletionSource, $deletionReason, $id]);

        if (!$executed || $stmt->rowCount() === 0) {
            throw new \Exception("Update failed or record missing.");
        }

        // 3. INTERNAL AUDIT LOG (Highly Recommended)
        // $this->logAudit($userId, $id, 'SOFT_DELETE', $oldRecord);

        $this->db->commit();

        return [
            'status'       => 'success',
            'deleted_type' => 'soft',
            'message'      => 'ይህ የስራ ልምድ በትክክል ተሰርዟል።',
            'oldRecord'    => $oldRecord, 
        ];

    } finally {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }
}
}
