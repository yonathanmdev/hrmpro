<?php
// Install the backup catalogue and key metadata table used by BackupData. Run from the command line when setting up the database.

use App\Config\Database;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

final class DatabaseBackupsMigration
{
    public function __construct(private PDO $db)
    {
    }

    public function run(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS hrm_backup_keys (
            id CHAR(36) NOT NULL PRIMARY KEY,
            organization_id CHAR(36) NULL,
            branch_id CHAR(36) NULL,
            key_value CHAR(48) NOT NULL,
            size_bytes BIGINT UNSIGNED NOT NULL,
            created_by CHAR(36) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX hrm_backup_scope (organization_id, branch_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require dirname(__DIR__) . '/vendor/autoload.php';
    Dotenv\Dotenv::createImmutable(dirname(__DIR__))->load();
    (new DatabaseBackupsMigration(Database::getConnection()))->run();
    echo 'Database backup key storage is ready.' . PHP_EOL;
}
