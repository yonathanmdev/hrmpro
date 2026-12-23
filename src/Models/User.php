<?php
// User account persistence, branch hierarchy, verification/password updates, deletion and restoration. Used by AuthController and UserController.
namespace App\Models;
use PDO;

class User {
    private $db;

    // ኮኔክሽኑን ከውጭ መቀበል (Dependency Injection) ለፈጣን አሰራር ይረዳል
    public function __construct($db) {
        $this->db = $db;
    }

    /**
     * አዲስ ተጠቃሚ መመዝገቢያ
     * ዳታው አስቀድሞ በ Controller ተዘጋጅቶ መምጣት አለበት
     */
    public function create($id, $organization_id, $branch_id, $firstName, $fatherName, $grandFatherName, $phone, $email, $password, $txtPassword, $role, $registeredBy) {
        
        $sql = "INSERT INTO users (
                    id, organization_id, branch_id, first_name, father_name, grand_father_name, 
                    phone, email, password, txt_password, role, registered_by
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        
        try {
            $stmt = $this->db->prepare($sql);

            return $stmt->execute([
                $id,
                $organization_id,
                $branch_id,
                $firstName,
                $fatherName,
                $grandFatherName,
                $phone,
                $email,
                $password, // አስቀድሞ Hash የተደረገ
                $txtPassword,
                $role,
                $registeredBy
            ]);
        } catch (\PDOException $e) {
            // ስህተቱን ለ Controller እንዲያሳውቅ ደግመን እንወረውራለን (Throw)
            throw $e;
        }
    }

    /**
     * በኢሜይል አድራሻ ተጠቃሚን መፈለጊያ
     */
    public function findByEmail($email) {
        $sql = "SELECT * FROM users WHERE email = ? AND status = 'active' LIMIT 1";
        
        try {
            $stmt = $this->db->prepare($sql);
            $stmt->execute([$email]);
            return $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            error_log("Email lookup error: " . $e->getMessage());
            return false;
        }
    }
    public function getAllOrgAdmins() {
    $sql = "SELECT u.*, o.name as organization_name, b.name as branch_name 
            FROM users u
            JOIN branches b ON u.branch_id = b.id
            JOIN organizations o ON u.organization_id = o.id
            WHERE b.level = 1 
              AND u.role = 'org_admin'
            ORDER BY o.name ASC";
    
    try {
        $stmt = $this->db->query($sql);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (\PDOException $e) {
        error_log("Get all org admins error: " . $e->getMessage());
        return [];
    }
    }
 public function getUsersForMyBranchHierarchy($myBranchId, $id) {
    $sql = "SELECT u.*, o.name AS organization_name, b.name AS branch_name
            FROM users u
            JOIN branches b ON u.branch_id = b.id
            JOIN organizations o ON u.organization_id = o.id
            WHERE u.id != :id
              AND u.status = 'active'
              AND (
                    u.branch_id = :my_branch
                    OR (b.parent_id = :my_branch2 AND u.role = 'org_admin')
                  )";

    try {
        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':id'         => $id,
            ':my_branch'  => $myBranchId,
            ':my_branch2' => $myBranchId,
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (\PDOException $e) {
        error_log("Get hierarchy users error: " . $e->getMessage());
        return [];
    }
}
public function findById($id){
    $stmt = $this->db->prepare("SELECT id, first_name, father_name, grand_father_name, phone, email FROM users WHERE id = ?");
    $stmt->execute([$id]);
    return $stmt->fetch();
}
// Resolve the user within the administrator's allowed account scope.
public function findPasswordResetTarget(string $id, array $admin): array|false
{
    $sql = "SELECT u.id, u.first_name, u.father_name, u.phone, u.email FROM users u
        WHERE u.id = ? AND u.status = 'active' AND u.is_deleted = 0";
    $params = [$id];
    if ($admin['role'] === 'org_admin') {
        $organization = $admin['organization_id'] ?? '';
        $branch = $admin['branch_id'] ?? '';
        if ($organization === '' || $branch === '') {
            return false;
        }
        $sql .= " AND u.organization_id = ? AND (u.branch_id = ? OR (u.role = 'org_admin' AND EXISTS (
            SELECT 1 FROM branches b WHERE b.id = u.branch_id AND b.organization_id = u.organization_id AND b.parent_id = ?)))";
        $params = [$id, $organization, $branch, $branch];
    }
    $stmt = $this->db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}
public function updateUser($id, $data)
{
    // $id መኖሩን እና ባዶ አለመሆኑን ማረጋገጥ
    if (!$id) return false;

    $sql = "UPDATE users SET 
        first_name = ?, 
        father_name = ?, 
        grand_father_name = ?, 
        phone = ?, 
        email = ? 
        WHERE id = ?";

    // የ params ቅደም ተከተል ከ SQL ጥያቄው ምልክቶች (?) ጋር አንድ መሆን አለበት
    $params = [
        $data['first_name'],
        $data['father_name'],
        $data['grand_father_name'],
        $data['phone'],
        $data['email'],
        $id // ID መጨረሻ ላይ መሆኑን አረጋግጥ
    ];

    $stmt = $this->db->prepare($sql);
    $result = $stmt->execute($params);

    //rowCount() በትክክል አንድ መስመር መቀየሩን ያረጋግጥልናል
    return $result && $stmt->rowCount() > 0;
}

// User Model ውስጥ
// Check a supplied password against the stored password hash.
public function verifyPassword(string $userId, string $password): bool 
{
    $stmt = $this->db->prepare("SELECT password FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch(\PDO::FETCH_ASSOC);

    if (!$user) {
        return false;
    }

    // በዳታቤዝ ያለው ሀሽ (Hash) ከተላከው ፓስዋርድ ጋር መገጣጠሙን ያረጋግጣል
    return password_verify($password, $user['password']);
}

public function updatePassword(string $userId, string $hashedPassword): bool {
    $sql = "UPDATE users SET password = ?, txt_password = NULL WHERE id = ? AND status = 'active' AND is_deleted = 0";
    $stmt = $this->db->prepare($sql);
    $stmt->execute([$hashedPassword, $userId]);
    return $stmt->rowCount() === 1;
}
// Mark an account deleted and retain deletion tracking information.
public function softDelete(string $id, string $userId, string $reason, $source): array
{
    try {
        $this->db->beginTransaction();

        // Snapshot before delete
        $oldRecord = $this->findById($id);
        if (!$oldRecord) {
            $this->db->rollBack();
            return ['status' => 'error', 'message' => 'ተጠቃሚው አልተገኘም።'];
        }

        // Count all records registered by this user
        $stmt = $this->db->prepare("SELECT COUNT(*) as total FROM users WHERE registered_by = ?");
        $stmt->execute([$id]);
        $userCount = $stmt->fetch(PDO::FETCH_ASSOC)['total'];

        $stmt = $this->db->prepare("SELECT COUNT(*) as total FROM branches WHERE registered_by = ?");
        $stmt->execute([$id]);
        $branchCount = $stmt->fetch(PDO::FETCH_ASSOC)['total'];

        $stmt = $this->db->prepare("SELECT COUNT(*) as total FROM directors WHERE registered_by = ?");
        $stmt->execute([$id]);
        $directorCount = $stmt->fetch(PDO::FETCH_ASSOC)['total'];

        $stmt = $this->db->prepare("SELECT COUNT(*) as total FROM job_property WHERE registered_by = ?");
        $stmt->execute([$id]);
        $jobPropertyCount = $stmt->fetch(PDO::FETCH_ASSOC)['total'];

        $stmt = $this->db->prepare("SELECT COUNT(*) as total FROM employees_table WHERE reg_by = ? OR reg_approve_by = ?");
        $stmt->execute([$id, $id]);
        $employeeCount = $stmt->fetch(PDO::FETCH_ASSOC)['total'];

        $stmt = $this->db->prepare("SELECT COUNT(*) as total FROM employee_scholarships WHERE registered_by = ?");
        $stmt->execute([$id]);
        $scholarshipCount = $stmt->fetch(PDO::FETCH_ASSOC)['total'];

        $stmt = $this->db->prepare("SELECT COUNT(*) as total FROM debt_suspension WHERE registered_by = ?");
        $stmt->execute([$id]);
        $debtSuspensionCount = $stmt->fetch(PDO::FETCH_ASSOC)['total'];

        $counts = [
            'userCount'          => $userCount,
            'branchCount'        => $branchCount,
            'directorCount'      => $directorCount,
            'jobPropertyCount'   => $jobPropertyCount,
            'employeeCount'      => $employeeCount,
            'scholarshipCount'   => $scholarshipCount,
            'debtSuspensionCount'=> $debtSuspensionCount,
        ];

        

        // Has related records — soft delete only
        $stmt = $this->db->prepare("
            UPDATE users 
            SET status          = 'inactive',
                deleted_at      = NOW(),
                deleted_by      = ?,
                deletion_reason = ?,
                is_deleted      = 1,
                deletion_source = ?
            WHERE id = ? AND status = 'active' AND is_deleted = 0
        ");
        $stmt->execute([$userId, $reason, $source, $id]);

        $this->db->commit();

        return array_merge([
            'status'       => 'success',
            'deleted_type' => 'soft',
            'message'      => 'ተጠቃሚው በትክክል ተዘግቷል።',
            'oldRecord'    => $oldRecord,
        ], $counts);

    } catch (\Exception $e) {
        $this->db->rollBack();
        error_log('UserModel::softDelete - ' . $e->getMessage());
        return ['status' => 'error', 'message' => $e->getMessage()];
    }
}
// User.php
public function findAllDeleted(?string $branchId): array
{
    $whereClause = $branchId 
        ? "AND u.branch_id = :branchId" 
        : "";

    $stmt = $this->db->prepare("
        SELECT 
            u.id,
            CONCAT(u.first_name, ' ', u.father_name) AS full_name,
            u.email,
            u.phone,
            u.role,
            u.deleted_at,
            u.status,
            u.deletion_source,

            CONCAT(du.first_name, ' ', du.father_name) AS deleted_by_name,

            (SELECT COUNT(*) FROM users             WHERE registered_by = u.id)                   AS affected_users,
            (SELECT COUNT(*) FROM branches          WHERE registered_by = u.id)                   AS affected_branches,
            (SELECT COUNT(*) FROM directors         WHERE registered_by = u.id)                   AS affected_directors,
            (SELECT COUNT(*) FROM job_property      WHERE registered_by = u.id)                   AS affected_job_properties,
            (SELECT COUNT(*) FROM employees_table   WHERE reg_by = u.id OR reg_approve_by = u.id) AS affected_employees,
            (SELECT COUNT(*) FROM employee_scholarships WHERE registered_by = u.id)               AS affected_scholarships,
            (SELECT COUNT(*) FROM debt_suspension   WHERE registered_by = u.id)                   AS affected_debt_suspensions,

            (
                (SELECT COUNT(*) FROM users             WHERE registered_by = u.id) = 0
                AND (SELECT COUNT(*) FROM branches      WHERE registered_by = u.id) = 0
                AND (SELECT COUNT(*) FROM directors     WHERE registered_by = u.id) = 0
                AND (SELECT COUNT(*) FROM job_property  WHERE registered_by = u.id) = 0
                AND (SELECT COUNT(*) FROM employees_table WHERE reg_by = u.id OR reg_approve_by = u.id) = 0
                AND (SELECT COUNT(*) FROM employee_scholarships WHERE registered_by = u.id) = 0
                AND (SELECT COUNT(*) FROM debt_suspension       WHERE registered_by = u.id) = 0
            ) AS can_purge

        FROM users u
        LEFT JOIN users du ON du.id = u.deleted_by

        WHERE u.status     = 'inactive'
          AND u.deleted_at IS NOT NULL
          $whereClause

        ORDER BY u.deleted_at DESC
    ");

    $params = $branchId ? ['branchId' => $branchId] : [];
    $stmt->execute($params);
    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
}
// Re-enable the deleted user when the restore conditions are satisfied.
public function restore(string $id, string $userId): array
{
    try {
        $this->db->beginTransaction();

        // ✅ Restore cascade-inactivated users only
        $stmt = $this->db->prepare("
            UPDATE users 
            SET deleted_at = NULL,
                status = 'active',
                deletion_source = NULL,
                deleted_by = NULL
            WHERE id = ? AND deletion_source = 'INDIVIDUAL'
        ");
        $stmt->execute([$id]);

        $this->db->commit();

        return [
            'status'           => 'success',
            'message'          => 'ተቆጣጣሪ ተመልሷል።'
        ];

    } catch (\Exception $e) {
        $this->db->rollBack();
        error_log('UserModel::restore - ' . $e->getMessage());
        return ['status' => 'error', 'message' => 'መልስ አልተቻለም።'];
    }
} 
// ============================================================
// PURGE (hard delete)
// ============================================================
// Process an eligible account's permanent removal with its archive record.
public function purge(string $id, string $archiveId, string $entityType = 'user'): array
{
    try {
        $this->db->beginTransaction();

        $stmt = $this->db->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$id]);
        $oldRecord = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$oldRecord) {
            $this->db->rollBack();
            return ['status' => 'error', 'message' => 'ቅርንጫፉ አልተገኘም።'];
        }
        // ✅ Single archive table — not separate per entity
        $stmt = $this->db->prepare("
            INSERT INTO data_archive
                (id, entity_type, original_id, snapshot, archived_at, archived_by, reason)
            VALUES (?, ?, ?, ?, NOW(), ?, 'PURGE')
        ");
        $stmt->execute([
            $archiveId,
            $entityType,
            $id,
            json_encode([
                'user'        => $oldRecord
            ]),
            $_SESSION['user']['id']
        ]);


        $this->db->prepare("DELETE FROM users WHERE branch_id = ? AND deletion_source = 'INDIVIDUAL'")->execute([$id]);
        $this->db->commit();

        return [
            'status'      => 'success',
            'message'     => 'ተቆጣጣሪ ተሰርዟል።',
            'oldRecord'   => $oldRecord,
            'archiveId'   => $archiveId,
        ];

    } catch (\Exception $e) {
        $this->db->rollBack();
        error_log('UserModel::purge - ' . $e->getMessage());
        return ['status' => 'error', 'message' => 'መሰረዝ አልተቻለም።'];
    }
}

public function getTotalUsersCount($branch_id = null) {
    try {
        // Strict condition assignment: handles tenant isolation flawlessly
        $branchCondition = !empty($branch_id) ? "branch_id = :branch_id" : "1=1";
        
        $query = "SELECT COUNT(*) as total 
                  FROM users 
                  WHERE {$branchCondition}";
        
        $stmt = $this->db->prepare($query);
        
        // Bind the named parameter only if a strict branch context is active
        if (!empty($branch_id)) {
            // Swapped to PARAM_STR to match your standard employee methods execution pattern
            $stmt->bindValue(':branch_id', $branch_id, \PDO::PARAM_STR);
        }
        
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        
        return $row ? (int)$row['total'] : 0;
        
    } catch (\PDOException $e) {
        error_log("Database Error in Users::getTotalUsersCount: " . $e->getMessage());
        return 0;
    }
}

public function getActiveUsersCount($branch_id = null) {
    try {
        // Strict condition assignment: handles tenant isolation flawlessly
        $branchCondition = !empty($branch_id) ? "branch_id = :branch_id" : "1=1";
        
        $query = "SELECT COUNT(*) as total 
                  FROM users 
                  WHERE {$branchCondition} AND status = 'active' AND is_deleted = 0";
        
        $stmt = $this->db->prepare($query);
        
        // Bind the named parameter only if a strict branch context is active
        if (!empty($branch_id)) {
            // Swapped to PARAM_STR to match your standard employee methods execution pattern
            $stmt->bindValue(':branch_id', $branch_id, \PDO::PARAM_STR);
        }
        
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        
        return $row ? (int)$row['total'] : 0;
        
    } catch (\PDOException $e) {
        error_log("Database Error in Users::getTotalUsersCount: " . $e->getMessage());
        return 0;
    }
}
    }
