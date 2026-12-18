<?php
// Add separation request lifecycle and revision fields for cancellation, deletion, correction and revocation.

use App\Config\Database;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

final class EmployeeSeparationLifecycleMigration
{
    private const PREVIOUS_STATUS = "enum('pending','completed','approved','rejected')";
    private const CURRENT_STATUS = "enum('pending','completed','approved','rejected','cancelled','reopened')";

    public function __construct(private PDO $db)
    {
    }

    public function run(): bool
    {
        $schema = $this->db->query('SELECT DATABASE()')->fetchColumn();
        if (!$schema) {
            throw new RuntimeException('Select the HRM database before migrating employee separation.');
        }

        $lockName = hash('sha256', $schema . ':employee-separation-lifecycle');
        $lock = $this->db->prepare('SELECT GET_LOCK(?, 10)');
        $lock->execute([$lockName]);
        $acquired = (int) $lock->fetchColumn() === 1;
        $lock->closeCursor();
        if (!$acquired) {
            throw new RuntimeException('Another employee separation lifecycle migration holds the database lock.');
        }

        try {
            return $this->updateSeparationTable();
        } finally {
            $release = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
            $release->closeCursor();
        }
    }

    private function updateSeparationTable(): bool
    {
        $columns = $this->db->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employee_separations'")
            ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $status = $columns['status'] ?? null;
        if (!$status || $status['IS_NULLABLE'] !== 'NO'
            || !in_array($status['COLUMN_TYPE'], [self::PREVIOUS_STATUS, self::CURRENT_STATUS], true)) {
            throw new RuntimeException('The employee separation status column has an unexpected definition.');
        }

        $changes = [];
        if ($status['COLUMN_TYPE'] === self::PREVIOUS_STATUS) {
            $changes[] = 'MODIFY COLUMN status ' . self::CURRENT_STATUS . ' NOT NULL';
        }
        $fields = [
            'revision' => ['INT UNSIGNED NOT NULL DEFAULT 1', '/^int(?:\(\d+\))? unsigned$/', 'NO', '1'],
            'applied_employee_code' => ['VARCHAR(50) NULL', '/^varchar\(50\)$/', 'YES', null],
            'experience_created' => ['TINYINT(1) NULL', '/^tinyint\(1\)$/', 'YES', null],
            'revoked_by' => ['CHAR(36) NULL', '/^char\(36\)$/', 'YES', null],
            'revoked_at' => ['DATETIME NULL', '/^datetime$/', 'YES', null],
            'revocation_reason' => ['VARCHAR(500) NULL', '/^varchar\(500\)$/', 'YES', null],
        ];
        foreach ($fields as $name => [$definition, $type, $nullable, $default]) {
            if (!isset($columns[$name])) {
                $changes[] = "ADD COLUMN {$name} {$definition}";
                continue;
            }

            $column = $columns[$name];
            $actualDefault = $column['COLUMN_DEFAULT'];
            if ($actualDefault === 'NULL') {
                $actualDefault = null;
            }
            if (!preg_match($type, $column['COLUMN_TYPE']) || $column['IS_NULLABLE'] !== $nullable
                || $actualDefault !== $default) {
                throw new RuntimeException("The employee separation {$name} column has an unexpected definition.");
            }
        }

        if (!$changes) {
            return false;
        }
        $this->db->exec('ALTER TABLE employee_separations ' . implode(', ', $changes));
        return true;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require dirname(__DIR__) . '/vendor/autoload.php';
    Dotenv\Dotenv::createImmutable(dirname(__DIR__))->load();
    $changed = (new EmployeeSeparationLifecycleMigration(Database::getConnection()))->run();
    echo ($changed ? 'Employee separation lifecycle migration complete.' : 'Employee separation lifecycle migration already applied.') . PHP_EOL;
}
