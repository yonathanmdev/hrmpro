<?php
// Update existing employee/separation assignment date storage and reconciliation used by ExperienceModel and EmployeeSeparation.

use App\Config\Database;
use App\Helpers\EthiopianDateHelper;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

final class EmployeeAssignmentDateMigration
{
    public function __construct(private PDO $db)
    {
    }

    public function run(): array
    {
        $employees = $this->db->query("SELECT DISTINCT e.uuid FROM employees_table e
            JOIN employee_separations s ON s.employee_uuid = e.uuid AND s.organization_id = e.organization_id
                AND s.branch_id = e.branch_id
            WHERE e.is_deleted = 0 AND s.status = 'completed' AND s.movement = 'internal'
            ORDER BY e.uuid")->fetchAll(PDO::FETCH_COLUMN);
        $updated = 0;
        $skipped = 0;
        foreach ($employees as $uuid) {
            $this->db->beginTransaction();
            try {
                $changed = $this->migrateEmployee($uuid);
                $this->db->commit();
                $updated += (int) ($changed === true);
                $skipped += (int) ($changed === null);
            } catch (Throwable $error) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                throw $error;
            }
        }
        return compact('updated', 'skipped');
    }

    private function migrateEmployee(string $uuid): ?bool
    {
        $employee = $this->db->prepare('SELECT organization_id, branch_id, job_property_id, date_of_employed
            FROM employees_table WHERE uuid = ? AND is_deleted = 0 FOR UPDATE');
        $employee->execute([$uuid]);
        $live = $employee->fetch(PDO::FETCH_ASSOC);
        $employee->closeCursor();
        if (!$live) {
            return null;
        }

        $history = $this->db->prepare("SELECT id, hire_date, assignment_start_date, effective_date, experience_id,
                old_position_id, target_position_id, old_position_name, organization_name, branch_name
            FROM employee_separations WHERE employee_uuid = ? AND organization_id = ? AND branch_id = ?
                AND status = 'completed' AND movement = 'internal'
            ORDER BY effective_date, registered_date, id FOR UPDATE");
        $history->execute([$uuid, $live['organization_id'], $live['branch_id']]);
        $movements = $history->fetchAll(PDO::FETCH_ASSOC);
        if (!$movements) {
            return null;
        }
        $hire = $movements[0]['hire_date'];
        $latest = $movements[count($movements) - 1];
        if ($live['job_property_id'] !== $latest['target_position_id']
            || !in_array($live['date_of_employed'], [$hire, $latest['effective_date']], true)) {
            return null;
        }

        $expectedStart = $hire;
        $expectedPosition = $movements[0]['old_position_id'];
        $updates = [];
        $seenExperiences = [];
        foreach ($movements as $movement) {
            $effective = EthiopianDateHelper::parseGregorianDate($movement['effective_date']);
            if (!$effective || !EthiopianDateHelper::parseGregorianDate($expectedStart) || $expectedStart >= $movement['effective_date']
                || $movement['hire_date'] !== $hire || $movement['old_position_id'] !== $expectedPosition
                || !$movement['experience_id'] || isset($seenExperiences[$movement['experience_id']])) {
                return null;
            }
            $end = $effective->modify('-1 day')->format('Y-m-d');
            $experience = $this->linkedExperience($uuid, $movement['experience_id']);
            if (!$experience || (int) $experience['is_deleted'] !== 0 || $experience['job_title'] !== $movement['old_position_name']
                || !in_array($experience['company_name'], [$movement['organization_name'], $movement['branch_name']], true)
                || !in_array($experience['start_date'], [$movement['assignment_start_date'], $expectedStart], true)
                || $experience['end_date'] !== $end) {
                return null;
            }
            if ($experience['start_date'] !== $expectedStart || $movement['assignment_start_date'] !== $expectedStart) {
                if ($experience['start_date'] !== $expectedStart && $this->hasAssignmentKeyConflict($uuid, $experience, $expectedStart)) {
                    return null;
                }
                $updates[] = [$movement['id'], $experience, $expectedStart];
            }
            $expectedPosition = $movement['target_position_id'];
            $expectedStart = $movement['effective_date'];
            $seenExperiences[$movement['experience_id']] = true;
        }

        if (!$updates && $live['date_of_employed'] === $expectedStart) {
            return false;
        }
        if ($this->hasActiveOverlap($uuid, $live['organization_id'], $expectedStart)) {
            return null;
        }

        $setHistoryDate = $this->db->prepare('UPDATE employee_experiences SET start_date = ?, assignment_experience = 1 WHERE id = ?');
        $setSnapshotDate = $this->db->prepare('UPDATE employee_separations SET assignment_start_date = ? WHERE id = ?');
        foreach ($updates as [$movementId, $experience, $start]) {
            if ($experience['start_date'] !== $start) {
                $setHistoryDate->execute([$start, $experience['id']]);
            }
            $setSnapshotDate->execute([$start, $movementId]);
        }
        if ($live['date_of_employed'] !== $expectedStart) {
            $this->db->prepare('UPDATE employees_table SET date_of_employed = ? WHERE uuid = ?')->execute([$expectedStart, $uuid]);
        }
        return true;
    }

    private function linkedExperience(string $employee, string $id): array|false
    {
        $stmt = $this->db->prepare('SELECT id, company_name, job_title, start_date, end_date, is_deleted
            FROM employee_experiences WHERE employee_uuid = ? AND id = ? FOR UPDATE');
        $stmt->execute([$employee, $id]);
        $record = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $record;
    }

    private function hasAssignmentKeyConflict(string $employee, array $experience, string $start): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM employee_experiences WHERE employee_uuid = ? AND company_name = ?
            AND start_date = ? AND assignment_experience = 1 AND id <> ? FOR UPDATE');
        $stmt->execute([$employee, $experience['company_name'], $start, $experience['id']]);
        $exists = (bool) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $exists;
    }

    private function hasActiveOverlap(string $employee, string $organization, string $start): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM employee_experiences x
            WHERE x.employee_uuid = ? AND x.is_deleted = 0 AND x.end_date >= ?
            AND EXISTS (SELECT 1 FROM employee_separations s WHERE s.employee_uuid = x.employee_uuid
                AND s.organization_id = ? AND s.movement = 'internal' AND s.status = 'completed'
                AND (s.experience_id = x.id OR x.company_name IN (s.organization_name, s.branch_name)))
            LIMIT 1 FOR UPDATE");
        $stmt->execute([$employee, $start, $organization]);
        $exists = (bool) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $exists;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require dirname(__DIR__) . '/vendor/autoload.php';
    Dotenv\Dotenv::createImmutable(dirname(__DIR__))->load();
    $result = (new EmployeeAssignmentDateMigration(Database::getConnection()))->run();
    echo "Employee assignment dates migrated. Updated: {$result['updated']}. Skipped: {$result['skipped']}." . PHP_EOL;
}
