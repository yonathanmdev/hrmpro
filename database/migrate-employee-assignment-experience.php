<?php
// Add automatic experience linkage and assignment history fields used when approving or reversing position moves.

use App\Config\Database;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

final class EmployeeAssignmentExperienceMigration
{
    private const MANUAL_KEY = ['employee_uuid', 'company_name', 'start_date'];

    public function __construct(private PDO $db)
    {
    }

    public function run(): bool
    {
        $schema = (string) $this->db->query('SELECT DATABASE()')->fetchColumn();
        $lockName = hash('sha256', $schema . ':employee-assignment-experience');
        $lock = $this->db->prepare('SELECT GET_LOCK(?, 10)');
        $lock->execute([$lockName]);
        $acquired = (int) $lock->fetchColumn() === 1;
        $lock->closeCursor();
        if (!$acquired) {
            throw new RuntimeException('Another employee assignment experience migration holds the database lock.');
        }

        try {
            return $this->addAssignmentKey();
        } finally {
            $release = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
            $release->closeCursor();
        }
    }

    private function addAssignmentKey(): bool
    {
        $column = $this->db->query("SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'employee_experiences' AND COLUMN_NAME = 'assignment_experience'")->fetch(PDO::FETCH_ASSOC);
        if ($column && ($column['COLUMN_TYPE'] !== 'tinyint(1)' || $column['IS_NULLABLE'] !== 'NO'
            || (string) $column['COLUMN_DEFAULT'] !== '0')) {
            throw new RuntimeException('The assignment experience column has an unexpected definition.');
        }

        $index = $this->db->query("SELECT COLUMN_NAME, NON_UNIQUE, SUB_PART
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'employee_experiences' AND INDEX_NAME = 'uq_exp_per'
            ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($index as $part) {
            if ((int) $part['NON_UNIQUE'] !== 0 || $part['SUB_PART'] !== null) {
                throw new RuntimeException('The employee experience period index has an unexpected definition.');
            }
        }
        $columns = array_column($index, 'COLUMN_NAME');
        if ($column && $columns === [...self::MANUAL_KEY, 'assignment_experience']) {
            return false;
        }
        if ($columns !== self::MANUAL_KEY) {
            throw new RuntimeException('The original employee experience period index was not found.');
        }

        $addColumn = $column ? '' : 'ADD COLUMN assignment_experience TINYINT(1) NOT NULL DEFAULT 0, ';
        $this->db->exec("ALTER TABLE employee_experiences {$addColumn}
            DROP INDEX uq_exp_per,
            ADD UNIQUE INDEX uq_exp_per (employee_uuid, company_name, start_date, assignment_experience)");
        return true;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require dirname(__DIR__) . '/vendor/autoload.php';
    Dotenv\Dotenv::createImmutable(dirname(__DIR__))->load();
    $changed = (new EmployeeAssignmentExperienceMigration(Database::getConnection()))->run();
    echo ($changed ? 'Employee assignment experience migration complete.' : 'Employee assignment experience migration already applied.') . PHP_EOL;
}
