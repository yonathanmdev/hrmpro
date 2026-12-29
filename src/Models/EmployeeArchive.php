<?php
// Move employee records from active storage into a separation archive and restore them during reversal. EmployeeSeparation orchestrates the transaction.

namespace App\Models;

use DomainException;
use LogicException;
use PDO;
use PDOException;

class EmployeeArchive
{
    public function __construct(private PDO $db)
    {
    }

    // Copy employee details into the separation archive and complete the move while related records retain their identity.
    public function moveEmployee(string $uuid, string $separationId): void
    {
        if (!$this->db->inTransaction()) {
            throw new LogicException('Employee archival requires a transaction.');
        }

        // A new FK to the live table could otherwise delete linked records when this row leaves it.
        $liveReferences = $this->db->query("SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
            WHERE REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'employees_table' LIMIT 1");
        if ($liveReferences->fetchColumn()) {
            throw new DomainException('archive_schema_not_ready');
        }
        $liveReferences->closeCursor();

        $identifiers = $this->writableColumns();
        $destination = implode(', ', $identifiers);
        $source = implode(', ', array_map(static fn (string $identifier): string => 'e.' . $identifier, $identifiers));

        $copy = $this->db->prepare("INSERT INTO employee_separation_archive ({$destination}, separation_id, archived_at)
            SELECT {$source}, s.id, CURRENT_TIMESTAMP FROM employees_table e
            INNER JOIN employee_separations s ON s.employee_uuid = e.uuid AND s.organization_id = e.organization_id
                AND s.branch_id = e.branch_id AND s.movement = 'external' AND s.status IN ('pending', 'approved')
            WHERE e.uuid = :uuid AND s.id = :separationId");
        $copy->execute(compact('uuid', 'separationId'));
        if ($copy->rowCount() !== 1) {
            throw new DomainException('employee_changed');
        }

        $remove = $this->db->prepare('DELETE FROM employees_table WHERE uuid = ?');
        $remove->execute([$uuid]);
        if ($remove->rowCount() !== 1) {
            throw new DomainException('employee_changed');
        }
    }

    // Move the archived employee back to the active employee table and restore associated assignment information.
    public function restoreEmployee(string $uuid, string $separationId): void
    {
        if (!$this->db->inTransaction()) {
            throw new LogicException('Employee restoration requires a transaction.');
        }

        $identifiers = $this->writableColumns();
        $destination = implode(', ', $identifiers);
        $source = implode(', ', array_map(static fn (string $identifier): string =>
            $identifier === '`status`' ? "'Active'" : 'a.' . $identifier, $identifiers));

        $copy = $this->db->prepare("INSERT INTO employees_table ({$destination})
            SELECT {$source} FROM employee_separation_archive a
            INNER JOIN employee_separations s ON s.id = a.separation_id AND s.employee_uuid = a.uuid
                AND s.organization_id = a.organization_id AND s.branch_id = a.branch_id
                AND s.old_position_id = a.job_property_id AND s.movement = 'external' AND s.status = 'approved'
            WHERE a.uuid = :uuid AND a.separation_id = :separationId AND a.is_deleted IN (0, 3)
                AND a.status IN ('Active', 'inactive')");

        $permit = $this->db->prepare('SET @hrm_archive_restore_uuid = ?, @hrm_archive_restore_separation = ?');
        try {
            $permit->execute([$uuid, $separationId]);
            $copy->execute(compact('uuid', 'separationId'));
            if ($copy->rowCount() !== 1) {
                throw new DomainException('employee_changed');
            }
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new DomainException('employee_restore_conflict', previous: $error);
            }
            throw $error;
        } finally {
            $this->db->exec('SET @hrm_archive_restore_uuid = NULL, @hrm_archive_restore_separation = NULL');
        }

        $remove = $this->db->prepare('DELETE FROM employee_separation_archive WHERE uuid = ? AND separation_id = ?');
        $remove->execute([$uuid, $separationId]);
        if ($remove->rowCount() !== 1) {
            throw new DomainException('employee_changed');
        }
    }

    // Find matching writable table columns for transferring records across archive and live tables.
    private function writableColumns(): array
    {
        $columns = $this->db->query('SHOW COLUMNS FROM employees_table')->fetchAll(PDO::FETCH_ASSOC);
        $writable = array_filter($columns, static fn (array $column): bool =>
            !preg_match('/(?:VIRTUAL|STORED) GENERATED/i', $column['Extra']));
        return array_map(static fn (array $column): string => '`' . str_replace('`', '``', $column['Field']) . '`', $writable);
    }
}
