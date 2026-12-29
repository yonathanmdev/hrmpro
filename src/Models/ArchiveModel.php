<?php
// Persists employee document archive metadata for ArchiveController and scholarship/archive views.
namespace App\Models;
use PDO;

class ArchiveModel {
    private const DISCIPLINE_VALUES = [
        'የጽሁፍ ማስጠንቀቂያ የተሰጣቸው',
        'እስከ 15 ቀን የሚደርስ የደመወዝ ቅጣት የተቀጡ',
        'እስከ 3 ወር የሚደርስ የደመወዝ ቅጣት የተቀጡ',
        'እስከ 2 ዓመት ለሚደርስ ጊዜ ከደረጃና ከደመወዝ ዝቅ የተደረጉ',
    ];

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
            $this->updateDisciplineIfNeeded($archiveData['employee_id'], $archiveData['cert_type']);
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
            $this->updateDisciplineIfNeeded($editData['employee_id'], $editData['cert_type']);
            return $this->db->commit();
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
        }
    }
    private function updateDisciplineIfNeeded(string $employee, string $certType): void
    {
        if (in_array($certType, self::DISCIPLINE_VALUES, true)) {
            $stmt = $this->db->prepare('UPDATE employees_table SET displin_situation = ? WHERE uuid = ?');
            $stmt->execute([$certType, $employee]);
        }
    }

    public function deleteRecord(string $id, string $employee, string $organization, string $branch, string $actor): array
    {
        $this->db->beginTransaction();
        try {
            if (!$this->canAttach($employee, $organization, $branch, true)) {
                return ['status' => 'error', 'message' => 'የሰራተኛ መዝገቡ አልተገኘም።'];
            }
            $stmt = $this->db->prepare("SELECT * FROM employee_documents
                WHERE id = ? AND emp_id = ? AND owner_type = 'employee' AND is_deleted = 0 FOR UPDATE");
            $stmt->execute([$id, $employee]);
            $oldRecord = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!$oldRecord) {
                return ['status' => 'error', 'message' => 'ሰነዱ አልተገኘም።'];
            }

            $stmt = $this->db->prepare('UPDATE employee_documents SET is_deleted = 1 WHERE id = ?');
            $stmt->execute([$id]);
            if (in_array($oldRecord['entity_type'], self::DISCIPLINE_VALUES, true)) {
                $stmt = $this->db->prepare("UPDATE employees_table
                    SET displin_situation = 'ምንም የቅጣት ሪኮርድ የሌለባቸው', updated_by = ?
                    WHERE uuid = ? AND displin_situation = ?");
                $stmt->execute([$actor, $employee, $oldRecord['entity_type']]);
            }
            $this->db->commit();
            return [
                'status' => 'success', 'deleted_type' => 'soft', 'message' => 'በትክክል ተሰርዟል።',
                'oldRecord' => $oldRecord, 'deletedDocumentCount' => 1,
            ];
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
        }
    }
}
