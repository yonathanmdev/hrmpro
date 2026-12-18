<?php
// Read archived employee profiles, related history and authorized attachments. EmployeeArchiveController displays them; other letters also read salary snapshots here.

namespace App\Models;

use PDO;

class EmployeeArchiveHistory
{
    private const APPROVED_ARCHIVE = "FROM employee_separation_archive a
        INNER JOIN employee_separations s ON s.id = a.separation_id AND s.employee_uuid = a.uuid
            AND s.organization_id = a.organization_id AND s.branch_id = a.branch_id
        WHERE a.organization_id = :organization AND a.branch_id = :branch
            AND s.status = 'approved' AND s.movement = 'external'";

    public function __construct(private PDO $db)
    {
    }

    public function findBySeparation(string $organization, string $branch, string $id): array|false
    {
        return $this->find($organization, $branch, 's.id = :id', $id);
    }

    public function findByEmployee(string $organization, string $branch, string $id): array|false
    {
        return $this->find($organization, $branch, 'a.uuid = :id', $id);
    }

    public function hasArchive(string $organization, string $branch, string $id): bool
    {
        $stmt = $this->db->prepare('SELECT 1 ' . self::APPROVED_ARCHIVE . ' AND s.id = :id');
        $stmt->execute(compact('organization', 'branch', 'id'));
        return (bool) $stmt->fetchColumn();
    }

    private function find(string $organization, string $branch, string $identityCondition, string $id): array|false
    {
        $stmt = $this->db->prepare('SELECT a.*, s.organization_name, s.branch_name, s.effective_date, s.hire_date AS original_hire_date,
                s.old_position_name AS job_name, s.old_position_code AS job_identifier_no,
                s.old_position_grade AS dereja, s.form_details AS separation_form_details
            ' . self::APPROVED_ARCHIVE . ' AND ' . $identityCondition);
        $stmt->execute(compact('organization', 'branch', 'id'));
        $record = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($record) {
            $details = json_decode($record['separation_form_details'] ?? '', true);
            // Use the archived salary breakdown when reading a separated employee.
            $record = array_replace($record, EmployeeSalary::fromSnapshot(is_array($details) ? $details : []));
            unset($record['separation_form_details']);
        }
        return $record;
    }

    // Read records linked to the archived employee identity for the archive profile.
    public function relatedHistory(string $employee): array
    {
        return [
            'scholarships' => $this->employeeRows('SELECT scholarship_type, agreement_date, end_date, status
                FROM employee_scholarships WHERE emp_id = ? AND is_deleted = 0 ORDER BY agreement_date DESC', $employee),
            'debts' => $this->employeeRows('SELECT debt_suspension_type, reason, start_date, end_date, amount_suspended, status
                FROM debt_suspension WHERE emp_id = ? AND is_deleted = 0 ORDER BY start_date DESC', $employee),
            'warranties' => $this->employeeRows('SELECT warranty_type, to_whom, the_person, created_at, status
                FROM warranty WHERE emp_id = ? AND is_deleted = 0 ORDER BY created_at DESC', $employee),
            'plans' => $this->employeeRows('SELECT p.id, p.file_name, p.file_path, p.attachment_status, p.uploaded_at,
                    s.season_name, s.fiscal_year
                FROM bsc_plan_files p LEFT JOIN evaluation_seasons s ON s.id = p.season_id
                WHERE p.employee_id = ? AND p.is_deleted = 0 ORDER BY p.uploaded_at DESC', $employee),
            'evaluations' => $this->employeeRows('SELECT e.id, e.file_name, e.file_path, e.efficiency_mark, e.created_at,
                    s.season_name, s.fiscal_year
                FROM efficiency_files e LEFT JOIN evaluation_seasons s ON s.id = e.season_id
                WHERE e.employee_id = ? AND e.is_deleted = 0 ORDER BY e.created_at DESC', $employee),
        ];
    }

    // Resolve an attachment belonging to the authorized archived employee.
    public function findAttachment(array $archive, string $kind, string $id): ?array
    {
        $employee = $archive['uuid'];
        $query = match ($kind) {
            'document' => 'SELECT file_url FROM employee_documents WHERE emp_id = ? AND id = ? AND is_deleted = 0',
            'plan' => 'SELECT file_path FROM bsc_plan_files WHERE employee_id = ? AND id = ? AND is_deleted = 0',
            'evaluation' => 'SELECT file_path FROM efficiency_files WHERE employee_id = ? AND id = ? AND is_deleted = 0',
            default => null,
        };
        $file = match ($kind) {
            'image' => $archive['employee_image'] ?? null,
            'profile' => $archive['employee_file201'] ?? null,
            'guarantor' => (new EmployeeGuarantor($this->db))->getByEmployeeId($employee)['guarantor_letter'] ?? null,
            default => null,
        };
        if ($query !== null) {
            $stmt = $this->db->prepare($query);
            $stmt->execute([$employee, $id]);
            $file = $stmt->fetchColumn();
        }

        if (!$file) {
            return null;
        }
        $folder = match ($kind) {
            'image' => 'images',
            'evaluation' => 'efficiency',
            default => 'documents',
        };
        return ['folder' => $folder, 'file' => $file];
    }

    // Fetch related module history using the employee identity and stored scope.
    private function employeeRows(string $query, string $employee): array
    {
        $stmt = $this->db->prepare($query);
        $stmt->execute([$employee]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
