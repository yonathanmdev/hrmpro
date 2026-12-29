<?php
// Employee guarantee registration, attachment/release and printable letter. WarrantyModel stores documents and warranty details; EmployeeSalary supplies the applicable salary.

namespace App\Controllers;

use App\Helpers\AuditHelper;
use App\Helpers\AuthHelper;
use App\Models\Branch;
use App\Models\EmployeeArchiveHistory;
use App\Models\EmployeeSalary;
use App\Models\WarrantyModel;
use App\Traits\FileUploadTrait;
use PDOException;
use Ramsey\Uuid\Uuid;
use Throwable;

class WarrantyController extends BaseController
{
    use FileUploadTrait;

    private const ROLES = ['hr_director', 'hr_officer'];

    // HTTP route /employee-warranty (registered in the router).
    public function showWarrantyForm(): void
    {
        $this->showWarrantyList('pending', 'employee-warranty');
    }

    // HTTP route /employee-has-warranty (registered in the router).
    public function showActiveWarranties(): void
    {
        $this->showWarrantyList('active', 'employee-has-warranty');
    }

    // Reuse one list loader for the warranty registration, pending and active screens.
    private function showWarrantyList(string $status, string $view): void
    {
        AuthHelper::checkRole(self::ROLES);
        $user = $_SESSION['user'];
        [$organization, $branch] = $this->scope();
        $employees = $organization && $branch
            ? (new WarrantyModel($this->db))->getWarranties($organization, $branch, $status)
            : [];
        $csrfToken = $this->csrfToken();
        $title = 'HRM - የዋስትና ምዝገባ';
        $this->render($view, compact('title', 'user', 'employees', 'csrfToken'));
    }

    // HTTP route /employee-warranty-search (registered in the router).
    public function liveSearch(): void
    {
        if (ob_get_length()) {
            ob_clean();
        }
        AuthHelper::checkRole(self::ROLES);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: private, no-store');
        [$organization, $branch] = $this->scope();
        $term = $_GET['query'] ?? '';
        if (!is_string($term) || !mb_check_encoding($term, 'UTF-8') || mb_strlen(trim($term), 'UTF-8') < 2
            || !$organization || !$branch) {
            echo '[]';
            return;
        }

        try {
            $employees = (new WarrantyModel($this->db))->autoSearch(mb_substr(trim($term), 0, 120, 'UTF-8'), $organization, $branch);
            echo json_encode($employees, JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (PDOException $error) {
            error_log('Warranty employee search failed: ' . $error->getMessage());
            http_response_code(500);
            echo '{"error":"Search failed"}';
        }
    }

    // HTTP route /employee-warranty-store (registered in the router).
    public function storeWarranty(): void
    {
        $write = $this->writeScope();
        if ($write === null) {
            return;
        }
        [$organization, $branch, $actor] = $write;
        $employee = $this->postedText('employee_id');
        $values = [];
        foreach (['to_whom' => 200, 'the_person' => 50, 'warranty_type' => 100] as $field => $maxLength) {
            $value = $this->postedText($field);
            if ($value === '' || mb_strlen($value, 'UTF-8') > $maxLength) {
                $this->reject('እባክዎ ሁሉንም የዋስትና መረጃዎች በትክክል ይሙሉ።', 'employee-warranty');
                return;
            }
            $values[$field] = $value;
        }
        if (!Uuid::isValid($employee)) {
            $this->reject('ለዋስትና በዚህ ቅርንጫፍ የሚገኝ ሠራተኛ ይምረጡ።', 'employee-warranty');
            return;
        }

        $id = Uuid::uuid4()->toString();
        $data = $values + [
            'id' => $id,
            'emp_id' => $employee,
            'document_id' => Uuid::uuid4()->toString(),
            'registered_by' => $actor,
        ];
        try {
            if (!(new WarrantyModel($this->db))->saveWarrantyData($data, $organization, $branch)) {
                $this->reject('ለዋስትና በዚህ ቅርንጫፍ የሚገኝ ሠራተኛ ይምረጡ።', 'employee-warranty');
                return;
            }
        } catch (Throwable $error) {
            error_log('Warranty registration failed: ' . $error->getMessage());
            AuditHelper::log('warranty_store_failed', 'warranty', $id, null, null, ['performed_by' => $actor]);
            $this->reject('የዋስትና መረጃውን መመዝገብ አልተሳካም።', 'employee-warranty');
            return;
        }
        AuditHelper::log('warranty_created', 'warranty', $id, null, $data, ['performed_by' => $actor]);
        $_SESSION['success'] = 'የዋስትና መረጃው ተመዝግቧል።';
        $this->redirect('employee-warranty');
    }

    // HTTP route /employee-warranty-pending (registered in the router).
    public function getPendingWarranty(array $params = []): void
    {
        $this->showRecord($params, 'pending', 'employee-warranty-pending');
    }

    // HTTP route /employee-warranty-views (registered in the router).
    public function getWarrantyDetails(array $params = []): void
    {
        $this->showRecord($params, 'active', 'employee-warranty-views');
    }

    // Retrieve the requested warranty and select its appropriate view.
    private function showRecord(array $params, string $status, string $view): void
    {
        AuthHelper::checkRole(self::ROLES);
        $employee = $params['uuid'] ?? $_GET['uuid'] ?? null;
        $id = $params['record_id'] ?? $_GET['record_id'] ?? null;
        if (!is_string($employee) || !Uuid::isValid($employee) || !is_string($id)) {
            $this->notFound();
            return;
        }
        $data = $this->recordData($id, $employee);
        if ($data === null || $data['warranty']['status'] !== $status) {
            $this->notFound();
            return;
        }
        $this->render($view, $data + [
            'title' => 'HRM - የዋስትና ሰነድ',
            'csrfToken' => $this->csrfToken(),
        ]);
    }

    // HTTP route /employee-warranty-letter (registered in the router).
    public function showWarrantyLetter(array $params = []): void
    {
        $data = $this->warrantyLetterData($params);
        if ($data !== null) {
            $this->renderPrintable('employee-warranty-letter', $data);
        }
    }

    // Prepare the scoped employee, institution, warranty record and applicable total salary for printing.
    private function warrantyLetterData(array $params): ?array
    {
        AuthHelper::checkRole(self::ROLES);
        $id = $params['uuid'] ?? '';
        $data = is_string($id) ? $this->recordData($id) : null;
        if ($data === null) {
            $this->notFound();
            return null;
        }
        header('Cache-Control: private, no-store');
        $employee = $data['employee'];
        $archived = (new EmployeeArchiveHistory($this->db))->findByEmployee(
            $employee['organization_id'], $employee['branch_id'], $employee['uuid']
        );
        // Warranty letters use the salary effective today or the salary preserved in the employee archive.
        $salary = $archived ? EmployeeSalary::fromSnapshot($archived) : (new EmployeeSalary($this->db))->breakdown($employee);
        $data['employee'] = array_replace($employee, $salary);
        return $data + ['title' => 'የዋስትና ደብዳቤ', 'letterhead' => $data['branch']];
    }

    private function recordData(string $id, ?string $employeeId = null): ?array
    {
        [$organization, $branchId] = $this->scope();
        if (!Uuid::isValid($id) || !$organization || !$branchId) {
            return null;
        }
        $model = new WarrantyModel($this->db);
        $warranty = $model->getWarrantyDetails($id, $organization, $branchId, $employeeId);
        if (!$warranty) {
            return null;
        }
        $employee = $model->getEmployee($warranty['emp_id'], $organization, $branchId);
        if (!$employee) {
            return null;
        }
        $branch = (new Branch($this->db))->letterhead($organization, $branchId);
        $user = $_SESSION['user'];
        return compact('warranty', 'employee', 'branch', 'user');
    }

    // HTTP route /employee-warranty-file-attachment-process (registered in the router).
    public function handleFileAttachment(): void
    {
        $this->saveAttachment(false);
    }

    // HTTP route /employee-warranty-release-process (registered in the router).
    public function handleWarrantyRelease(): void
    {
        $this->saveAttachment(true);
    }

    // Reuse upload, validation and record handling for warranty attachment/release.
    private function saveAttachment(bool $release): void
    {
        $write = $this->writeScope();
        if ($write === null) {
            return;
        }
        [$organization, $branch, $actor] = $write;
        $employee = $this->postedText('employee_id');
        $id = $this->postedText('record_id');
        $list = $release ? 'employee-has-warranty' : 'employee-warranty';
        if (!Uuid::isValid($employee) || !Uuid::isValid($id)) {
            $this->reject('የዋስትና መዝገቡን እንደገና ይምረጡ።', $list);
            return;
        }

        $detail = ($release ? 'employee-warranty-views' : 'employee-warranty-pending') . '/' . $employee . '/' . $id;
        $model = new WarrantyModel($this->db);
        $file = null;
        try {
            $record = $model->getWarrantyDetails($id, $organization, $branch, $employee);
            if (!$record || $record['status'] !== ($release ? 'active' : 'pending')) {
                $this->reject('የዋስትና መዝገቡን እንደገና ይምረጡ።', $list);
                return;
            }
            $file = $this->uploadFile('warranty_file', 'documents');
            if ($file === null) {
                $this->reject('እባክዎ PDF፣ JPEG ወይም PNG ሰነድ ያያይዙ።', $detail);
                return;
            }
            $result = $model->attachDocument($id, $employee, $organization, $branch, $actor, $file,
                Uuid::uuid4()->toString(), $release);
            if (!$result) {
                $this->cleanupUploadedFile(true, $file);
                $this->reject('የዋስትናው ሁኔታ ተቀይሯል። የታደሰውን መዝገብ ያረጋግጡ።', $list);
                return;
            }
        } catch (Throwable $error) {
            $this->cleanupUploadedFile($file !== null, $file);
            error_log('Warranty attachment failed: ' . $error->getMessage());
            AuditHelper::log($release ? 'warranty_release_failed' : 'warranty_file_attach_failed',
                'warranty', $id, null, null, ['performed_by' => $actor]);
            $this->reject('የዋስትና ሰነዱን ማስቀመጥ አልተሳካም።', $detail);
            return;
        }
        AuditHelper::log($release ? 'warranty_released' : 'warranty_file_attached', 'warranty', $id,
            $result['oldRecord'], $result['newRecord'], ['performed_by' => $actor]);
        $_SESSION['success'] = $release ? 'ዋስትናው ተነስቷል።' : 'የዋስትና ሰነዱ ተያይዟል።';
        $this->redirect($release ? $list : 'employee-warranty-letter/' . $id);
    }

    private function scope(): array
    {
        return [$_SESSION['user']['organization_id'] ?? '', $_SESSION['user']['branch_id'] ?? ''];
    }

    private function writeScope(): ?array
    {
        AuthHelper::checkRole(self::ROLES);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            return null;
        }
        [$organization, $branch] = $this->scope();
        $actor = $_SESSION['user']['id'] ?? '';
        $token = $_SESSION['warranty_csrf_token'] ?? null;
        $submitted = $this->postedText('csrf_token');
        if (!$organization || !$branch || !$actor || !is_string($token) || !hash_equals($token, $submitted)) {
            $this->reject('ገጹን አድሰው የዋስትና ሂደቱን እንደገና ይሞክሩ።', 'employee-warranty');
            return null;
        }
        return [$organization, $branch, $actor];
    }

    private function csrfToken(): string
    {
        return $_SESSION['warranty_csrf_token'] ??= bin2hex(random_bytes(32));
    }

    private function postedText(string $field): string
    {
        $value = $_POST[$field] ?? '';
        return is_string($value) && mb_check_encoding($value, 'UTF-8') ? trim($value) : '';
    }

    private function notFound(): void
    {
        http_response_code(404);
        echo 'የዋስትና መዝገቡ አልተገኘም።';
    }

    private function reject(string $message, string $path): void
    {
        $_SESSION['error'] = $message;
        $this->redirect($path);
    }

    private function redirect(string $path): void
    {
        header('Location: ' . rtrim($_ENV['BASE_URL'] ?? '', '/') . '/' . $path, true, 303);
    }
}
