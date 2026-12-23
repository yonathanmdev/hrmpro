<?php
// Install the salary assignment and adjustment tables, including correction and editable letter fields used by EmployeeSalary.

use App\Config\Database;

// Run php database/migrate-employee-benefits.php from the project directory to install the schema.
// EmployeeSalary.php uses these tables for assignment-specific adjustments and letter history.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

final class EmployeeBenefitsMigration
{
    public function __construct(private PDO $db)
    {
    }

    public function run(): void
    {
        // The assignment ID separates benefits earned in successive positions.
        $this->db->exec("CREATE TABLE IF NOT EXISTS employee_salary_assignments (
            employee_uuid CHAR(36) NOT NULL PRIMARY KEY,
            assignment_id CHAR(36) NOT NULL,
            CONSTRAINT salary_assignments_employee_fk FOREIGN KEY (employee_uuid) REFERENCES employee_identities (uuid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Each row stores a signed money/step change and its effective date and calculated balance.
        $this->db->exec("CREATE TABLE IF NOT EXISTS employee_salary_adjustments (
            id CHAR(36) NOT NULL PRIMARY KEY,
            employee_uuid CHAR(36) NOT NULL,
            assignment_id CHAR(36) NOT NULL,
            organization_id CHAR(36) NOT NULL,
            branch_id CHAR(36) NOT NULL,
            position_id CHAR(36) NOT NULL,
            employee_name VARCHAR(400) NOT NULL,
            employee_code VARCHAR(50) NOT NULL,
            position_name VARCHAR(255) NOT NULL,
            position_grade VARCHAR(30) NULL,
            reason_type ENUM('education', 'career', 'performance', 'award', 'penalty', 'other') NOT NULL,
            reason VARCHAR(500) NOT NULL,
            amount_change DECIMAL(15,2) NOT NULL,
            step_change INT NOT NULL,
            base_salary DECIMAL(15,2) NOT NULL,
            total_salary DECIMAL(15,2) NOT NULL,
            step_after SMALLINT UNSIGNED NOT NULL,
            effective_date DATE NOT NULL,
            registered_by CHAR(36) NOT NULL,
            registered_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
            INDEX salary_adjustment_assignment (employee_uuid, assignment_id, effective_date),
            INDEX salary_adjustment_branch (organization_id, branch_id, employee_uuid, registered_at),
            CONSTRAINT salary_adjustments_employee_fk FOREIGN KEY (employee_uuid) REFERENCES employee_identities (uuid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Extend older installations with correction tracking and editable letter content.
        $this->db->exec('ALTER TABLE employee_salary_adjustments
            ADD COLUMN IF NOT EXISTS revision INT UNSIGNED NOT NULL DEFAULT 0,
            ADD COLUMN IF NOT EXISTS updated_at DATETIME(6) NULL,
            ADD COLUMN IF NOT EXISTS updated_by CHAR(36) NULL,
            ADD COLUMN IF NOT EXISTS voided_at DATETIME(6) NULL,
            ADD COLUMN IF NOT EXISTS correction_reason VARCHAR(500) NULL,
            ADD COLUMN IF NOT EXISTS letter_content LONGTEXT NULL,
            ADD COLUMN IF NOT EXISTS letter_version INT UNSIGNED NOT NULL DEFAULT 0,
            ADD COLUMN IF NOT EXISTS letter_updated_at DATETIME(6) NULL,
            ADD COLUMN IF NOT EXISTS letter_updated_by CHAR(36) NULL');
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require dirname(__DIR__) . '/vendor/autoload.php';
    Dotenv\Dotenv::createImmutable(dirname(__DIR__))->load();
    (new EmployeeBenefitsMigration(Database::getConnection()))->run();
    echo 'Employee benefits tables are ready.' . PHP_EOL;
}
