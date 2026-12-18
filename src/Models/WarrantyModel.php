<?php
// Employee guarantee search, registration, documents, release and detail queries. WarrantyController prepares forms and letter data.

namespace App\Models;

use App\Helpers\AmharicNormalizer;
use PDO;
use Throwable;

class WarrantyModel
{
    private const ELIGIBLE_EMPLOYEE = "e.is_deleted IN (0, 3)
        AND e.status IN ('Active', 'On Leave', 'On Leave Pending', 'Study Leave', 'Study Leave Pending')";
    private const LETTER_TYPE = 'የዋስትና ደብዳቤ';
    private const RELEASE_TYPE = 'ዋስትና የተነሳበት';

    public function __construct(private PDO $db)
    {
    }

    public function getWarranties(string $organization, string $branch, string $status): array
    {
        $stmt = $this->db->prepare(
            "SELECT e.uuid, e.employee_id, e.first_name, e.father_name, e.g_father_name, e.sex,
                    jp.job_name, w.registered_by, w.id AS record_id, w.to_whom, w.the_person,
                    w.warranty_type, w.created_at AS warranty_created_at, w.status AS warranty_status
             FROM warranty w
             INNER JOIN employee_records e ON e.uuid = w.emp_id
             LEFT JOIN job_property jp ON jp.id = e.job_property_id
                AND jp.branch_id = e.branch_id AND jp.organization_id = e.organization_id
             WHERE e.organization_id = ? AND e.branch_id = ? AND e.is_deleted IN (0, 3)
                AND w.status = ? AND w.is_deleted = 0
             ORDER BY w.created_at DESC, w.id DESC"
        );
        $stmt->execute([$organization, $branch, $status]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Search eligible employees by name or identifier inside the caller's branch.
    public function autoSearch(string $term, string $organization, string $branch): array
    {
        $term = trim(preg_replace('/[\s፡]+/u', ' ', $term) ?? '');
        if ($term === '') {
            return [];
        }
        $escapeLike = static fn (string $value): string => strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']);
        $name = $escapeLike($term);
        $normalized = $escapeLike(AmharicNormalizer::normalize($term));
        $stmt = $this->db->prepare(
            "SELECT e.uuid, e.first_name, e.father_name, e.g_father_name, e.employee_id, e.employee_image, e.status,
                    EXISTS (SELECT 1 FROM debt_suspension d
                            WHERE d.emp_id = e.uuid AND d.status <> 'cleared' AND d.is_deleted = 0) AS has_open_debt
             FROM employees_table e
             WHERE e.organization_id = ? AND e.branch_id = ? AND " . self::ELIGIBLE_EMPLOYEE . "
               AND (e.full_name_normalized LIKE ? ESCAPE '!'
                    OR CONCAT_WS(' ', e.first_name, e.father_name, e.g_father_name) LIKE ? ESCAPE '!'
                    OR e.employee_id LIKE ? ESCAPE '!')
             ORDER BY CASE WHEN e.employee_id = ? THEN 0 WHEN e.first_name LIKE ? ESCAPE '!' THEN 1 ELSE 2 END,
                e.first_name, e.father_name, e.g_father_name, e.uuid
             LIMIT 10"
        );
        $stmt->execute([$organization, $branch, "%{$normalized}%", "%{$name}%", "%{$name}%", $term, "{$name}%"]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Save the selected employee's guarantee record and metadata.
    public function saveWarrantyData(array $data, string $organization, string $branch): bool
    {
        $this->db->beginTransaction();
        try {
            $employee = $this->db->prepare(
                "SELECT e.uuid FROM employees_table e
                 WHERE e.uuid = ? AND e.organization_id = ? AND e.branch_id = ? AND "
                . self::ELIGIBLE_EMPLOYEE . " FOR UPDATE"
            );
            $employee->execute([$data['emp_id'], $organization, $branch]);
            $found = $employee->fetchColumn();
            $employee->closeCursor();
            if ($found === false) {
                $this->db->rollBack();
                return false;
            }

            $stmt = $this->db->prepare(
                'INSERT INTO warranty (id, emp_id, to_whom, the_person, warranty_type, registered_by) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$data['id'], $data['emp_id'], $data['to_whom'], $data['the_person'],
                $data['warranty_type'], $data['registered_by']]);
            $this->insertDocument($data['document_id'], $data['emp_id'], $data['id'],
                self::LETTER_TYPE, null, $data['registered_by']);
            $this->db->commit();
            return true;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    public function getWarrantyDetails(string $id, string $organization, string $branch, ?string $employee = null, bool $includeEmployeeHistory = false): array|false
    {
        $criteria = '';
        $params = [self::LETTER_TYPE, $id, $organization, $branch];
        if ($employee !== null) {
            $criteria = ' AND e.uuid = ?';
            $params[] = $employee;
        }
        // The scoped dossier can reproduce a historical warranty for a deleted employee.
        // Existing warranty screens continue to use the normal eligible-employee condition.
        $eligibility = $includeEmployeeHistory && $employee !== null ? '' : ' AND e.is_deleted IN (0, 3)';
        $stmt = $this->db->prepare(
            "SELECT w.*, EXISTS (
                 SELECT 1 FROM warranty prior
                 INNER JOIN employee_documents d ON d.owner_id = prior.id AND d.emp_id = prior.emp_id
                 WHERE prior.emp_id = w.emp_id AND prior.created_at < w.created_at AND prior.is_deleted = 0
                   AND d.owner_type = 'WARRANTY' AND d.entity_type = ? AND d.is_deleted = 0
                   AND d.file_url IS NOT NULL AND d.file_url <> ''
             ) AS has_prior_warranty
             FROM warranty w
             INNER JOIN employee_records e ON e.uuid = w.emp_id
             WHERE w.id = ? AND e.organization_id = ? AND e.branch_id = ?{$eligibility}
                AND w.is_deleted = 0{$criteria}"
        );
        $stmt->execute($params);
        $record = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$record) {
            return false;
        }
        return $this->withDocuments($record);
    }

    public function getEmployee(string $id, string $organization, string $branch): array|false
    {
        $stmt = $this->db->prepare(
            "SELECT e.*, jp.job_name, jp.salary, jp.dereja, jp.job_identifier_no
             FROM employee_records e
             LEFT JOIN job_property jp ON jp.id = e.job_property_id
                 AND jp.branch_id = e.branch_id AND jp.organization_id = e.organization_id
             WHERE e.uuid = ? AND e.organization_id = ? AND e.branch_id = ? AND e.is_deleted IN (0, 3)"
        );
        $stmt->execute([$id, $organization, $branch]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getBranch(string $organization, string $branch): array|false
    {
        $stmt = $this->db->prepare(
            'SELECT name, alt_name, phone_number, postal_code, logo_url FROM branches WHERE organization_id = ? AND id = ?'
        );
        $stmt->execute([$organization, $branch]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    // Save a supporting warranty or release document and update the corresponding record status.
    public function attachDocument(
        string $id,
        string $employee,
        string $organization,
        string $branch,
        string $actor,
        string $file,
        string $documentId,
        bool $release
    ): array|false {
        $from = $release ? 'active' : 'pending';
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                'SELECT * FROM warranty WHERE id = ? AND emp_id = ? AND status = ? AND is_deleted = 0 FOR UPDATE'
            );
            $stmt->execute([$id, $employee, $from]);
            $record = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!$record || !$this->getEmployee($employee, $organization, $branch)) {
                $this->db->rollBack();
                return false;
            }
            $previous = $this->withDocuments($record);
            if ($release) {
                $this->insertDocument($documentId, $employee, $id, self::RELEASE_TYPE, $file, $actor);
                $stmt = $this->db->prepare(
                    "UPDATE warranty SET status = 'cleared', cleared_by = ?, cleared_at = CURRENT_TIMESTAMP,
                        updated_by = ? WHERE id = ?"
                );
                $stmt->execute([$actor, $actor, $id]);
            } else {
                if ($previous['document_id'] !== null) {
                    $stmt = $this->db->prepare('UPDATE employee_documents SET file_url = ?, updated_by = ? WHERE id = ?');
                    $stmt->execute([$file, $actor, $previous['document_id']]);
                } else {
                    $this->insertDocument($documentId, $employee, $id, self::LETTER_TYPE, $file, $actor);
                }
                $stmt = $this->db->prepare("UPDATE warranty SET status = 'active', updated_by = ? WHERE id = ?");
                $stmt->execute([$actor, $id]);
            }
            $this->db->commit();
            return [
                'oldRecord' => $previous,
                'newRecord' => ['status' => $release ? 'cleared' : 'active', 'file_url' => $file, 'updated_by' => $actor],
            ];
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    // Add linked warranty document information to the detail/letter record.
    private function withDocuments(array $record): array
    {
        $stmt = $this->db->prepare(
            "SELECT id, file_url, updated_at FROM employee_documents
             WHERE owner_type = 'WARRANTY' AND owner_id = ? AND emp_id = ? AND entity_type = ? AND is_deleted = 0
             ORDER BY (file_url IS NOT NULL AND file_url <> '') DESC, created_at DESC, id DESC LIMIT 1"
        );
        $stmt->execute([$record['id'], $record['emp_id'], self::LETTER_TYPE]);
        $letter = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $stmt->execute([$record['id'], $record['emp_id'], self::RELEASE_TYPE]);
        $release = $stmt->fetch(PDO::FETCH_ASSOC);
        return $record + [
            'document_id' => $letter['id'] ?? null,
            'file_url' => $letter['file_url'] ?? null,
            'file_attached_at' => !empty($letter['file_url']) ? $letter['updated_at'] : null,
            'release_file_url' => $release['file_url'] ?? null,
        ];
    }

    private function insertDocument(string $id, string $employee, string $warranty, string $type, ?string $file, string $actor): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO employee_documents (id, emp_id, owner_type, owner_id, entity_type, file_url, registered_by)
             VALUES (?, ?, 'WARRANTY', ?, ?, ?, ?)"
        );
        $stmt->execute([$id, $employee, $warranty, $type, $file, $actor]);
    }
}
