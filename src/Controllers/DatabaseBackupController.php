<?php
// Backup catalogue, password-confirmed ZIP creation, download, key retrieval and restore. BackupArchive handles the file; BackupData handles scoped database rows.

namespace App\Controllers;

use App\Helpers\AuditHelper;
use App\Helpers\AuthHelper;
use App\Helpers\BackupArchive;
use App\Models\BackupData;
use App\Models\User;
use DomainException;
use Ramsey\Uuid\Uuid;
use Throwable;

final class DatabaseBackupController extends BaseController
{
    // HTTP route /database-backups (registered in the router).
    public function index(): void
    {
        [$model, , $scope] = $this->context();
        $this->show($model, $scope);
    }

    // HTTP route /database-backup-create (registered in the router).
    public function create(): void
    {
        [$model, $archive, $scope, $actor] = $this->context(true);
        try {
            $id = $archive->create($scope, $actor);
            AuditHelper::log('database_backup_created', 'database_backup', $id, null, ['scope' => $scope]);
            $_SESSION['success'] = 'የዳታቤዝ ZIP ባካፑ ተዘጋጅቷል።';
        } catch (Throwable $error) {
            $this->report($error);
        }
        $this->redirect();
    }

    // HTTP route /database-backup-download (registered in the router).
    public function download(array $params = []): void
    {
        [$model, $archive, $scope] = $this->context();
        $id = $params['uuid'] ?? '';
        if (!Uuid::isValid($id) || !$model->ready() || !$model->catalogue($scope, $id) || !is_file($archive->path($id))) {
            http_response_code(404);
            return;
        }
        $path = $archive->path($id);
        AuditHelper::log('database_backup_downloaded', 'database_backup', $id);
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="hrm-backup-' . $id . '.zip"');
        header('Content-Length: ' . filesize($path));
        session_write_close();
        readfile($path);
    }

    // HTTP route /database-backup-key (registered in the router).
    public function revealKey(): void
    {
        [$model, , $scope, $actor] = $this->context(true);
        $id = $this->text('backup_id');
        try {
            $this->confirmPassword($actor);
            $key = Uuid::isValid($id) ? $model->key($scope, $id) : null;
            if ($key === null) {
                throw new DomainException('invalid_archive');
            }
            AuditHelper::log('database_backup_key_viewed', 'database_backup', $id);
            $this->show($model, $scope, ['id' => $id, 'value' => $key]);
        } catch (Throwable $error) {
            $this->report($error);
            $this->redirect();
        }
    }

    // HTTP route /database-backup-restore (registered in the router).
    public function restore(): void
    {
        [$model, $archive, $scope, $actor] = $this->context(true);
        $stream = null;
        $recoveryId = null;
        try {
            $this->confirmPassword($actor);
            $mode = $this->text('mode');
            if (!in_array($mode, ['merge', 'replace'], true) || ($mode === 'replace' && $this->text('confirm_replace') !== 'yes')) {
                throw new DomainException('invalid_mode');
            }
            $file = $this->restoreFile($model, $archive, $scope);
            [$manifest, $stream] = $archive->open($file, strtolower($this->text('key')));
            $targetScope = $this->restoreScope($model, $scope, $manifest['scope']);
            $recoveryId = $archive->create($targetScope, $actor);
            set_time_limit(0);
            $counts = $model->restore($stream, $manifest['tables'], $targetScope, $mode, $actor);
            AuditHelper::log('database_backup_restored', 'database_backup', $manifest['id'], null, [
                'mode' => $mode, 'recovery_backup' => $recoveryId, 'tables' => $counts,
            ]);
            $_SESSION['success'] = 'የዳታቤዝ ሪስቶር ተጠናቅቋል። ከሪስቶሩ በፊት የተወሰደው ባካፕ በዝርዝሩ ላይ ይገኛል።';
        } catch (Throwable $error) {
            $this->report($error);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        $this->redirect();
    }

    // Resolve allowed administrative scope and check that backup storage is available.
    private function context(bool $post = false): array
    {
        AuthHelper::checkRole(['system_admin', 'org_admin']);
        header('Cache-Control: private, no-store');
        $actor = $_SESSION['user']['id'] ?? '';
        if (!Uuid::isValid($actor)) {
            http_response_code(403);
            exit();
        }
        $identity = $this->db->prepare("SELECT role, organization_id, branch_id FROM users
            WHERE id = ? AND status = 'active' AND is_deleted = 0");
        $identity->execute([$actor]);
        $admin = $identity->fetch(\PDO::FETCH_ASSOC);
        if (!$admin || $admin['role'] !== $_SESSION['user']['role']) {
            http_response_code(403);
            exit();
        }
        $model = new BackupData($this->db);
        $scope = null;
        if ($admin['role'] === 'org_admin') {
            $organization = $admin['organization_id'] ?? '';
            $branch = $admin['branch_id'] ?? '';
            $branches = $organization && $branch ? $model->branchIds($organization, $branch) : [];
            if (!$branches) {
                http_response_code(403);
                exit();
            }
            $scope = ['organization_id' => $organization, 'branch_id' => $branch, 'branches' => $branches];
        }
        if ($post) {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                http_response_code(405);
                header('Allow: POST');
                exit();
            }
            if (!isset($_SESSION['database_backup_csrf']) || !hash_equals($_SESSION['database_backup_csrf'], $this->text('csrf_token'))) {
                http_response_code(403);
                exit();
            }
            if (!$model->ready()) {
                $_SESSION['error'] = 'የባካፕ ማስቀመጫው ገና አልተዘጋጀም።';
                $this->redirect();
                exit();
            }
        }
        return [$model, new BackupArchive($model, dirname(__DIR__, 2) . '/storage/backups'), $scope, $actor];
    }

    private function show(BackupData $model, ?array $scope, ?array $key = null): void
    {
        $ready = $model->ready();
        $backups = $ready ? $model->catalogue($scope) : [];
        $csrfToken = $_SESSION['database_backup_csrf'] ??= bin2hex(random_bytes(32));
        $this->render('database-backups', compact('ready', 'scope', 'backups', 'csrfToken', 'key'));
    }

    // Verify the acting administrator's password before protected backup actions.
    private function confirmPassword(string $actor): void
    {
        $password = $_POST['confirm_password'] ?? '';
        if (!is_string($password) || $password === '' || !(new User($this->db))->verifyPassword($actor, $password)) {
            throw new DomainException('incorrect_password');
        }
    }

    // Resolve the selected catalogue archive or uploaded ZIP file for restore.
    private function restoreFile(BackupData $model, BackupArchive $archive, ?array $scope): string
    {
        $upload = $_FILES['archive'] ?? [];
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
                throw new DomainException('upload_failed');
            }
            return $upload['tmp_name'];
        }
        $id = $this->text('backup_id');
        if (Uuid::isValid($id) && $model->catalogue($scope, $id) && is_file($archive->path($id))) {
            return $archive->path($id);
        }
        throw new DomainException('invalid_archive');
    }

    // Confirm the backup manifest scope is allowed for the acting account.
    private function restoreScope(BackupData $model, ?array $admin, mixed $snapshot): ?array
    {
        if ($snapshot === null && $admin === null) {
            return null;
        }
        if (!is_array($snapshot) || !is_string($snapshot['organization_id'] ?? null) || !is_string($snapshot['branch_id'] ?? null)
            || !is_array($snapshot['branches'] ?? null) || !$snapshot['branches']
            || ($admin !== null && ($snapshot['organization_id'] !== $admin['organization_id'] || $snapshot['branch_id'] !== $admin['branch_id']))) {
            throw new DomainException('scope_conflict');
        }
        $current = $model->branchIds($snapshot['organization_id'], $snapshot['branch_id']);
        if (!$current) {
            throw new DomainException('scope_conflict');
        }
        $existing = $this->db->prepare('SELECT 1 FROM branches WHERE id = ?');
        foreach (array_diff($snapshot['branches'], $current) as $id) {
            $existing->execute([$id]);
            if ($existing->fetchColumn()) {
                throw new DomainException('scope_conflict');
            }
        }
        $snapshot['branches'] = array_values(array_unique([...$snapshot['branches'], ...$current]));
        return $snapshot;
    }

    private function report(Throwable $error): void
    {
        if (!$error instanceof DomainException) {
            error_log('Database backup operation failed with code ' . $error->getCode());
        }
        $_SESSION['error'] = match ($error->getMessage()) {
            'incorrect_password' => 'የአስተዳዳሪው የይለፍ ቃል ትክክል አይደለም።',
            'invalid_archive' => 'የZIP ፋይሉንና ቁልፉን ያረጋግጡ።',
            'invalid_mode' => 'የሪስቶር ዓይነት ይምረጡ። ሙሉ መተካት ሲመረጥ ውሳኔውን ያረጋግጡ።',
            'scope_conflict' => 'የባካፑ ድርጅት ወይም ቅርንጫፍ ከእርስዎ ፈቃድ ወይም ከአሁኑ ምደባ ጋር አይጣጣምም።',
            'incompatible_archive' => 'የባካፑ መዋቅር ከአሁኑ ዳታቤዝ ጋር አይጣጣምም።',
            'referenced_data_missing' => 'ሪስቶሩ የመዝገቦችን ግንኙነት ስለሚያቋርጥ ዳታው አልተቀየረም።',
            'restore_busy' => 'ሌላ ሪስቶር በሂደት ላይ ነው። ቆይተው ይሞክሩ።',
            'upload_failed' => 'ZIP ፋይሉን መጫን አልተቻለም። መጠኑን ያረጋግጡ።',
            'archive_unavailable' => 'የሰርቨሩ የZIP ምስጠራ ወይም የHRM ቁልፍ ቅንብር ይፈተሽ።',
            default => 'የባካፕ ወይም የሪስቶር ሥራው አልተጠናቀቀም።',
        };
    }

    private function text(string $field): string
    {
        $value = $_POST[$field] ?? '';
        return is_string($value) ? trim($value) : '';
    }

    private function redirect(): void
    {
        header('Location: ' . rtrim($_ENV['BASE_URL'], '/') . '/database-backups', true, 303);
    }
}
