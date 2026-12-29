<?php
// Separated employee archive profile and attachment access. EmployeeArchiveHistory retrieves the employee and related records.

namespace App\Controllers;

use App\Helpers\AuthHelper;
use App\Models\Anual_rest_Model;
use App\Models\EmployeeArchiveHistory;
use App\Models\EmployeeGuarantor;
use App\Models\ExperienceModel;
use App\Models\ScholarshipModel;
use Ramsey\Uuid\Uuid;

class EmployeeArchiveController extends BaseController
{
    // HTTP route /employee-separation-archive (registered in the router).
    public function show(array $params = []): void
    {
        $model = new EmployeeArchiveHistory($this->db);
        $employee = $this->authorizedArchive($model, $params);
        if (!$employee) {
            $_SESSION['error'] = 'የተመረጠው የመልቀቂያ ማህደር አልተገኘም።';
            header('Location: ' . rtrim($_ENV['BASE_URL'], '/') . '/employee-separation-requests');
            return;
        }

        $uuid = $employee['uuid'];
        $organization = $employee['organization_id'];
        $branch = $employee['branch_id'];
        $leave = new Anual_rest_Model($this->db);
        $history = $model->relatedHistory($uuid);
        $history['documents'] = (new ScholarshipModel($this->db))->getDocumentByEmpId($uuid);
        $history['experiences'] = (new ExperienceModel($this->db))->getEmployeeExperiences($uuid);
        $history['leaveBalances'] = $leave->fetchForEmployee($organization, $branch, $uuid, includeArchived: true);
        $history['leaveUsages'] = $leave->fetchUsageHistory($organization, $branch, $uuid, includeArchived: true);
        $guarantor = (new EmployeeGuarantor($this->db))->getByEmployeeId($uuid);

        header('Cache-Control: private, no-store');
        $this->render('employee-separation-archive', compact('employee', 'guarantor', 'history'));
    }

    // HTTP route /employee-separation-archive-file (registered in the router).
    public function attachment(array $params = []): void
    {
        $model = new EmployeeArchiveHistory($this->db);
        $employee = $this->authorizedArchive($model, $params);
        $kind = $_GET['kind'] ?? '';
        $id = $_GET['attachment'] ?? '';
        if (!$employee || !is_string($kind) || !is_string($id)) {
            http_response_code(404);
            return;
        }

        $attachment = $model->findAttachment($employee, $kind, $id);
        if (!$attachment) {
            http_response_code(404);
            return;
        }

        $name = $attachment['file'];
        $folder = realpath(dirname(__DIR__, 2) . '/storage/uploads/' . $attachment['folder']);
        $file = $folder && basename(str_replace('\\', '/', $name)) === $name
            ? realpath($folder . DIRECTORY_SEPARATOR . $name) : false;
        if (!$file || dirname($file) !== $folder || !is_file($file)) {
            http_response_code(404);
            return;
        }

        $type = mime_content_type($file) ?: 'application/octet-stream';
        $disposition = in_array($type, ['image/png', 'image/jpeg', 'application/pdf'], true) ? 'inline' : 'attachment';
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: ' . $type);
        header('Content-Length: ' . filesize($file));
        header("Content-Disposition: {$disposition}; filename*=UTF-8''" . rawurlencode($name));
        readfile($file);
    }

    private function authorizedArchive(EmployeeArchiveHistory $model, array $params): array|false
    {
        AuthHelper::checkRole(['hr_director', 'hr_officer']);
        $organization = $_SESSION['user']['organization_id'] ?? '';
        $branch = $_SESSION['user']['branch_id'] ?? '';
        $id = $params['uuid'] ?? '';
        return $organization && $branch && is_string($id) && Uuid::isValid($id)
            ? $model->findBySeparation($organization, $branch, $id) : false;
    }
}
