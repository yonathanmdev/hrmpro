<?php
namespace App\Models;
use PDO;

class ArchiveModel {
    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    public function canAttach(string $employee, string $organization, string $branch, bool $lock = false): bool
    {
        $sql = 'SELECT uuid FROM employees_table WHERE uuid = ? AND organization_id = ? AND branch_id = ? AND is_deleted <> 2';
        $stmt = $this->db->prepare($lock ? $sql . ' FOR UPDATE' : $sql);
        $stmt->execute([$employee, $organization, $branch]);
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();
        return $found;
    }

    public function canEditDocument(string $id, string $employee, bool $lock = false): bool
    {
        $sql = "SELECT id FROM employee_documents WHERE id = ? AND emp_id = ? AND owner_type = 'employee' AND is_deleted = 0";
        $stmt = $this->db->prepare($lock ? $sql . ' FOR UPDATE' : $sql);
        $stmt->execute([$id, $employee]);
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();
        return $found;
    }

    public function create(array $archiveData): bool
    {
        $sql = "INSERT INTO employee_documents 
                    (id, emp_id, owner_type, owner_id, entity_type, file_url, registered_by) 
                VALUES 
                    (?, ?, ?, ?, ?, ?, ?)";

        $this->db->beginTransaction();
        try {
            if (!$this->canAttach($archiveData['employee_id'], $archiveData['organization_id'], $archiveData['branch_id'], true)) {
                return false;
            }
            $stmt = $this->db->prepare($sql);
            $stmt->execute([
                $archiveData['id'],
                $archiveData['employee_id'],
                $archiveData['owner_type'],
                $archiveData['owner_id'],
                $archiveData['cert_type'],
                $archiveData['certificate_file'],
                $archiveData['registered_by']
            ]);
            return $this->db->commit();
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
        }
    }

    public function update(array $editData): bool
    {
        $this->db->beginTransaction();
        try {
            if (!$this->canAttach($editData['employee_id'], $editData['organization_id'], $editData['branch_id'], true)
                || !$this->canEditDocument($editData['id'], $editData['employee_id'], true)) {
                return false;
            }
            $stmt = $this->db->prepare('UPDATE employee_documents
                SET entity_type = ?, file_url = COALESCE(?, file_url), updated_by = ? WHERE id = ?');
            $stmt->execute([$editData['cert_type'], $editData['file_url'], $editData['updated_by'], $editData['id']]);
            return $this->db->commit();
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
        }
    }
}
