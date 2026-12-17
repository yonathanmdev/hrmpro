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

// Define discipline values as a constant for easy reference
private const DISCIPLINE_VALUES = [
    'የጽሁፍ ማስጠንቀቂያ የተሰጣቸው',
    'እስከ 15 ቀን የሚደርስ የደመወዝ ቅጣት የተቀጡ',
    'እስከ 3 ወር የሚደርስ የደመወዝ ቅጣት የተቀጡ',
    'እስከ 2 ዓመት ለሚደርስ ጊዜ ከደረጃና ከደመወዝ ዝቅ የተደረጉ',
];

public function updateDisciplineIfNeeded(string $employeeUuid, string $certType): bool {
    if (!in_array($certType, self::DISCIPLINE_VALUES)) {
        return false; // Not a discipline type, skip
    }

    $sql = "UPDATE employees_table SET displin_situation = ? WHERE uuid = ?";
    $stmt = $this->db->prepare($sql);
    return $stmt->execute([$certType, $employeeUuid]);
}
public function findById(string $id) {
    $sql = "SELECT * FROM employee_documents WHERE id = ? ";
    $stmt = $this->db->prepare($sql);
    $stmt->execute([$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}
public function deleteRecord(string $id, string $employeeId, string $userId, string $reason, string $deletionSource): array
{
    try {
        $this->db->beginTransaction();

        $oldRecord = $this->findById($id);
        if (!$oldRecord) {
            $this->db->rollBack();
            return ['status' => 'error', 'message' => 'አልተገኘም።'];
        }

        // ✅ Get employee UUID from oldRecord
        $empId = $oldRecord['emp_id'] ?? null; // ← adjust key to match your column name

        if (!$empId) {
            $this->db->rollBack();
            return ['status' => 'error', 'message' => 'የሰራተኛ መለያ አልተገኘም።'];
        }


        // Delete attached documents
        $stmt = $this->db->prepare(
            "UPDATE employee_documents SET
                is_deleted      = 1
             WHERE id   = ?
             AND   is_deleted = 0"
        );
        $stmt->execute([$id]);
        $deletedDocumentCount = $stmt->rowCount();

        // ✅ Update employee status back to Active
        $stmt = $this->db->prepare(
            "UPDATE employees_table SET
                displin_situation      = 'ምንም የቅጣት ሪኮርድ የሌለባቸው',
                updated_by  = ?
             WHERE uuid        = ?"
        );
        $stmt->execute([$userId, $empId]);

        $this->db->commit();

        return [
            'status'               => 'success',
            'deleted_type'         => 'soft',
            'message'              => 'በትክክል ተሰርዟል።',
            'oldRecord'            => $oldRecord,
            'deletedDocumentCount' => $deletedDocumentCount,
        ];

    } catch (\Exception $e) {
        $this->db->rollBack();
        error_log('ScholarshipModel::deleteRecord - ' . $e->getMessage());
        return ['status' => 'error', 'message' => 'ስህተት ተፈጥሯል፤ እባክዎ በድጋሚ ይሞክሩ።'];
    }
}
}
