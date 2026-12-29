<?php

namespace App\Controllers;

use App\Helpers\AuditHelper;
use App\Helpers\AuthHelper;
use App\Helpers\DossierExport;
use App\Helpers\DossierWorkbook;
use App\Helpers\EmployeeSeparationPeriods;
use App\Models\EmployeeDossier;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

/** HR officer and director entry points for employee dossiers, exports and scoped attachments. */
final class EmployeeDossierController extends BaseController
{
    public function index(): void
    {
        [$organization, $branch] = $this->scope();
        $filters = $this->filters();
        $model = new EmployeeDossier($this->db);
        $directorates = $model->directorates($organization, $branch);
        $result = $model->listing($organization, $branch, $filters, (int) $this->text('page'));
        $this->render('employee-dossier', compact('filters', 'directorates', 'result'));
    }

    public function print(): void
    {
        [$organization, $branch] = $this->scope();
        $filters = $this->filters();
        try {
            $sections = DossierExport::includeLetterText($this->load($organization, $branch, $filters), $this->db);
            $this->audit('employee_dossier_viewed', $filters, count($sections['employees']));
            echo DossierExport::printable($sections);
        } catch (Throwable $error) {
            $this->fail($error);
        }
    }

    public function export(): void
    {
        [$organization, $branch] = $this->scope();
        $filters = $this->filters();
        $format = $this->text('format');
        if (!in_array($format, ['xlsx', 'zip'], true)) {
            http_response_code(400);
            return;
        }
        $path = tempnam(sys_get_temp_dir(), 'hrm-dossier-');
        if ($path === false) {
            $this->downloadReady('failed');
            $this->fail(new RuntimeException('Cannot create export file.'));
            return;
        }
        try {
            $sections = $this->load($organization, $branch, $filters);
            if ($format === 'xlsx') {
                $sections = DossierExport::includeLetterText($sections, $this->db);
                DossierWorkbook::write($path, $sections);
            } else {
                DossierExport::archive($path, $sections, $this->db);
            }
            $size = filesize($path);
            if (!$size) {
                throw new RuntimeException('Empty export file.');
            }
            $this->audit('employee_dossier_' . $format . '_exported', $filters, count($sections['employees']));
            $this->downloadReady('ready');
            $filename = 'HRM-' . (count($sections['employees']) === 1
                ? $sections['employees'][0]['uuid'] : 'employee-records') . '-' . EmployeeSeparationPeriods::today()->format('Ymd') . '.' . $format;
            header('Content-Type: ' . ($format === 'xlsx'
                ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'application/zip'));
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Content-Length: ' . $size);
            readfile($path);
        } catch (Throwable $error) {
            $this->downloadReady('failed');
            $this->fail($error);
        } finally {
            unlink($path);
        }
    }

    public function attachment(array $params = []): void
    {
        [$organization, $branch] = $this->scope();
        $uuid = $params['uuid'] ?? '';
        $token = $this->text('token');
        if (!is_string($uuid) || !Uuid::isValid($uuid) || !preg_match('/\A[a-f0-9]{64}\z/', $token)) {
            http_response_code(404);
            return;
        }
        $sections = DossierExport::prepare((new EmployeeDossier($this->db))->snapshot($organization, $branch, [
            'employee' => $uuid, 'state' => 'all',
        ]));
        foreach ($sections['files'] as $file) {
            if (!hash_equals($file['token'], $token)) {
                continue;
            }
            $path = DossierExport::resolveFile($file['file_name'], $file['folders']);
            if ($path) {
                $type = mime_content_type($path) ?: 'application/octet-stream';
                header('Content-Type: ' . $type);
                header('Content-Disposition: attachment; filename*=UTF-8\'\'' . rawurlencode(basename($path)));
                header('Content-Length: ' . filesize($path));
                readfile($path);
                return;
            }
        }
        http_response_code(404);
    }

    public function letter(array $params = []): void
    {
        [$organization, $branch] = $this->scope();
        $uuid = $params['uuid'] ?? '';
        $id = $params['record_id'] ?? '';
        $kind = $this->text('kind');
        if (!is_string($uuid) || !is_string($id) || !Uuid::isValid($uuid) || !Uuid::isValid($id)) {
            http_response_code(404);
            return;
        }
        try {
            $sections = $this->load($organization, $branch, ['employee' => $uuid, 'state' => 'all']);
            $html = DossierExport::letter($sections, $kind, $id, $this->db);
            if ($html === null) {
                http_response_code(404);
                return;
            }
            echo $html;
        } catch (Throwable $error) {
            $this->fail($error);
        }
    }

    private function load(string $organization, string $branch, array $filters): array
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(180);
        }
        $sections = (new EmployeeDossier($this->db))->snapshot($organization, $branch, $filters);
        if (!$sections['employees']) {
            throw new RuntimeException('employee_dossier_empty');
        }
        return DossierExport::prepare($sections);
    }

    private function filters(): array
    {
        foreach (['state', 'director', 'employee', 'q'] as $key) {
            if (array_key_exists($key, $_GET) && (!is_string($_GET[$key]) || !mb_check_encoding($_GET[$key], 'UTF-8'))) {
                http_response_code(400);
                exit('የፍለጋ ማጣሪያው ስህተት አለበት።');
            }
        }
        $state = $this->text('state') ?: 'all';
        $director = $this->text('director');
        $employee = $this->text('employee');
        // Invalid selectors must never silently broaden a bulk export.
        if (!isset(EmployeeDossier::STATES[$state]) || ($director !== '' && !Uuid::isValid($director))
            || ($employee !== '' && !Uuid::isValid($employee))) {
            http_response_code(400);
            exit('የፍለጋ ማጣሪያው ስህተት አለበት።');
        }
        return ['state' => $state, 'director' => $director, 'employee' => $employee, 'q' => mb_substr($this->text('q'), 0, 120, 'UTF-8')];
    }

    private function scope(): array
    {
        AuthHelper::checkRole(['hr_director', 'hr_officer']);
        $organization = $_SESSION['user']['organization_id'] ?? '';
        $branch = $_SESSION['user']['branch_id'] ?? '';
        if ($organization === '' || $branch === '') {
            http_response_code(403);
            exit();
        }
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        return [$organization, $branch];
    }

    private function text(string $key): string
    {
        $value = $_GET[$key] ?? '';
        return is_string($value) && mb_check_encoding($value, 'UTF-8') ? trim($value) : '';
    }

    private function audit(string $action, array $filters, int $count): void
    {
        AuditHelper::log($action, $filters['employee'] ? 'employee' : 'employee_dossier',
            $filters['employee'] ?: null, null, ['employee_count' => $count, 'director' => $filters['director'], 'state' => $filters['state']]);
    }

    // Notify the native-download progress indicator as soon as the export is ready.
    // The token is only a UI correlation value, never an authorization credential.
    private function downloadReady(string $status): void
    {
        $token = $this->text('download_token');
        if (preg_match('/\A[a-f0-9]{24}\z/', $token)) {
            setcookie('hrm_dossier_' . $token, $status, [
                'expires' => time() + 300, 'path' => '/',
                'secure' => ($_SERVER['HTTPS'] ?? '') === 'on',
                'samesite' => 'Strict',
            ]);
        }
    }

    private function fail(Throwable $error): void
    {
        error_log('Employee dossier: ' . $error->getMessage());
        if (!headers_sent()) {
            http_response_code($error->getMessage() === 'employee_dossier_empty' ? 404 : 500);
            header('Content-Type: text/plain; charset=UTF-8');
            echo $error->getMessage() === 'employee_dossier_empty'
                ? 'በመረጡት ማጣሪያ የሠራተኛ መረጃ አልተገኘም።'
                : 'ሙሉ ማህደሩን ማዘጋጀት አልተቻለም። እባክዎ እንደገና ይሞክሩ።';
        }
    }
}
