<?php
// Export and restore database records in their allowed scope, keep the backup key catalogue and validate dependencies. Called by BackupArchive and DatabaseBackupController.

namespace App\Models;

use DomainException;
use Generator;
use PDO;
use Throwable;

final class BackupData
{
    private const KEYS = 'hrm_backup_keys';
    private const EXCLUDED = [self::KEYS, 'password_resets', 'otp_failures'];
    private const BRANCH_TABLES = [
        'branches', 'users', 'directors', 'job_property', 'employees_table', 'employee_separation_archive',
        'employee_separations', 'employee_salary_adjustments', 'branch_evaluation_windows', 'bsc_plan_files', 'efficiency_files',
    ];
    private const EMPLOYEE_TABLES = [
        'employee_identities' => 'uuid', 'employee_documents' => 'emp_id', 'employee_experiences' => 'employee_uuid',
        'employees_guarantors' => 'employee_id', 'employee_salary_assignments' => 'employee_uuid',
        'employee_scholarships' => 'emp_id', 'annual_leave_usages' => 'employee_id', 'anual_rest' => 'employee_id',
        'warranty' => 'emp_id', 'debt_suspension' => 'emp_id',
    ];
    private const USAGE_TABLES = ['annual_leave_allocations', 'annual_leave_excluded_dates', 'annual_leave_usage_dispositions'];
    private const EMPLOYEE_RECORDS = ['employees_table', 'employee_separation_archive', 'employee_identities'];

    private ?array $schema = null;

    public function __construct(private PDO $db)
    {
    }

    public function ready(): bool
    {
        return (bool) $this->db->query("SELECT 1 FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hrm_backup_keys'")->fetchColumn();
    }

    public function branchIds(string $organization, string $branch): array
    {
        $stmt = $this->db->prepare('WITH RECURSIVE subtree(id) AS (
            SELECT id FROM branches WHERE organization_id = ? AND id = ?
            UNION DISTINCT SELECT b.id FROM branches b JOIN subtree s ON b.parent_id = s.id WHERE b.organization_id = ?
        ) SELECT id FROM subtree ORDER BY id');
        $stmt->execute([$organization, $branch, $organization]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    // List backup metadata and keys accessible to the acting administrative scope.
    public function catalogue(?array $scope, ?string $id = null): array
    {
        [$where, $args] = $this->keyScope($scope);
        if ($id !== null) {
            $where .= ' AND id = ?';
            $args[] = $id;
        }
        $stmt = $this->db->prepare("SELECT id, organization_id, branch_id, size_bytes, created_at, created_by
            FROM hrm_backup_keys WHERE {$where} ORDER BY created_at DESC, id DESC LIMIT 100");
        $stmt->execute($args);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function key(?array $scope, string $id): ?string
    {
        [$where, $args] = $this->keyScope($scope);
        $stmt = $this->db->prepare("SELECT key_value FROM hrm_backup_keys WHERE {$where} AND id = ?");
        $stmt->execute([...$args, $id]);
        return $stmt->fetchColumn() ?: null;
    }

    public function remember(string $id, ?array $scope, #[\SensitiveParameter] string $key, int $bytes, string $actor): void
    {
        $stmt = $this->db->prepare('INSERT INTO hrm_backup_keys (id, organization_id, branch_id, key_value, size_bytes, created_by)
            VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$id, $scope['organization_id'] ?? null, $scope['branch_id'] ?? null, $key, $bytes, $actor]);
    }

    private function keyScope(?array $scope): array
    {
        return $scope === null ? ['1 = 1', []] : [
            'organization_id = ? AND branch_id = ?', [$scope['organization_id'], $scope['branch_id']],
        ];
    }

    // Collect exportable tables and rows for the requested scope and record the schema needed for restore.
    public function export(?array $scope, $stream): array
    {
        $tables = [];
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->exec('START TRANSACTION READ ONLY');
        try {
            foreach ($this->schema() as $table => $schema) {
                $filter = $this->filter($table, $scope);
                if ($filter === null) {
                    continue;
                }
                [$where, $params] = $filter;
                $columns = $scope !== null && $table === 'users'
                    ? array_diff($schema['columns'], ['password', 'txt_password']) : $schema['columns'];
                $select = implode(', ', array_map(fn ($name) => 't.' . $this->id($name), $columns));
                $stmt = $this->db->prepare('SELECT ' . $select . ' FROM ' . $this->id($table) . ' t WHERE ' . $where);
                $stmt->execute($params);
                $tables[$table] = 0;
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $line = json_encode([$table, $row], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
                    if (fwrite($stream, $line) !== strlen($line)) {
                        throw new DomainException('archive_failed');
                    }
                    $tables[$table]++;
                }
                $stmt->closeCursor();
            }
            $this->db->commit();
            return $tables;
        } catch (Throwable $error) {
            $this->rollback();
            throw $error;
        }
    }

    // Validate incoming rows and schema, then merge or replace permitted data inside a transaction.
    public function restore($stream, array $tables, ?array $scope, string $mode, string $actor): array
    {
        if (!in_array($mode, ['merge', 'replace'], true)) {
            throw new DomainException('invalid_mode');
        }
        $wanted = $employeeRows = [];
        $counts = array_fill_keys(array_keys($tables), 0);
        foreach ($tables as $table => $entries) {
            if (!isset($this->schema()[$table]) || $this->filter($table, $scope) === null || !is_int($entries) || $entries < 0) {
                throw new DomainException('incompatible_archive');
            }
        }
        foreach ($this->rows($stream) as [$table, $row]) {
            if (!array_key_exists($table, $tables)) {
                throw new DomainException('incompatible_archive');
            }
            $schema = $this->schema()[$table];
            if (array_diff(array_keys($row), $schema['columns']) || array_diff($schema['key'], array_keys($row))
                || ($scope !== null && $table === 'users' && (array_intersect(['password', 'txt_password'], array_keys($row)) || ($row['role'] ?? '') === 'system_admin'))) {
                throw new DomainException('incompatible_archive');
            }
            $keys = $this->rowKeys($table, $row);
            $key = $this->keyId($keys);
            if (isset($wanted[$table][$key])) {
                throw new DomainException('incompatible_archive');
            }
            $wanted[$table][$key] = true;
            $counts[$table]++;
            if (in_array($table, ['employees_table', 'employee_separation_archive'], true)) {
                $employeeRows[$table][$row['uuid']] = $row;
            }
        }
        if ($counts !== $tables) {
            throw new DomainException('incompatible_archive');
        }

        $lock = $this->db->query("SELECT GET_LOCK(CONCAT('hrm-backup:', DATABASE()), 10)");
        if ((int) $lock->fetchColumn() !== 1) {
            throw new DomainException('restore_busy');
        }
        $lock->closeCursor();
        $this->db->beginTransaction();
        try {
            $authorized = $this->authorizedRows($tables, $scope);
            if ($scope !== null) {
                foreach ($this->rows($stream) as [$table, $row]) {
                    $this->requireAllowedExisting($table, $this->rowKeys($table, $row), $authorized, $scope);
                }
            }
            $this->db->exec('SET SESSION FOREIGN_KEY_CHECKS = 0');
            // Stage archived employee profiles as live while restoring guarded child rows.
            $active = $employeeRows['employees_table'] ?? [];
            $archived = $employeeRows['employee_separation_archive'] ?? [];
            if (array_intersect_key($active, $archived)) {
                throw new DomainException('incompatible_archive');
            }
            foreach ($active + $archived as $uuid => $row) {
                $keys = ['uuid' => $uuid];
                $this->requireAllowedExisting('employees_table', $keys, $authorized, $scope);
                $this->requireAllowedExisting('employee_separation_archive', $keys, $authorized, $scope);
                if (!$this->exists('employees_table', $keys)) {
                    $this->requireAllowedExisting('employee_identities', $keys, $authorized, $scope);
                    $this->delete('employee_identities', $keys);
                }
                $this->put('employees_table', array_intersect_key($row, array_flip($this->schema()['employees_table']['columns'])));
            }

            foreach ($this->rows($stream) as [$table, $row]) {
                if ($table === 'employees_table' || ($table === 'users' && $row['id'] === $actor)) {
                    continue;
                }
                if ($scope !== null && $table === 'users') {
                    unset($row['password'], $row['txt_password']);
                    if (!$this->exists($table, $this->rowKeys($table, $row))) {
                        $row['password'] = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
                        $row['txt_password'] = null;
                    }
                }
                $this->put($table, $row);
            }
            foreach ($active as $uuid => $_) {
                $this->delete('employee_separation_archive', ['uuid' => $uuid]);
            }
            foreach ($archived as $uuid => $_) {
                $this->delete('employees_table', ['uuid' => $uuid]);
            }
            if ($mode === 'replace') {
                foreach ($authorized as $table => $keys) {
                    if (!array_key_exists($table, $tables)) {
                        continue;
                    }
                    foreach ($keys as $encoded => $primary) {
                        if (!isset($wanted[$table][$encoded]) && !($table === 'users' && $primary['id'] === $actor)) {
                            $this->delete($table, $primary);
                        }
                    }
                }
            }
            $this->clearResetRequests($scope, $authorized, $wanted);
            $this->validateReferences();
            $this->db->exec('SET SESSION FOREIGN_KEY_CHECKS = 1');
            $this->db->commit();
            return $counts;
        } catch (Throwable $error) {
            $this->rollback();
            throw $error;
        } finally {
            $this->db->exec('SET SESSION FOREIGN_KEY_CHECKS = 1');
            $this->db->query("SELECT RELEASE_LOCK(CONCAT('hrm-backup:', DATABASE()))")->closeCursor();
        }
    }

    // Build the set of database rows that can be read or replaced by this scope.
    private function authorizedRows(array $tables, ?array $scope): array
    {
        // Capture ownership before changing any parent rows.
        $tables += array_fill_keys(self::EMPLOYEE_RECORDS, null);
        $result = [];
        foreach ($tables as $table => $count) {
            if (!isset($this->schema()[$table]) || ($filter = $this->filter($table, $scope)) === null) {
                continue;
            }
            [$where, $params] = $filter;
            $select = implode(', ', array_map(fn ($field) => 't.' . $this->id($field), $this->schema()[$table]['key']));
            $stmt = $this->db->prepare('SELECT ' . $select . ' FROM ' . $this->id($table) . ' t WHERE ' . $where . ' FOR UPDATE');
            $stmt->execute($params);
            $result[$table] = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $result[$table][$this->keyId($row)] = $row;
            }
        }
        return $result;
    }

    private function requireAllowedExisting(string $table, array $keys, array $authorized, ?array $scope): void
    {
        if ($scope !== null && !isset($authorized[$table][$this->keyId($keys)]) && $this->exists($table, $keys)) {
            throw new DomainException('scope_conflict');
        }
    }

    private function clearResetRequests(?array $scope, array $authorized, array $wanted): void
    {
        if ($scope === null) {
            $this->db->exec('DELETE FROM password_resets');
            return;
        }
        $stmt = $this->db->prepare('DELETE FROM password_resets WHERE user_id = ?');
        foreach (array_keys(($authorized['users'] ?? []) + ($wanted['users'] ?? [])) as $key) {
            $stmt->execute([json_decode($key, true, flags: JSON_THROW_ON_ERROR)[0]]);
        }
    }

    // Check imported references before writing restored rows.
    private function validateReferences(): void
    {
        $references = $this->db->query("SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
            FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_SCHEMA = DATABASE()
            AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION")->fetchAll(PDO::FETCH_ASSOC);
        $constraints = [];
        foreach ($references as $ref) {
            $constraints[$ref['TABLE_NAME']][$ref['CONSTRAINT_NAME']][] = $ref;
        }
        foreach ($constraints as $table => $groups) {
            foreach ($groups as $fields) {
                $checks = $joins = [];
                foreach ($fields as $field) {
                    $column = 'c.' . $this->id($field['COLUMN_NAME']);
                    $checks[] = $column . ' IS NOT NULL';
                    $joins[] = 'p.' . $this->id($field['REFERENCED_COLUMN_NAME']) . ' = ' . $column;
                }
                $statement = 'SELECT 1 FROM ' . $this->id($table) . ' c WHERE ' . implode(' AND ', $checks)
                    . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->id($fields[0]['REFERENCED_TABLE_NAME']) . ' p WHERE '
                    . implode(' AND ', $joins) . ') LIMIT 1';
                if ($this->db->query($statement)->fetchColumn()) {
                    throw new DomainException('referenced_data_missing');
                }
            }
        }
        if ($this->db->query('SELECT 1 FROM employees_table e JOIN employee_separation_archive a ON a.uuid = e.uuid LIMIT 1')->fetchColumn()
            || $this->db->query('SELECT 1 FROM employee_records e JOIN employee_identities i ON i.uuid = e.uuid
                WHERE e.employee_id <> i.employee_id LIMIT 1')->fetchColumn()) {
            throw new DomainException('referenced_data_missing');
        }
    }

    // Build table-specific organization/branch constraints.
    private function filter(string $table, ?array $scope): ?array
    {
        if ($scope === null) {
            return ['1 = 1', []];
        }
        $branches = $scope['branches'];
        $in = implode(',', array_fill(0, count($branches), '?'));
        $organization = $scope['organization_id'];
        if (in_array($table, self::BRANCH_TABLES, true)) {
            $field = $table === 'branches' ? 'id' : 'branch_id';
            $where = "t.{$field} IN ({$in})";
            $params = $branches;
            if (in_array('organization_id', $this->schema()[$table]['columns'], true)) {
                $where .= ' AND t.organization_id = ?';
                $params[] = $organization;
            }
            if ($table === 'users') {
                $where .= " AND t.role <> 'system_admin'";
            }
            return [$where, $params];
        }
        $employeeScope = "e.organization_id = ? AND e.branch_id IN ({$in})";
        if (isset(self::EMPLOYEE_TABLES[$table])) {
            return ["EXISTS (SELECT 1 FROM employee_records e WHERE e.uuid = t." . self::EMPLOYEE_TABLES[$table]
                . " AND {$employeeScope})", [$organization, ...$branches]];
        }
        if (in_array($table, self::USAGE_TABLES, true)) {
            return ["EXISTS (SELECT 1 FROM annual_leave_usages u JOIN employee_records e ON e.uuid = u.employee_id
                WHERE u.id = t.usage_id AND {$employeeScope})", [$organization, ...$branches]];
        }
        return null;
    }

    // Read database column and key metadata for compatible backup serialization.
    private function schema(): array
    {
        if ($this->schema !== null) {
            return $this->schema;
        }
        $this->schema = [];
        $sql = "SELECT c.TABLE_NAME, c.COLUMN_NAME, c.COLUMN_KEY, c.EXTRA, t.ENGINE
            FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME
            WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION";
        foreach ($this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $field) {
            $name = $field['TABLE_NAME'];
            if (in_array($name, self::EXCLUDED, true) || preg_match('/(?:VIRTUAL|STORED|PERSISTENT) GENERATED/i', $field['EXTRA'])) {
                continue;
            }
            $this->schema[$name] ??= ['columns' => [], 'key' => [], 'engine' => $field['ENGINE']];
            $this->schema[$name]['columns'][] = $field['COLUMN_NAME'];
            if ($field['COLUMN_KEY'] === 'PRI') {
                $this->schema[$name]['key'][] = $field['COLUMN_NAME'];
            }
        }
        $this->schema = array_filter($this->schema, static fn (array $table): bool => $table['key'] && $table['engine'] === 'InnoDB');
        return $this->schema;
    }

    private function rows($stream): Generator
    {
        rewind($stream);
        while (($line = fgets($stream)) !== false) {
            $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($data) || count($data) !== 2 || !is_string($data[0] ?? null) || !is_array($data[1] ?? null)) {
                throw new DomainException('incompatible_archive');
            }
            yield $data;
        }
    }

    private function rowKeys(string $table, array $row): array
    {
        $result = [];
        foreach ($this->schema()[$table]['key'] as $field) {
            $result[$field] = $row[$field];
        }
        return $result;
    }

    private function keyId(array $keys): string
    {
        return json_encode(array_map('strval', array_values($keys)), JSON_THROW_ON_ERROR);
    }

    private function exists(string $table, array $keys): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM ' . $this->id($table) . ' WHERE ' . $this->equals($keys));
        $stmt->execute(array_values($keys));
        return (bool) $stmt->fetchColumn();
    }

    private function put(string $table, array $row): void
    {
        $keys = $this->rowKeys($table, $row);
        if ($this->exists($table, $keys)) {
            $changes = array_diff_key($row, $keys);
            if ($changes) {
                $set = implode(', ', array_map(fn (string $column): string => $this->id($column) . ' = ?', array_keys($changes)));
                $stmt = $this->db->prepare('UPDATE ' . $this->id($table) . ' SET ' . $set . ' WHERE ' . $this->equals($keys));
                $stmt->execute([...array_values($changes), ...array_values($keys)]);
            }
            return;
        }
        $columns = implode(', ', array_map($this->id(...), array_keys($row)));
        $values = implode(',', array_fill(0, count($row), '?'));
        $stmt = $this->db->prepare('INSERT INTO ' . $this->id($table) . " ({$columns}) VALUES ({$values})");
        $stmt->execute(array_values($row));
    }

    private function delete(string $table, array $keys): void
    {
        $stmt = $this->db->prepare('DELETE FROM ' . $this->id($table) . ' WHERE ' . $this->equals($keys));
        $stmt->execute(array_values($keys));
    }

    private function equals(array $keys): string
    {
        return implode(' AND ', array_map(fn (string $column): string => $this->id($column) . ' = ?', array_keys($keys)));
    }

    private function id(string $name): string
    {
        return chr(96) . str_replace(chr(96), str_repeat(chr(96), 2), $name) . chr(96);
    }

    private function rollback(): void
    {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }
}
