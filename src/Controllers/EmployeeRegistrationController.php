<?php
// Employee entry, position assignment, profile/edit, onboarding approval and deletion approval/restoration. EmployeeRegistration owns persistence; FileUploadTrait handles documents.
namespace App\Controllers;
use DateTime;
use App\Models\EmployeeRegistration;
use App\Models\User;
use App\Models\Position;
use App\Models\EmployeeGuarantor;
use App\Helpers\AuthHelper;
use Ramsey\Uuid\Uuid;
use \App\Traits\FileUploadTrait;
class EmployeeRegistrationController extends BaseController {
    use FileUploadTrait;

    private const EMPLOYEE_FILES = [
        'employee_image' => ['images', 'የሰራተኛው ፎቶ', 5],
        'employee_file201' => ['documents', 'የ201 ፋይል', 150],
        'guarantor_letter' => ['documents', 'የተያዥ ደብዳቤ', 150],
    ];

    // HTTP route /employee-active (registered in the router).
    public function showForm() {
         AuthHelper::checkRole(['hr_director', 'hr_officer']);
        $user = $_SESSION['user'] ?? [];
        $branchId = $user['branch_id'] ?? null;
        $organizationId = $user['organization_id'] ?? null;

        $jobs = [];
        if ($branchId) {
            $positionModel = new \App\Models\Position($this->db);
            $jobs = $positionModel->getActiveJobsByBranch($branchId);
        }

        $employees = [];
        if ($organizationId && $branchId) {
            $employeeModel = new EmployeeRegistration($this->db);
            $employees = $employeeModel->getEmployeesByBranch($organizationId, $branchId);
        }

        $data = [
            'title' => 'HRM - የሰራተኛ መመዝገቢያ',
            'user'  => $user,
            'jobs'  => $jobs,
            'employees' => $employees,
        ];

        $this->render('employee-active', $data);
    }


    // HTTP route /employee-edit (registered in the router).
    public function showEditForm($params = []){
   
           AuthHelper::checkRole(['hr_director', 'hr_officer']);
         $uuid = $params['uuid'] ?? ($_GET['uuid'] ?? null);

    // Get source from URL segment (record_id holds it)
    $source = $params['record_id'] ?? 'employee-registration';
    $allowedSources = ['employee-registration', 'employee-active'];
    if (!in_array($source, $allowedSources)) {
        $source = 'employee-registration';
    }

    $redirectUrl = rtrim($_ENV['BASE_URL'], '/') . '/' . $source;
        if (!$uuid) {
           header("Location: " . $redirectUrl);
        exit();
            exit();
        }

        $user = $_SESSION['user'] ?? [];
        $branchId = $user['branch_id'] ?? null;
        $organizationId = $user['organization_id'] ?? null;

        if (!$organizationId || !$branchId) {
            $_SESSION['error'] = 'የሰራተኛውን የድርጅት እና የቅርንጫፍ መረጃ ከስር ያስገቡ።';
           header("Location: " . $redirectUrl);
        exit();
            exit();
        }

        $employeeModel = new EmployeeRegistration($this->db);
        $employee = $employeeModel->getEmployeeByUuid($uuid);

        if (!$employee) {
            $_SESSION['error'] = 'ሰራተኛ አልተገኘም።';
          header("Location: " . $redirectUrl);
        exit();
            exit();
        }
        $positionModel = new \App\Models\Position($this->db);
        // Get available jobs (active + current job)
        $availableJobs = $positionModel->getActiveJobsByBranch($branchId, $employee['job_property_id']);

        $guarantorModel = new EmployeeGuarantor($this->db);
    $guarantor      = $guarantorModel->getByEmployeeId($uuid); // null if no guarantor

          $data = [
        'title'         => 'HRM - የሰራተኛ ማስተካከያ',
        'user'          => $user,
        'employee'      => $employee,
        'availableJobs' => $availableJobs,
        'params'        => $params,   // ← add this
        'source'        => $source,   // ← add this for convenience,
        'guarantor'     => $guarantor, // ← add guarantor data
        'uploadLimits'  => $this->employeeUploadLimits(),
    ];

        $this->render('employee-edit', $data);
    }

// HTTP route /employee-edit-save (registered in the router).
public function handleEdit($params = []) {
    AuthHelper::checkRole(['hr_director', 'hr_officer']);

    $source = $_POST['source'] ?? $_GET['source'] ?? '';
    $uuid   = $_POST['uuid'] ?? null;

    $allowedSources = ['employee-registration', 'employee-active'];
    if (!in_array($source, $allowedSources, true)) {
        $source = 'employee-registration';
    }

    $redirectUrl = rtrim($_ENV['BASE_URL'], '/') . '/' . $source;

    // An oversized POST also drops the hidden employee ID.
    $this->checkEmployeeUploads($redirectUrl);
    if (!$uuid) {
        $_SESSION['error'] = 'የሰራተኛው መለያ አልተገኘም። እባክዎ ቅጹን እንደገና ይክፈቱ።';
        header("Location: " . $redirectUrl);
        exit();
    }

    $user           = $_SESSION['user'] ?? [];
    $organizationId = $user['organization_id'] ?? null;
    $branchId       = $user['branch_id'] ?? null;

    if (!$organizationId || !$branchId || empty($user['id'])) {
        $_SESSION['error'] = 'የሰራተኛውን የድርጅት እና የቅርንጫፍ መረጃ ከስር ያስገቡ።';
        header("Location: " . $redirectUrl);
        exit();
    }

    $employeeModel   = new EmployeeRegistration($this->db);
    $currentEmployee = $employeeModel->getEmployeeByUuid($uuid);

    if (!$currentEmployee) {
        $_SESSION['error'] = 'ሰራተኛ አልተገኘም።';
        header("Location: " . $redirectUrl);
        exit();
    }

    $approvedAssignmentStart = $currentEmployee['approved_assignment_start_date'] ?? null;
    $validationData = $_POST;
    if ($approvedAssignmentStart) {
        $validationData['date_of_employed'] = $currentEmployee['original_hire_date'] ?? $currentEmployee['date_of_employed'];
    }
    $validationErrors = $this->validateEmployeeData($validationData);
    if (!empty($validationErrors)) {
        $_SESSION['error'] = implode('<br>', $validationErrors);
        header("Location: " . $redirectUrl);
        exit();
    }

    $oldJobId   = $currentEmployee['job_property_id'];
    $newJobId   = trim($_POST['job_property_id'] ?? '');
    $expectedJobId = $_POST['original_job_property_id'] ?? $oldJobId;
    if ($expectedJobId !== $oldJobId || ($currentEmployee['status'] === 'inactive' && $newJobId !== $oldJobId)) {
        $_SESSION['error'] = 'የሠራተኛውን የመደብ መረጃ ከፍተው ያረጋግጡ።';
        header("Location: " . $redirectUrl);
        exit();
    }
    $employeeId = trim($currentEmployee['employee_id']);

    $uploads = [];
    try {
        $positionModel = new Position($this->db);
        $position      = $positionModel->getPositionById($newJobId);

        if (!$position) {
            $_SESSION['error'] = "የተመረጠው የስራ መደብ ሊገኝ አልቻለም።";
            header("Location: " . $redirectUrl);
            exit();
        }

        if (empty(trim($position['job_identifier_no'] ?? ''))) {
            $_SESSION['error'] = "የስራ መደቡ መለያ ቁጥር አልተገኘም። እባክዎ መደቡን ያረጋግጡ።";
            header("Location: " . $redirectUrl);
            exit();
        }

        // ── Guarantor handling ────────────────────────────────────────────────
        $guarantorModel    = new EmployeeGuarantor($this->db);
        $existingGuarantor = $guarantorModel->getByEmployeeId($uuid);
        $guarantorData     = null;

        $needsGuarantor = $position['wastna'] === 'ተያዥ የሚያስፈልገዉ';
        if ($needsGuarantor) {
            $guarantorName  = trim($_POST['guarantor_name'] ?? '');
            $guarantorPhone = trim($_POST['guarantor_phone'] ?? '');

            if (empty($guarantorName) || empty($guarantorPhone)) {
                $_SESSION['error'] = "የተያዥ ሙሉ ስም እና ስልክ ቁጥር ያስገቡ።";
                header("Location: " . $redirectUrl);
                exit();
            }

            if (empty($existingGuarantor['guarantor_letter'])
                && ($_FILES['guarantor_letter']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                $_SESSION['error'] = 'እባክዎ የዋስትና ደብዳቤ ያስገቡ።';
                header("Location: " . $redirectUrl);
                exit();
            }
        }

        $uploads = $this->storeEmployeeUploads($needsGuarantor, $redirectUrl);
        $imageName = $uploads['employee_image'] ?? $currentEmployee['employee_image'];
        $file201Name = $uploads['employee_file201'] ?? $currentEmployee['employee_file201'];
        if ($needsGuarantor) {
            $guarantorData = [
                'id'              => $existingGuarantor['id'] ?? Uuid::uuid4()->toString(),
                'employee_id'     => $uuid,
                'guarantor_name'  => $guarantorName,
                'guarantor_phone' => $guarantorPhone,
                'guarantor_letter'=> $uploads['guarantor_letter'] ?? $existingGuarantor['guarantor_letter'],
            ];
        }

        // ── Build $data ───────────────────────────────────────────────────────
        $data = [
            'employee_id'           => $oldJobId === $newJobId ? $employeeId : trim($position['job_identifier_no']),
            'pension_number'        => trim($_POST['pension_number'] ?? '') ?: null,
            'first_name'            => trim($_POST['first_name'] ?? ''),
            'father_name'           => trim($_POST['father_name'] ?? ''),
            'g_father_name'         => trim($_POST['g_father_name'] ?? ''),
            'mother_name'           => trim($_POST['mother_name'] ?? ''),
            'sex'                   => $_POST['sex'] ?? 'Male',
            'birth_date'            => trim($_POST['birth_date'] ?? '') ?: null,
            'phone_number'          => trim($_POST['phone_number'] ?? '') ?: null,
            'yegabcha_huneta'       => trim($_POST['yegabcha_huneta'] ?? ''),
            'job_property_id'       => $newJobId,
            'date_of_employed'      => $approvedAssignmentStart ?? (trim($_POST['date_of_employed'] ?? '') ?: null),
            'level_of_education'    => trim($_POST['level_of_education'] ?? ''),
            'department'            => trim($_POST['department'] ?? '') ?: null,
            'employment_situation'  => trim($_POST['employment_situation'] ?? ''),
            'immidate_boss'         => trim($_POST['immidate_boss'] ?? '') ?: null,
            'experience'            => trim($_POST['experience'] ?? '') ?: null,
            'annual_rest'           => isset($_POST['annual_rest']) ? (int) $_POST['annual_rest'] : 0,
            'displin_situation'     => trim($_POST['displin_situation'] ?? ''),
            'competency_situation'  => trim($_POST['competency_situation'] ?? '') ?: null,
            'effeciency'            => $this->normalizeDecimal($_POST['effeciency'] ?? null),
            'level_of_effeciency'   => trim($_POST['level_of_effeciency'] ?? '') ?: null,
            'no_of_files_in_folder' => isset($_POST['no_of_files_in_folder']) ? (int) $_POST['no_of_files_in_folder'] : 0,
            'employee_image'        => $imageName,
            'employee_file201'      => $file201Name,
            'remark'                => trim($_POST['remark'] ?? '') ?: null,
        ];

        $removeGuarantor = !$needsGuarantor && !empty($existingGuarantor);
        $saved = $employeeModel->updateEmployee($uuid, $data, $guarantorData, $removeGuarantor, $expectedJobId);
    } catch (\PDOException $e) {
        error_log("Employee Edit Error: " . $e->getMessage());
        $saved = false;
    }

    if (!$saved) {
        $this->cleanupFiles($uploads);
        $_SESSION['error'] = 'የሰራተኛ ማስተካከያ ሂደት አልተሳካም።';
        header("Location: " . $redirectUrl);
        exit();
    }

    // The previous letter must stay available until the employee update commits.
    $this->cleanupUploadedFile(
        isset($uploads['guarantor_letter']) || $removeGuarantor,
        $existingGuarantor['guarantor_letter'] ?? null
    );

    if ($oldJobId != $newJobId) {
        \App\Helpers\AuditHelper::log(
            action:     'employee_job_changed',
            entityType: 'employee',
            entityId:   $uuid,
            oldValues:  null,
            newValues:  [
                'old_job_id'  => $oldJobId,
                'new_job_id'  => $newJobId,
                'employee_id' => $employeeId,
                'changed_by'  => $user['id'],
            ],
            metadata: ['change_type' => 'job_assignment']
        );
    }

    // ── ADD: Guarantor audit ──────────────────────────────────────
    if ($guarantorData) {
        $action = $existingGuarantor ? 'guarantor_updated' : 'guarantor_added';
        \App\Helpers\AuditHelper::log(
            action:     $action,
            entityType: 'employee',
            entityId:   $uuid,
            oldValues:  $existingGuarantor ? [
                'name'  => $existingGuarantor['guarantor_name'],
                'phone' => $existingGuarantor['guarantor_phone'],
            ] : null,
            newValues:  [
                'name'  => $guarantorData['guarantor_name'],
                'phone' => $guarantorData['guarantor_phone'],
            ],
            metadata: ['changed_by' => $user['id']]
        );
    } elseif ($removeGuarantor) {
        \App\Helpers\AuditHelper::log(
            action:     'guarantor_removed',
            entityType: 'employee',
            entityId:   $uuid,
            oldValues:  ['name' => $existingGuarantor['guarantor_name']],
            newValues:  null,
            metadata:   ['reason' => 'job_no_longer_requires_guarantor', 'changed_by' => $user['id']]
        );
    }

    // ── ADD: File replacement audit ───────────────────────────────
    if ($imageName !== $currentEmployee['employee_image']) {
        \App\Helpers\AuditHelper::log(
            action:     'employee_image_replaced',
            entityType: 'employee',
            entityId:   $uuid,
            oldValues:  ['file' => $currentEmployee['employee_image']],
            newValues:  ['file' => $imageName],
            metadata:   ['changed_by' => $user['id']]
        );
    }

    if ($file201Name !== $currentEmployee['employee_file201']) {
        \App\Helpers\AuditHelper::log(
            action:     'employee_file201_replaced',
            entityType: 'employee',
            entityId:   $uuid,
            oldValues:  ['file' => $currentEmployee['employee_file201']],
            newValues:  ['file' => $file201Name],
            metadata:   ['changed_by' => $user['id']]
        );
    }

    $_SESSION['success'] = 'ሰራተኛው መረጃ በትክክል ተስተካከለ።';

    header("Location: " . $redirectUrl);
    exit();
}

    private function employeeUploadLimits(): array {
        $fileLimit = $this->iniSizeInBytes('upload_max_filesize') ?: PHP_INT_MAX;
        $limits = ['post' => $this->iniSizeInBytes('post_max_size')];
        foreach (self::EMPLOYEE_FILES as $field => [, , $maxMB]) {
            $limits[$field] = min($maxMB * 1024 * 1024, $fileLimit);
        }
        return $limits;
    }

    // Check the submitted document sizes and upload status before storing the files.
    private function checkEmployeeUploads(string $redirectUrl): void {
        // PHP discards both $_POST and $_FILES when the request exceeds post_max_size.
        $limits = $this->employeeUploadLimits();
        if ($limits['post'] > 0 && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $limits['post']) {
            $maxMB = $limits['post'] / 1024 / 1024;
            $_SESSION['error'] = "የቅጹና የፋይሎቹ አጠቃላይ መጠን ከ{$maxMB} MB በልጧል። እባክዎ የፋይሎቹን መጠን ይቀንሱና እንደገና ይሞክሩ።";
            header("Location: " . $redirectUrl);
            exit();
        }

        foreach (self::EMPLOYEE_FILES as $field => [, $label]) {
            $file = $_FILES[$field] ?? [];
            $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                || ($file['size'] ?? 0) > $limits[$field]) {
                $maxMB = $limits[$field] / 1024 / 1024;
                $_SESSION['error'] = "{$label} ከ{$maxMB} MB መብለጥ የለበትም።";
            } elseif ($error !== UPLOAD_ERR_OK) {
                $_SESSION['error'] = "{$label} መጫን አልተቻለም። እባክዎ እንደገና ይሞክሩ።";
            } else {
                continue;
            }
            header("Location: " . $redirectUrl);
            exit();
        }
    }

    // Required fields have already been checked. Only an omitted file can keep its old value.
    // Use the shared upload handling and record stored paths for registration/edit.
    private function storeEmployeeUploads(bool $needsGuarantor, string $redirectUrl): array {
        $uploads = [];
        foreach (self::EMPLOYEE_FILES as $field => [$folder, $label]) {
            if (($field === 'guarantor_letter' && !$needsGuarantor)
                || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }

            $fileName = $this->uploadFile($field, $folder);
            if ($fileName === null) {
                $this->cleanupFiles($uploads);
                $_SESSION['error'] = "{$label} ማስቀመጥ አልተቻለም። የፋይሉን አይነት ያረጋግጡና እንደገና ይሞክሩ።";
                header("Location: " . $redirectUrl);
                exit();
            }
            $uploads[$field] = $fileName;
        }
        return $uploads;
    }

    private function iniSizeInBytes(string $setting): int {
        $value = trim(ini_get($setting));
        if (function_exists('ini_parse_quantity')) {
            return ini_parse_quantity($value);
        }

        // PHP 8.1 has no ini_parse_quantity().
        return (int) $value * match (strtolower(substr($value, -1))) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };
    }

    // HTTP route /employee-registration-save (registered in the router).
    public function handleRegistration() {
    AuthHelper::checkRole(['hr_director', 'hr_officer']);

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
        exit();
    }

    $user           = $_SESSION['user'] ?? [];
    $organizationId = $user['organization_id'] ?? null;
    $branchId       = $user['branch_id'] ?? null;

    if (!$organizationId || !$branchId || empty($user['id'])) {
        $_SESSION['error'] = 'የሰራተኛውን የድርጅት እና የቅርንጫፍ መረጃ ከስር ያስገቡ።';
        header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
        exit();
    }

    $redirectUrl = rtrim($_ENV['BASE_URL'], '/') . '/employee-registration';
    $this->checkEmployeeUploads($redirectUrl);

    $validationErrors = $this->validateEmployeeData($_POST);
    if (!empty($validationErrors)) {
        $_SESSION['error'] = implode('<br>', $validationErrors);
        header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
        exit();
    }

    if (empty($_FILES['employee_image']['name']) || $_FILES['employee_image']['error'] === UPLOAD_ERR_NO_FILE) {
        $_SESSION['error'] = 'እባክዎ የሰራተኛ ፎቶ ይምረጡ።';
        header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
        exit();
    }

    if (empty($_FILES['employee_file201']['name']) || $_FILES['employee_file201']['error'] === UPLOAD_ERR_NO_FILE) {
        $_SESSION['error'] = 'እባክዎ የሰራተኛ የ201 ፋይል ይምረጡ።';
        header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
        exit();
    }

    // Check the position and guarantor before storing any files.
    $uploads = [];
    try {
        $positionModel = new Position($this->db);
        $position      = $positionModel->getPositionById(trim($_POST['job_property_id'] ?? ''));

        if (!$position) {
            $_SESSION['error'] = "የተመረጠው የስራ መደብ ሊገኝ አልቻለም።";
            header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
            exit();
        }

        if (empty(trim($position['job_identifier_no'] ?? ''))) {
            $_SESSION['error'] = "የስራ መደቡ መለያ ቁጥር አልተገኘም። እባክዎ መደቡን ያረጋግጡ።";
            header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
            exit();
        }

        $guarantorName   = null;
        $guarantorPhone  = null;
        $needsGuarantor = $position['wastna'] === 'ተያዥ የሚያስፈልገዉ';

        if ($needsGuarantor) {
            $guarantorName  = trim($_POST['guarantor_name'] ?? '');
            $guarantorPhone = trim($_POST['guarantor_phone'] ?? '');

            if (empty($guarantorName) || empty($guarantorPhone)) {
                $_SESSION['error'] = "የተያዥ ሙሉ ስም እና ስልክ ቁጥር ያስገቡ።";
                header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
                exit();
            }
                        // ── ADD: phone format check ───────────────────────────────────────
if (!preg_match('/^[0-9]{10}$/', $guarantorPhone)) {
    $_SESSION['error'] = 'የተያዥ ስልክ ቁጥር ትክክለኛ 10 አሃዝ መሆን አለበት።';
    header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
    exit();
}

            if (empty($_FILES['guarantor_letter']['name']) || $_FILES['guarantor_letter']['error'] === UPLOAD_ERR_NO_FILE) {
                $_SESSION['error'] = 'እባክዎ የሰራተኛ ተያዥ ፋይል ይምረጡ።';
                header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
                exit();
            }
        }

        $uploads = $this->storeEmployeeUploads($needsGuarantor, $redirectUrl);

        // Build employee and guarantor records.
        $employeeUuid = Uuid::uuid4()->toString();

        $data = [
            'uuid'                  => $employeeUuid,
            'employee_id'           => trim($position['job_identifier_no']),
            'pension_number'        => trim($_POST['pension_number'] ?? '') ?: null,
            'first_name'            => trim($_POST['first_name'] ?? ''),
            'father_name'           => trim($_POST['father_name'] ?? ''),
            'g_father_name'         => trim($_POST['g_father_name'] ?? ''),
            'mother_name'           => trim($_POST['mother_name'] ?? ''),
            'sex'                   => $_POST['sex'] ?? 'Male',
            'birth_date'            => trim($_POST['birth_date'] ?? '') ?: null,
            'phone_number'          => trim($_POST['phone_number'] ?? '') ?: null,
            'yegabcha_huneta'       => trim($_POST['yegabcha_huneta'] ?? ''),
            'organization_id'       => $organizationId,
            'branch_id'             => $branchId,
            'job_property_id'       => trim($_POST['job_property_id'] ?? ''),
            'date_of_employed'      => trim($_POST['date_of_employed'] ?? '') ?: null,
            'level_of_education'    => trim($_POST['level_of_education'] ?? ''),
            'department'            => trim($_POST['department'] ?? '') ?: null,
            'employment_situation'  => trim($_POST['employment_situation'] ?? ''),
            'immidate_boss'         => trim($_POST['immidate_boss'] ?? '') ?: null,
            'experience' => trim($_POST['experience'] ?? '') ?: null,
            'annual_rest'           => isset($_POST['annual_rest']) ? (int) $_POST['annual_rest'] : 0,
            'displin_situation'     => trim($_POST['displin_situation'] ?? ''),
            'competency_situation'  => trim($_POST['competency_situation'] ?? '') ?: null,
            'effeciency'            => $this->normalizeDecimal($_POST['effeciency'] ?? null),
            'level_of_effeciency'   => trim($_POST['level_of_effeciency'] ?? '') ?: null,
            'no_of_files_in_folder' => isset($_POST['no_of_files_in_folder']) ? (int) $_POST['no_of_files_in_folder'] : 0,
            'employee_image'        => $uploads['employee_image'],
            'employee_file201'      => $uploads['employee_file201'],
            'remark'                => trim($_POST['remark'] ?? '') ?: null,
            'reg_by'                => $user['id'],
        ];

        $guarantorData = null;
        if ($needsGuarantor) {
            $guarantorData = [
                'id'              => Uuid::uuid4()->toString(),
                'employee_id'     => $employeeUuid,
                'guarantor_name'  => $guarantorName,
                'guarantor_phone' => $guarantorPhone,
                'guarantor_letter'=> $uploads['guarantor_letter'],
            ];
        }

        $employeeModel = new EmployeeRegistration($this->db);

        if ($employeeModel->createEmployee($data, $guarantorData)) {
            \App\Helpers\AuditHelper::log('employee_registered', 'employee', $employeeUuid, null, [
                'employee_id'     => $data['employee_id'],
                'first_name'      => $data['first_name'],
                'father_name'     => $data['father_name'],
                'g_father_name'   => $data['g_father_name'],
                'job_property_id' => $data['job_property_id'],
                'organization_id' => $data['organization_id'],
                'branch_id'       => $data['branch_id'],
            ]);

            $_SESSION['success'] = 'ሰራተኛው መረጃ በትክክል ተመዝግቧል።';
        } else {
            $this->cleanupFiles($uploads);
            $_SESSION['error'] = 'የሰራተኛ መመዝገቢያ ሂደት አልተሳካም።';
        }

    } catch (\PDOException $e) {
        $this->cleanupFiles($uploads);
        error_log("Employee Registration Error: " . $e->getMessage());
        $_SESSION['error'] = "ምዝገባው አልተሳካም። እንደገና ይሞክሩ።";
    }

    header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
    exit();
}

// ── Helper: delete uploaded files on failure ─────────────────────────────────
    private function cleanupFiles(array $uploads): void {
        foreach ($uploads as $field => $fileName) {
            $this->cleanupUploadedFile(true, $fileName, self::EMPLOYEE_FILES[$field][0]);
        }
    }

    private function normalizeDecimal($value): ?string {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $normalized = str_replace([',', ' '], ['.', ''], trim($value));
        return is_numeric($normalized) ? $normalized : null;
    }


    // Validate employee profile fields before storing employee/job information.
    private function validateEmployeeData(array $data): array {
        $errors = [];

        // Required field validations
        $requiredFields = [
            'first_name' => 'ስም',
            'father_name' => 'የአባት ስም',
            'g_father_name' => 'የአያት ስም',
            'mother_name' => 'የእናት ሙሉ ስም',
            'sex' => 'ጾታ',
            'birth_date' => 'የትውልድ ቀን',
            'eth_birth_date'=> 'የትውልድ ቀን',
            'phone_number' => 'ስልክ ቁጥር',
            'yegabcha_huneta' => 'የጋብቻ ሁኔታ',
            'job_property_id' => 'የስራ መደብ',
            'level_of_education' => 'የትምህርት ደረጃ',
            'employment_situation' => 'የቅጥር ሁኔታ',
            'immidate_boss' => 'የቅርብ ተጠሪ',
            'displin_situation' => 'የዲሲፕሊን ሁኔታ',
            'date_of_employed' => 'የቅጥር ቀን',
            'eth_date_of_employed' => 'የቅጥር ቀን',
        ];

        foreach ($requiredFields as $field => $label) {
            if (empty(trim($data[$field] ?? ''))) {
                $errors[] = "$label አስፈላጊ ነው።";
            }
        }

        // Length validations
        $lengthValidations = [
            'first_name' => ['min' => 2, 'max' => 50, 'label' => 'ስም'],
            'father_name' => ['min' => 2, 'max' => 50, 'label' => 'የአባት ስም'],
            'g_father_name' => ['min' => 2, 'max' => 50, 'label' => 'የአያት ስም'],
            'mother_name' => ['min' => 2, 'max' => 100, 'label' => 'የእናት ሙሉ ስም'],
            'yegabcha_huneta' => ['min' => 2, 'max' => 50, 'label' => 'የጋብቻ ሁኔታ'],
            'level_of_education' => ['min' => 2, 'max' => 100, 'label' => 'የትምህርት ደረጃ'],
            'employment_situation' => ['min' => 2, 'max' => 100, 'label' => 'Employment Situation'],
            'displin_situation' => ['min' => 2, 'max' => 100, 'label' => 'የዲሲፕሊን ሁኔታ']
        ];

        foreach ($lengthValidations as $field => $config) {
            $value = trim($data[$field] ?? '');
            if (!empty($value)) {
                $length = strlen($value);
                if ($length < $config['min']) {
                    $errors[] = "{$config['label']} ቢያንስ {$config['min']}  ፊደል መሆን አለበት።";
                }
                if ($length > $config['max']) {
                    $errors[] = "{$config['label']} {$config['max']}  ፊደል ከመብለጫ ቀር መሆን አለበት።";
                }
            }
        }

        // Date validations
        if (!empty($data['birth_date'])) {
            if (!strtotime($data['birth_date'])) {
                $errors[] = "የትውልድ ቀን ትክክለኛ ቀን መሆን አለበት።";
            } else {
                $birthDate = new DateTime($data['birth_date']);
                $today = new DateTime();
                $age = $today->diff($birthDate)->y;
                if ($age < 18 || $age > 65) {
                    $errors[] = "የሰራተኛ እድሜ ከ18 እስከ 65 አመት መሆን አለበት።";
                }
            }
        }

      if (!empty($data['date_of_employed']) && !empty($data['birth_date'])) {
    if (!strtotime($data['date_of_employed'])) {
        $errors[] = "የቅጥር ቀን ትክክለኛ ቀን መሆን አለበት።";
    } elseif (strtotime($data['date_of_employed']) > strtotime('today')) {
        $errors[] = "የቅጥር ቀን ወደፊት ሊሆን አይችልም።";
    } elseif (strtotime($data['date_of_employed']) <= strtotime($data['birth_date'])) {
        $errors[] = "የቅጥር ቀን ከልደት ቀን በኋላ መሆን አለበት።";
    } elseif (strtotime($data['date_of_employed']) < strtotime('+18 years', strtotime($data['birth_date']))) {
        $errors[] = "ሰራተኛው ሲቀጠር ቢያንስ 18 ዓመት መሆን አለበት።";
    }
}

        // Phone number validation
        if (!empty($data['phone_number'])) {
            if (!preg_match('/^[0-9]{10}$/', $data['phone_number'])) {
                $errors[] = "ስልክ ቁጥር ትክክለኛ 10 አሃዝ መሆን አለበት።";
            }
        }

        // Numeric validations
        if (isset($data['annual_rest']) && $data['annual_rest'] !== '') {
            $annualRest = (int)$data['annual_rest'];
            if ($annualRest < 0 || $annualRest > 365) {
                $errors[] = "የዓመት እረፍት ከ0 እስከ 365 መሆን አለበት።";
            }
        }

        if (isset($data['effeciency']) && $data['effeciency'] !== '') {
            $efficiency = (float)str_replace([',', ' '], ['.', ''], $data['effeciency']);
            if ($efficiency < 0 || $efficiency > 100) {
                $errors[] = "Efficiency ከ0 እስከ 100 መሆን አለበት።";
            }
        }

        if (isset($data['no_of_files_in_folder']) && $data['no_of_files_in_folder'] !== '') {
            $filesCount = (int)$data['no_of_files_in_folder'];
            if ($filesCount < 0) {
                $errors[] = "የማህደር የፋይል ብዛት 0 ወይም ከዚህ በላይ መሆን አለበት።";
            }
        }

        // Sex validation
        if (!empty($data['sex']) && !in_array($data['sex'], ['Male', 'Female'])) {
            $errors[] = "ጾታ ትክክለኛ መሆን አለበት።";
        }

        // Remark length validation
        if (!empty($data['remark']) && strlen(trim($data['remark'])) > 500) {
            $errors[] = "Remark 500  ፊደል መብለጥ የለበትም።";
        }
        if (!empty($_POST['guarantor_phone'])) {
    if (!preg_match('/^[0-9]{10}$/', trim($_POST['guarantor_phone']))) {
        $errors[] = 'የተያዥ ስልክ ቁጥር ትክክለኛ 10 አሃዝ መሆን አለበት።';
    }
}

        return $errors;
    }
    // HTTP route /employee-views (registered in the router).
    public function employeeDetails($params = []) {
           AuthHelper::checkRole(['hr_director', 'hr_officer']);
        $uuid = $params['uuid'] ?? $_GET['uuid'] ?? null;
        if (!$uuid) {
            header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
            exit();
        }

        $user = $_SESSION['user'] ?? [];
        $branchId = $user['branch_id'] ?? null;
        $organizationId = $user['organization_id'] ?? null;

        if (!$organizationId || !$branchId) {
            $_SESSION['error'] = 'የሰራተኛውን የድርጅት እና የቅርንጫፍ መረጃ ከስር ያስገቡ።';
            header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
            exit();
        }

        $employeeModel = new EmployeeRegistration($this->db);
        $employee = $employeeModel->getEmployeeByUuid($uuid);

        if (!$employee) {
            $_SESSION['error'] = 'ሰራተኛ አልተገኘም።';
            header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
            exit();
        }
$guarantorModel = new EmployeeGuarantor($this->db);
    $guarantor      = $guarantorModel->getByEmployeeId($uuid); // null if no guarantor

        $data = [
            'title' => 'HRM - የሰራተኛ ማስተካከያ',
            'user'  => $user,
            'employee' => $employee,
            'guarantor' => $guarantor,
        ];

        $this->render('employee-views', $data);
    }
 // HTTP route /onBoardingEmployees (registered in the router).
 public function onboardingEmployees() {
    $user = $_SESSION['user'] ?? [];
    $organizationId = $user['organization_id'] ?? null;
    $branchId = $user['branch_id'] ?? null;
    AuthHelper::checkRole(['hr_director']);
    $employeeModel = new EmployeeRegistration($this->db);
    $count = $employeeModel->countOnboardingEmployees($organizationId, $branchId);

    header('Content-Type: application/json'); // <-- must be here
    echo json_encode(['count' => $count]);
    exit(); // <-- add this to stop any extra output
}
 // HTTP route /employee-registration (registered in the router).
 public function listofOnboardingEmployees() {
         AuthHelper::checkRole(['hr_director', 'hr_officer']);
        $user = $_SESSION['user'] ?? [];
        $branchId = $user['branch_id'] ?? null;
        $organizationId = $user['organization_id'] ?? null;

        $employees = [];
        if ($organizationId && $branchId) {
            $employeeModel = new EmployeeRegistration($this->db);
            $employees = $employeeModel->getOnboardingEmployees($organizationId, $branchId);
        }
$jobs = [];
        if ($branchId) {
            $positionModel = new \App\Models\Position($this->db);
            $jobs = $positionModel->getActiveJobsByBranch($branchId);
        }
        $data = [
            'title' => 'HRM - የሰራተኛ መመዝገቢያ',
            'user'  => $user,
            'jobs'  => $jobs,
            'employees' => $employees,
        ];

        $data['uploadLimits'] = $this->employeeUploadLimits();
        $this->render('employee-registration', $data);
    }
// HTTP route /employee-onboarding-views (registered in the router).
public function showOnBoardingForm($params = []) {
           AuthHelper::checkRole(['hr_director', 'hr_officer']);
        $uuid = $params['uuid'] ?? $_GET['uuid'] ?? null;
        if (!$uuid) {
            header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/login");
            exit();
        }

        $user = $_SESSION['user'] ?? [];
        $branchId = $user['branch_id'] ?? null;
        $organizationId = $user['organization_id'] ?? null;

        if (!$organizationId || !$branchId) {
            $_SESSION['error'] = 'የሰራተኛውን የድርጅት እና የቅርንጫፍ መረጃ ከስር ያስገቡ።';
            header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/login");
            exit();
        }

        $employeeModel = new EmployeeRegistration($this->db);
        $employee = $employeeModel->getEmployeeByUuid($uuid);

        if (!$employee) {
            $_SESSION['error'] = 'ሰራተኛ አልተገኘም።';
            header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
            exit();
        }
 $guarantorModel = new EmployeeGuarantor($this->db);
    $guarantor      = $guarantorModel->getByEmployeeId($uuid); // null if no guarantor

        $data = [
            'title' => 'HRM - የሰራተኛ ማስተካከያ',
            'user'  => $user,
            'employee' => $employee,
            'guarantor' => $guarantor,
        ];

        $this->render('employee-onboarding-views', $data);
    }
    
     // HTTP route /employee-onboadring-approve (registered in the router).
     public function handleOnboardingApproval() {
           AuthHelper::checkRole(['hr_director']);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-onboarding");
            exit();
        }

        $uuid = $_POST['uuid'] ?? null;
        if (!$uuid) {
            header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-onboarding");
            exit();
        }

        $user = $_SESSION['user'] ?? [];
        $userID = $user['id'] ?? null;
        $organizationId = $user['organization_id'] ?? null;
        $branchId = $user['branch_id'] ?? null;

        if (!$organizationId || !$branchId || empty($user['id'])) {
            $_SESSION['error'] = 'የሰራተኛውን የድርጅት እና የቅርንጫፍ መረጃ ከስር ያስገቡ።';
            header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
            exit();
        }


        // Get current employee to check for job change
        $employeeModel = new EmployeeRegistration($this->db);
        $currentEmployee = $employeeModel->getEmployeeByUuid($uuid);

        if (!$currentEmployee) {
            $_SESSION['error'] = 'ሰራተኛ አልተገኘም።';
            header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
            exit();
        }
        if ($employeeModel->approveOnBoardingEmployee($uuid, $userID)) {
            
               \App\Helpers\AuditHelper::log('employee_hiring_approved', 'employee', $uuid, null, [], ['change_type' => 'hiring_approved']);
          

            $_SESSION['success'] = 'ሰራተኛው መረጃ በትክክል ተስተካከለ።';
        } else {
            $_SESSION['error'] = 'የሰራተኛ ማስተካከያ ሂደት አልተሳካም።';
        }

        header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-registration");
        exit();
    }
// ================================================================
    // STAGE 1 — Officer requests deletion
    // ================================================================
    // HTTP route /request-employee-deletion (registered in the router).
    public function requestDeletion($params = []): void
    {
        AuthHelper::checkRole(['hr_officer', 'hr_director']);

        header('Content-Type: application/json');

        $input = json_decode(file_get_contents('php://input'), true);
        $uuid   = $input['id']               ?? null;
        $reason = trim($input['reason']      ?? '');
        $source = 'INDIVIDUAL';
        $password = $input['confirm_password'] ?? '';

        // Validate input
        if (!$uuid || !$reason || !$password || !$source) {
            echo json_encode([
                'status'  => 'error',
                'message' => 'ሁሉም መስኮች አስፈላጊ ናቸው።'
            ]);
            return;
        }

        $user           = $_SESSION['user'] ?? [];
        $organizationId = $user['organization_id'] ?? null;
        $branchId = $user['branch_id'] ?? null;

        if (!$organizationId || !$branchId) {
            echo json_encode([
                'status'  => 'error',
                'message' => 'ያልተፈቀደ ድርጊት።'
            ]);
            return;
        }

        // Verify password
        $userModel = new User($this->db);
        if (!$userModel->verifyPassword($user['id'], $password)) {
            echo json_encode([
                'status'  => 'error',
                'message' => 'ፓስዋርዱ ትክክል አይደለም።'
            ]);
            return;
        }

        $model           = new EmployeeRegistration($this->db);
        $currentEmployee = $model->findDeletionEmployee($uuid, $organizationId, $branchId);

        if (!$currentEmployee || !in_array((int) $currentEmployee['is_deleted'], [0, 3], true)) {
            echo json_encode([
                'status'  => 'error',
                'message' => 'ሠራተኛው ለስረዛ አልተገኘም ወይም የስረዛ ጥያቄ አለው።'
            ]);
            return;
        }


        try {
            $success = $model->requestDeletion($uuid, $organizationId, $branchId, [
                'deleted_by'       => $user['id'],
                'deletion_reason'  => $reason,
            ]);

            if (!$success) {
                throw new \Exception('የመሰረዝ ጥያቄ አልተሳካም።');
            }

            // Audit log — full employee data in oldValues
            $oldValues = $currentEmployee;
            unset($oldValues['password']); // never log passwords

            \App\Helpers\AuditHelper::log(
                action:     'deletion_requested',
                entityType: 'employee',
                entityId:   $uuid,
                oldValues:  $oldValues,
                newValues:  [
                    'is_deleted'      => 1,
                    'deleted_by'      => $user['id'],
                    'deletion_reason' => $reason,
                    'deletion_source' => $source,
                    'deleted_at'      => date('Y-m-d H:i:s'),
                ],
                metadata: [
                    'requested_by_name' => $user['first_name'] . ' ' . $user['grand_father_name'],
                    'requested_by_role' => $user['role'],
                    'ip_address'        => $_SERVER['REMOTE_ADDR'] ?? null,
                ]
            );


            echo json_encode([
                'status'  => 'success',
                'message' => 'የመሰረዝ ጥያቄ ለዳይሬክተር ተልኳል።'
            ]);

        } catch (\Exception $e) {
       
            echo json_encode([
                'status'  => 'error',
                'message' => $e->getMessage()
            ]);
        }
    }

// HTTP route /employee-deletions-request-count (registered in the router).
function countPendingDeletions() {
    AuthHelper::checkRole(['hr_director']);
    $user = $_SESSION['user'] ?? [];
    $branchId = $user['branch_id'] ?? null;
    $employeeModel = new EmployeeRegistration($this->db);
    $count = $employeeModel->countPendingDeletions($branchId);

    header('Content-Type: application/json'); // <-- must be here
    echo json_encode(['count' => $count]);
    exit(); // <-- add this to stop any extra output
}
  // ================================================================
    // Show pending deletions page (Director)
    // ================================================================
    // HTTP route /employee-deletion-requests (registered in the router).
    public function showPendingDeletions($params = []): void
    {
        AuthHelper::checkRole(['hr_director']);

        $user           = $_SESSION['user'] ?? [];
        $branchId = $user['branch_id'] ?? null;

        $model    = new EmployeeRegistration($this->db);
        $pending  = $model->getPendingDeletions($branchId);
        $approved = $model->getApprovedDeletions($branchId);
        $rejected = $model->getRejectedDeletions($branchId);

        $this->render('employee-deletion-requests', [
            'title'    => 'HRM - የመሰረዝ ጥያቄዎች',
            'user'     => $user,
            'pending'  => $pending,
            'approved' => $approved,
            'rejected' => $rejected,
            'restoreCsrfToken' => $_SESSION['employee_deletion_restore_csrf'] ??= bin2hex(random_bytes(32)),
        ]);
    }

 // ================================================================
    // STAGE 2 — Director approves deletion
    // ================================================================
    // HTTP route /approve-employee-deletion (registered in the router).
    public function approveDeletion($params = []): void
    {
        AuthHelper::checkRole(['hr_director']);

        header('Content-Type: application/json');

        $input    = json_decode(file_get_contents('php://input'), true);
        $uuid     = $input['id']               ?? null;
        $password = $input['confirm_password'] ?? '';
        $reason   = trim($input['reason']      ?? '');

        if (!$uuid || !$password) {
            echo json_encode([
                'status'  => 'error',
                'message' => 'ሁሉም መስኮች አስፈላጊ ናቸው።'
            ]);
            return;
        }

        $user = $_SESSION['user'] ?? [];
        $organizationId = (string) ($user['organization_id'] ?? '');
        $branchId = (string) ($user['branch_id'] ?? '');

        // Verify director password
        $userModel = new User($this->db);
        if (!$userModel->verifyPassword($user['id'], $password)) {
            echo json_encode([
                'status'  => 'error',
                'message' => 'ፓስዋርዱ ትክክል አይደለም።'
            ]);
            return;
        }

        $model           = new EmployeeRegistration($this->db);
        $currentEmployee = $model->findDeletionEmployee($uuid, $organizationId, $branchId);

        if (!$currentEmployee || (int) $currentEmployee['is_deleted'] !== 1) {
            echo json_encode([
                'status'  => 'error',
                'message' => 'ሰራተኛ አልተገኘም ወይም ጥያቄው ትክክል አይደለም።'
            ]);
            return;
        }


        try {
            $success = $model->approveDeletion($uuid, $organizationId, $branchId, [
                'approved_by' => $user['id'],
            ]);

            if (!$success) {
                throw new \Exception('ማፅደቅ አልተሳካም።');
            }

            // Audit log
            $oldValues = $currentEmployee;
            unset($oldValues['password']);

            \App\Helpers\AuditHelper::log(
                action:     'deletion_approved',
                entityType: 'employee',
                entityId:   $uuid,
                oldValues:  $oldValues,
                newValues:  [
                    'is_deleted'             => 2,
                    'deletion_approved_by'   => $user['id'],
                    'deletion_approved_at'   => date('Y-m-d H:i:s'),
                ],
                metadata: [
                    'approved_by_name'    => $user['first_name'] . ' ' . $user['father_name'],
                    'approved_by_role'    => $user['role'],
                    'original_deleted_by' => $currentEmployee['deleted_by'],
                    'original_reason'     => $currentEmployee['deletion_reason'],
                    'ip_address'          => $_SERVER['REMOTE_ADDR'] ?? null,
                ]
            );

           
            echo json_encode([
                'status'  => 'success',
                'message' => 'የሠራተኛው ስረዛ ጸድቋል።'
            ]);

        } catch (\Exception $e) {
            echo json_encode([
                'status'  => 'error',
                'message' => $e->getMessage()
            ]);
        }
    }

    // ================================================================
    // STAGE 3 — Director rejects deletion
    // ================================================================
    // HTTP route /reject-employee-deletion (registered in the router).
    public function rejectDeletion($params = []): void
    {
        AuthHelper::checkRole(['hr_director']);

        header('Content-Type: application/json');

        $input            = json_decode(file_get_contents('php://input'), true);
        $uuid             = $input['id']               ?? null;
        $password         = $input['confirm_password'] ?? '';
        $rejectionReason  = trim($input['reason']      ?? '');

        if (!$uuid || !$password || !$rejectionReason) {
            echo json_encode([
                'status'  => 'error',
                'message' => 'ሁሉም መስኮች አስፈላጊ ናቸው።'
            ]);
            return;
        }

        $user = $_SESSION['user'] ?? [];
        $organizationId = (string) ($user['organization_id'] ?? '');
        $branchId = (string) ($user['branch_id'] ?? '');

        // Verify director password
        $userModel = new User($this->db);
        if (!$userModel->verifyPassword($user['id'], $password)) {
            echo json_encode([
                'status'  => 'error',
                'message' => 'ፓስዋርዱ ትክክል አይደለም።'
            ]);
            return;
        }

        $model           = new EmployeeRegistration($this->db);
        $currentEmployee = $model->findDeletionEmployee($uuid, $organizationId, $branchId);

        if (!$currentEmployee || (int) $currentEmployee['is_deleted'] !== 1) {
            echo json_encode([
                'status'  => 'error',
                'message' => 'ሰራተኛ አልተገኘም ወይም ጥያቄው ትክክል አይደለም።'
            ]);
            return;
        }


        try {
            $success = $model->rejectDeletion($uuid, $organizationId, $branchId, [
                'approved_by'      => $user['id'],
                'rejection_reason' => $rejectionReason,
            ]);

            if (!$success) {
                throw new \Exception('መቃወም አልተሳካም።');
            }

            // Audit log
            \App\Helpers\AuditHelper::log(
                action:     'deletion_rejected',
                entityType: 'employee',
                entityId:   $uuid,
                oldValues:  [
                    'is_deleted' => 1,
                ],
                newValues:  [
                    'is_deleted'                => 3,
                    'deletion_approved_by'      => $user['id'],
                    'deletion_approved_at'      => date('Y-m-d H:i:s'),
                    'deletion_rejection_reason' => $rejectionReason,
                ],
                metadata: [
                    'rejected_by_name'    => $user['first_name'] . ' ' . $user['father_name'],
                    'rejected_by_role'    => $user['role'],
                    'original_deleted_by' => $currentEmployee['deleted_by'],
                    'original_reason'     => $currentEmployee['deletion_reason'],
                    'ip_address'          => $_SERVER['REMOTE_ADDR'] ?? null,
                ]
            );


            echo json_encode([
                'status'  => 'success',
                'message' => 'የመሰረዝ ጥያቄው ውድቅ ተደርጓል። ሰራተኛው ወደ ስርዓቱ ተመልሷል።'
            ]);

        } catch (\Exception $e) {
            echo json_encode([
                'status'  => 'error',
                'message' => $e->getMessage()
            ]);
        }
    }

    // HTTP route /employee-restore-deletion (registered in the router).
    public function restoreDeletion(): void
    {
        AuthHelper::checkRole(['hr_director']);
        header('Content-Type: application/json; charset=UTF-8');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->deletionRestoreResponse(405, 'የተሳሳተ ጥያቄ ነው።');
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true);
        $submittedToken = $input['csrf_token'] ?? null;
        $token = $_SESSION['employee_deletion_restore_csrf'] ?? null;
        $user = $_SESSION['user'] ?? [];
        $organization = $user['organization_id'] ?? null;
        $branch = $user['branch_id'] ?? null;
        $actor = $user['id'] ?? null;
        if (!$organization || !$branch || !$actor || !is_string($token) || !is_string($submittedToken)
            || !hash_equals($token, $submittedToken)) {
            $this->deletionRestoreResponse(403, 'ገጹን አድሰው እንደገና ይሞክሩ።');
            return;
        }

        $uuid = $input['id'] ?? null;
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        $password = $input['confirm_password'] ?? null;
        if (!is_string($uuid) || !Uuid::isValid($uuid) || $reason === '' || mb_strlen($reason, 'UTF-8') > 500
            || !is_string($password) || $password === '') {
            $this->deletionRestoreResponse(422, 'ፓስዋርዱንና እስከ 500 ፊደላት የሚደርስ የመመለሻ ምክንያት ያስገቡ።');
            return;
        }

        try {
            if (!(new User($this->db))->verifyPassword($actor, $password)) {
                $this->deletionRestoreResponse(403, 'ፓስዋርዱ ትክክል አይደለም።');
                return;
            }
            $previous = (new EmployeeRegistration($this->db))->restoreApprovedDeletion($uuid, $organization, $branch);
            if (!$previous) {
                $this->deletionRestoreResponse(409, 'ለመመለስ የሚቻል የጸደቀ ስረዛ አልተገኘም።');
                return;
            }
        } catch (\PDOException $error) {
            error_log('Could not restore employee deletion: ' . $error->getMessage());
            $this->deletionRestoreResponse(500, 'የተሰረዘውን መዝገብ መመለስ አልተቻለም።');
            return;
        }

        \App\Helpers\AuditHelper::log('deletion_restored', 'employee', $uuid, $previous, ['is_deleted' => 0], [
            'restoration_reason' => $reason,
        ]);
        $this->deletionRestoreResponse(200, 'የሠራተኛው መዝገብ ተመልሷል።');
    }

    // Send the result of restoring an approved employee deletion.
    private function deletionRestoreResponse(int $code, string $message): void
    {
        http_response_code($code);
        echo json_encode(['status' => $code === 200 ? 'success' : 'error', 'message' => $message], JSON_UNESCAPED_UNICODE);
    }

}
