<?php
// Introduce shared employee identities, archived employee storage and related foreign-key references so records remain connected after separation.

use App\Config\Database;
use App\Models\EmployeeArchive;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

final class EmployeeSeparationArchiveMigration
{
    private string $schema;

    public function __construct(private PDO $db)
    {
        $this->schema = (string) $db->query('SELECT DATABASE()')->fetchColumn();
    }

    public function run(): int
    {
        $lock = hash('sha256', $this->schema . ':employee-separation-archive');
        $lockQuery = $this->db->prepare('SELECT GET_LOCK(?, 10)');
        $lockQuery->execute([$lock]);
        if ((int) $lockQuery->fetchColumn() !== 1) {
            throw new RuntimeException('Another employee archive migration holds the database lock.');
        }
        $lockQuery->closeCursor();

        try {
            $employees = $this->columns('employees_table');
            $separations = $this->columns('employee_separations');
            if (!isset($employees['uuid'], $employees['employee_id'], $separations['id'])) {
                throw new RuntimeException('Install the employee and separation tables before adding the archive.');
            }
            $inbound = $this->employeeReferences(true);
            $outbound = $this->employeeReferences(false);
            $this->createIdentityRegistry($employees);
            $this->createArchive($separations['id'], $outbound);
            $this->reconnectHistory($inbound);

            $columnList = implode(', ', array_map($this->identifier(...), array_keys($employees)));
            $this->db->exec("CREATE OR REPLACE SQL SECURITY INVOKER VIEW employee_records AS
                SELECT $columnList FROM employees_table
                UNION ALL
                SELECT $columnList FROM employee_separation_archive");
            return $this->migrateApprovedExternalRecords();
        } finally {
            $release = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lock]);
        }
    }

    private function columns(string $table): array
    {
        $stmt = $this->db->prepare('SELECT COLUMN_NAME, COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION');
        $stmt->execute([$this->schema, $table]);
        return $stmt->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    }

    private function createIdentityRegistry(array $employeeColumns): void
    {
        $uuid = $this->characterColumn($employeeColumns['uuid']);
        $employeeId = $this->characterColumn($employeeColumns['employee_id']);
        $this->db->exec("CREATE TABLE IF NOT EXISTS employee_identities (
            uuid $uuid NOT NULL PRIMARY KEY, employee_id $employeeId NOT NULL UNIQUE
        ) ENGINE=InnoDB");

        $this->ensureTrigger('employee_identity_register', 'BEFORE INSERT ON employees_table FOR EACH ROW
            INSERT INTO employee_identities (uuid, employee_id) VALUES (NEW.uuid, NEW.employee_id)');
        $this->ensureTrigger('employee_identity_sync_code', 'BEFORE UPDATE ON employees_table FOR EACH ROW
            BEGIN
                IF NOT (BINARY NEW.uuid <=> BINARY OLD.uuid) THEN
                    SIGNAL SQLSTATE \'23000\' SET MESSAGE_TEXT = \'Employee UUID cannot be changed\';
                END IF;
                IF NOT (NEW.employee_id <=> OLD.employee_id) THEN
                    UPDATE employee_identities SET employee_id = NEW.employee_id WHERE uuid = OLD.uuid;
                END IF;
            END');

        $this->db->exec('INSERT INTO employee_identities (uuid, employee_id)
            SELECT e.uuid, e.employee_id FROM employees_table e
            LEFT JOIN employee_identities i ON i.uuid = e.uuid WHERE i.uuid IS NULL
            ON DUPLICATE KEY UPDATE uuid = employee_identities.uuid');
        $identityMismatch = $this->db->query('SELECT COUNT(*) FROM employees_table e
            LEFT JOIN employee_identities i ON i.uuid = e.uuid
            WHERE i.uuid IS NULL OR i.employee_id <> e.employee_id')->fetchColumn();
        if ((int) $identityMismatch !== 0) {
            throw new RuntimeException('Employee identity registry has codes that do not match the live employee records.');
        }

        $this->ensureForeignKey('employees_table', 'live_employee_identity_fk', 'uuid', 'employee_identities', 'uuid');
    }

    private function createArchive(array $separationId, array $metadataReferences): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS employee_separation_archive LIKE employees_table');
        $columns = $this->columns('employee_separation_archive');
        if (!isset($columns['separation_id'])) {
            $id = $this->characterColumn($separationId);
            $this->db->exec("ALTER TABLE employee_separation_archive ADD COLUMN separation_id $id NOT NULL UNIQUE");
        }
        if (!isset($columns['archived_at'])) {
            $this->db->exec('ALTER TABLE employee_separation_archive ADD COLUMN archived_at DATETIME NOT NULL');
        }
        $this->ensureForeignKey('employee_separation_archive', 'archived_employee_identity_fk', 'uuid', 'employee_identities', 'uuid');
        $this->ensureForeignKey('employee_separation_archive', 'archived_employee_separation_fk', 'separation_id', 'employee_separations', 'id');
        foreach ($metadataReferences as $reference) {
            if ($reference['REFERENCED_TABLE_NAME'] === 'employee_identities') {
                continue;
            }
            $name = 'archived_employee_' . substr(hash('sha256', $reference['CONSTRAINT_NAME']), 0, 24);
            $deleteRule = in_array($reference['DELETE_RULE'], ['RESTRICT', 'NO ACTION'], true) ? $reference['DELETE_RULE'] : 'RESTRICT';
            $this->ensureForeignKey('employee_separation_archive', $name, $reference['COLUMN_NAME'],
                $reference['REFERENCED_TABLE_NAME'], $reference['REFERENCED_COLUMN_NAME'], $reference['UPDATE_RULE'], $deleteRule);
        }
    }

    private function employeeReferences(bool $inbound): array
    {
        $scope = $inbound ? "REFERENCED_TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME = 'employees_table'"
            : "TABLE_SCHEMA = ? AND TABLE_NAME = 'employees_table' AND REFERENCED_TABLE_NAME IS NOT NULL";
        $query = $this->db->prepare("SELECT TABLE_SCHEMA, TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME,
                REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME, ORDINAL_POSITION
            FROM information_schema.KEY_COLUMN_USAGE WHERE $scope ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION");
        $query->execute([$this->schema]);
        $references = $query->fetchAll(PDO::FETCH_ASSOC);
        $ruleQuery = $this->db->prepare('SELECT UPDATE_RULE, DELETE_RULE
            FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ?
              AND UNIQUE_CONSTRAINT_SCHEMA = ? AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?');
        $rules = ['CASCADE', 'RESTRICT', 'NO ACTION', 'SET NULL'];
        foreach ($references as &$reference) {
            if ($reference['TABLE_SCHEMA'] !== $this->schema || $reference['REFERENCED_TABLE_SCHEMA'] !== $this->schema
                || (int) $reference['ORDINAL_POSITION'] !== 1 || ($inbound && $reference['REFERENCED_COLUMN_NAME'] !== 'uuid')) {
                throw new RuntimeException('An employee foreign key uses a different database or an unsupported key.');
            }
            $ruleQuery->execute([$this->schema, $this->schema, $reference['TABLE_NAME'], $reference['CONSTRAINT_NAME']]);
            $actions = $ruleQuery->fetch(PDO::FETCH_ASSOC);
            $ruleQuery->closeCursor();
            if (!$actions || !in_array($actions['UPDATE_RULE'], $rules, true) || !in_array($actions['DELETE_RULE'], $rules, true)) {
                throw new RuntimeException('Could not determine the original employee foreign key rules.');
            }
            $reference += $actions;
        }
        return $references;
    }

    private function reconnectHistory(array $references): void
    {
        foreach ($references as $reference) {
            $table = $this->identifier($reference['TABLE_NAME']);
            $oldName = $this->identifier($reference['CONSTRAINT_NAME']);
            $column = $this->identifier($reference['COLUMN_NAME']);
            $suffix = substr(hash('sha256', $table . '.' . $oldName), 0, 24);
            $newName = 'employee_identity_' . $suffix;
            // Existing debt and warranty workflows can add completion files to a former employee's record.
            if ($reference['TABLE_NAME'] !== 'employee_documents') {
                $this->guardLiveEmployeeReference($table, $column, $suffix);
            }
            $this->db->exec("ALTER TABLE $table DROP FOREIGN KEY $oldName,
                ADD CONSTRAINT $newName FOREIGN KEY ($column) REFERENCES employee_identities (uuid)
                ON UPDATE {$reference['UPDATE_RULE']} ON DELETE {$reference['DELETE_RULE']}");
        }
    }

    private function guardLiveEmployeeReference(string $table, string $column, string $suffix): void
    {
        $noLiveEmployee = "NEW.$column IS NOT NULL AND
            (SELECT uuid FROM employees_table WHERE uuid = NEW.$column LOCK IN SHARE MODE) IS NULL";
        $reject = "SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = 'Employee is no longer in the current employee records'";
        $this->ensureTrigger('live_employee_insert_' . $suffix, "BEFORE INSERT ON $table FOR EACH ROW
            BEGIN
                IF $noLiveEmployee THEN $reject; END IF;
            END");
        $this->ensureTrigger('live_employee_update_' . $suffix, "BEFORE UPDATE ON $table FOR EACH ROW
            BEGIN
                IF NOT (NEW.$column <=> OLD.$column) AND $noLiveEmployee THEN $reject; END IF;
            END");
    }

    private function migrateApprovedExternalRecords(): int
    {
        $candidates = $this->db->query("SELECT DISTINCT e.uuid FROM employees_table e
            INNER JOIN employee_separations s ON s.employee_uuid = e.uuid
            WHERE s.movement = 'external' AND s.status = 'approved' AND e.status = 'inactive' AND e.is_deleted = 0
            ORDER BY e.uuid")->fetchAll(PDO::FETCH_COLUMN);
        $lockEmployee = $this->db->prepare("SELECT organization_id, branch_id, job_property_id, status, is_deleted
            FROM employees_table WHERE uuid = ? FOR UPDATE");
        $lockApproval = $this->db->prepare("SELECT id, organization_id, branch_id, old_position_id
            FROM employee_separations WHERE employee_uuid = ? AND movement = 'external' AND status = 'approved' FOR UPDATE");
        $archive = new EmployeeArchive($this->db);
        $moved = 0;

        foreach ($candidates as $uuid) {
            $this->db->beginTransaction();
            try {
                $lockEmployee->execute([$uuid]);
                $employee = $lockEmployee->fetch(PDO::FETCH_ASSOC);
                $lockEmployee->closeCursor();
                $lockApproval->execute([$uuid]);
                $approvals = $lockApproval->fetchAll(PDO::FETCH_ASSOC);
                if ($employee && $employee['status'] === 'inactive' && (int) $employee['is_deleted'] === 0 && count($approvals) === 1) {
                    $approval = $approvals[0];
                    if ($approval['organization_id'] === $employee['organization_id'] && $approval['branch_id'] === $employee['branch_id']
                        && $approval['old_position_id'] === $employee['job_property_id']) {
                        $archive->moveEmployee($uuid, $approval['id']);
                        $moved++;
                    }
                }
                $this->db->commit();
            } catch (Throwable $error) {
                $this->db->rollBack();
                throw $error;
            }
        }
        return $moved;
    }

    private function ensureTrigger(string $name, string $body): void
    {
        $query = $this->db->prepare('SELECT 1 FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? AND TRIGGER_NAME = ?');
        $query->execute([$this->schema, $name]);
        if (!$query->fetchColumn()) {
            $this->db->exec('CREATE TRIGGER ' . $this->identifier($name) . ' ' . $body);
        }
    }

    private function ensureForeignKey(
        string $table, string $name, string $column, string $parent, string $parentColumn,
        string $updateRule = 'RESTRICT', string $deleteRule = 'RESTRICT'
    ): void {
        $query = $this->db->prepare('SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
            FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?');
        $query->execute([$this->schema, $table, $name]);
        $existing = $query->fetch(PDO::FETCH_ASSOC);
        $query->closeCursor();
        if ($existing) {
            if ($existing['COLUMN_NAME'] !== $column || $existing['REFERENCED_TABLE_NAME'] !== $parent
                || $existing['REFERENCED_COLUMN_NAME'] !== $parentColumn) {
                throw new RuntimeException('An existing employee archive constraint has an unexpected definition.');
            }
            return;
        }
        $this->db->exec(sprintf('ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s (%s) ON UPDATE %s ON DELETE %s',
            $this->identifier($table), $this->identifier($name), $this->identifier($column),
            $this->identifier($parent), $this->identifier($parentColumn), $updateRule, $deleteRule));
    }

    private function characterColumn(array $column): string
    {
        if (!preg_match('/^(?:char|varchar)\([1-9][0-9]*\)$/iD', $column['COLUMN_TYPE'])
            || !$column['CHARACTER_SET_NAME'] || !$column['COLLATION_NAME']) {
            throw new RuntimeException('Employee identifier columns must have comparable character types.');
        }
        return $column['COLUMN_TYPE'] . ' CHARACTER SET ' . $this->identifier($column['CHARACTER_SET_NAME'])
            . ' COLLATE ' . $this->identifier($column['COLLATION_NAME']);
    }

    private function identifier(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require dirname(__DIR__) . '/vendor/autoload.php';
    Dotenv\Dotenv::createImmutable(dirname(__DIR__))->load();
    $moved = (new EmployeeSeparationArchiveMigration(Database::getConnection()))->run();
    echo "Employee separation archive migration complete. Previously approved employees archived: $moved" . PHP_EOL;
}
