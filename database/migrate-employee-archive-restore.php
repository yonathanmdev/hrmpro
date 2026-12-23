<?php
// Update database rules for moving and restoring employee archive records; used by EmployeeArchive and separation/deletion reversal.

use App\Config\Database;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Fresh installs run migrate-employee-separation-archive.php before this migration.
final class EmployeeArchiveRestoreMigration
{
    private const ORIGINAL_TRIGGER_BODY = 'INSERT INTO employee_identities (uuid, employee_id) VALUES (NEW.uuid, NEW.employee_id)';

    private const RESTORE_TRIGGER_BODY = <<<'SQL'
        BEGIN
            IF @hrm_archive_restore_uuid IS NULL AND @hrm_archive_restore_separation IS NULL THEN
                INSERT INTO employee_identities (uuid, employee_id) VALUES (NEW.uuid, NEW.employee_id);
            ELSEIF NOT (BINARY NEW.uuid <=> BINARY @hrm_archive_restore_uuid)
                OR NEW.status <> 'Active' OR NEW.is_deleted NOT IN (0, 3)
                OR NOT EXISTS (
                    SELECT 1 FROM employee_separation_archive a
                    INNER JOIN employee_separations s ON s.id = a.separation_id AND s.employee_uuid = a.uuid
                        AND s.organization_id = a.organization_id AND s.branch_id = a.branch_id
                        AND s.old_position_id = a.job_property_id AND s.movement = 'external' AND s.status = 'approved'
                    INNER JOIN employee_identities i ON i.uuid = a.uuid AND i.employee_id = a.employee_id
                    WHERE a.uuid = NEW.uuid AND BINARY a.separation_id = BINARY @hrm_archive_restore_separation
                        AND a.organization_id = NEW.organization_id AND a.branch_id = NEW.branch_id
                        AND a.job_property_id = NEW.job_property_id AND BINARY a.employee_id = BINARY NEW.employee_id
                        AND a.is_deleted = NEW.is_deleted AND a.status IN ('Active', 'inactive')
                ) THEN
                SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = 'Employee archive restoration could not be verified';
            END IF;
        END
        SQL;

    public function __construct(private PDO $db)
    {
    }

    public function run(): bool
    {
        $schema = (string) $this->db->query('SELECT DATABASE()')->fetchColumn();
        $lockName = hash('sha256', $schema . ':employee-archive-restore');
        $lock = $this->db->prepare('SELECT GET_LOCK(?, 10)');
        $lock->execute([$lockName]);
        $acquired = (int) $lock->fetchColumn() === 1;
        $lock->closeCursor();
        if (!$acquired) {
            throw new RuntimeException('Another archive restoration migration holds the database lock.');
        }

        try {
            return $this->installTrigger();
        } finally {
            $release = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
            $release->closeCursor();
        }
    }

    private function installTrigger(): bool
    {
        $trigger = $this->db->query("SELECT ACTION_STATEMENT, EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_TIMING
            FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()
                AND TRIGGER_NAME = 'employee_identity_register'")->fetch(PDO::FETCH_ASSOC);
        if (!$trigger || $trigger['EVENT_OBJECT_TABLE'] !== 'employees_table' || $trigger['EVENT_MANIPULATION'] !== 'INSERT'
            || $trigger['ACTION_TIMING'] !== 'BEFORE') {
            throw new RuntimeException('Run the employee separation archive migration first.');
        }
        $body = $this->normalize($trigger['ACTION_STATEMENT']);
        if ($body === $this->normalize(self::RESTORE_TRIGGER_BODY)) {
            return false;
        }
        // Also accept the previous restoration trigger, which only handled records with flag 0.
        $previousRestoreBody = strtr(self::RESTORE_TRIGGER_BODY, [
            'NEW.is_deleted NOT IN (0, 3)' => 'NEW.is_deleted <> 0',
            'a.is_deleted = NEW.is_deleted' => 'a.is_deleted = 0',
        ]);
        if ($body !== $this->normalize(self::ORIGINAL_TRIGGER_BODY) && $body !== $this->normalize($previousRestoreBody)) {
            throw new RuntimeException('The employee identity registration trigger has an unexpected definition.');
        }

        $this->db->exec('CREATE OR REPLACE TRIGGER employee_identity_register BEFORE INSERT ON employees_table FOR EACH ROW '
            . self::RESTORE_TRIGGER_BODY);
        return true;
    }

    private function normalize(string $sql): string
    {
        return strtolower(preg_replace('/[\s`]+/', '', trim($sql, " \r\n;")));
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require dirname(__DIR__) . '/vendor/autoload.php';
    Dotenv\Dotenv::createImmutable(dirname(__DIR__))->load();
    $changed = (new EmployeeArchiveRestoreMigration(Database::getConnection()))->run();
    echo ($changed ? 'Employee archive restoration trigger installed.' : 'Employee archive restoration trigger is already installed.') . PHP_EOL;
}
