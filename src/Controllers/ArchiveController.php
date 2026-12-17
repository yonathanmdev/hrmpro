<?php
namespace App\Controllers;
use App\Helpers\AuthHelper;
use App\Models\ArchiveModel;
use Ramsey\Uuid\Uuid;
use \App\Traits\FileUploadTrait;

class ArchiveController extends BaseController {
    use FileUploadTrait;

    public function attachFile() {
        AuthHelper::checkRole(['hr_director', 'hr_officer']);

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-archive");
            exit();
        }

        // ─── 1.共通 inputs ──────────────────────────────────────────
        $mode          = $_POST['_mode'] ?? 'upload';
        $employee_uuid = is_string($_POST['employee_uuid'] ?? null) ? $_POST['employee_uuid'] : '';
        $document_id   = $_POST['document_id'] ?? null;
        $registered_by = $_SESSION['user']['id'] ?? null;
        $organizationId = $_SESSION['user']['organization_id'] ?? '';
        $branchId = $_SESSION['user']['branch_id'] ?? '';
        $redirect_back = rtrim($_ENV['BASE_URL'], '/') . "/employee-archive/" . $employee_uuid;

        // ─── 2. Certificate type ─────────────────────────────────────
        $cert_type = trim($_POST['certificate_type'] ?? '');
        if ($cert_type === 'ሌላ') {
            $cert_type = trim($_POST['certificate_type_other'] ?? '');
            if (empty($cert_type)) {
                $_SESSION['error'] = 'እባክዎ የምስክር ወረቀቱን አይነት ይጻፉ።';
                header("Location: " . $redirect_back);
                exit();
            }
        }

        if (empty($cert_type)) {
            $_SESSION['error'] = 'እባክዎ የፋይሉን ዓይነት ይምረጡ።';
            header("Location: " . $redirect_back);
            exit();
        }

        // ─── 3. Validate employee UUID ───────────────────────────────
        if (empty($employee_uuid) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $employee_uuid)) {
            $_SESSION['error'] = 'የሰራተኛ መለያ (UUID) ልክ አይደለም።';
            header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/employee-archive");
            exit();
        }

        try {
            $model = new ArchiveModel($this->db);
            if (!$organizationId || !$branchId || !$model->canAttach($employee_uuid, $organizationId, $branchId)) {
                $_SESSION['error'] = 'በዚህ ቅርንጫፍ የሚገኝ የሠራተኛ መዝገብ ይምረጡ።';
                header('Location: ' . rtrim($_ENV['BASE_URL'], '/') . '/employee-active');
                exit();
            }

            // ════════════════════════════════════════════════════════
            // EDIT MODE
            // ════════════════════════════════════════════════════════
            if ($mode === 'edit') {

                if (!is_string($document_id) || !Uuid::isValid($document_id)
                    || !$model->canEditDocument($document_id, $employee_uuid)) {
                    $_SESSION['error'] = 'የሰነዱ መለያ አልተገኘም።';
                    header("Location: " . $redirect_back);
                    exit();
                }

                // File is optional on edit — only upload if a new one was chosen
                $newFileName = null;
                $fileChosen  = !empty($_FILES['certificate_file']['name'])
                               && $_FILES['certificate_file']['error'] !== UPLOAD_ERR_NO_FILE;

                if ($fileChosen) {
                    $newFileName = $uploadedFileName = $this->uploadFile('certificate_file', 'documents');

                    if (!$newFileName) {
                        $fileError = $_FILES['certificate_file']['error'] ?? UPLOAD_ERR_NO_FILE;
                        $_SESSION['error'] = 'ፋይሉን መጫን አልተቻለም። ስህተት፡ ' . $this->getUploadErrorMessage($fileError);
                        header("Location: " . $redirect_back);
                        exit();
                    }
                }

                $editData = [
                    'id'           => $document_id,
                    'employee_id' => $employee_uuid,
                    'organization_id' => $organizationId,
                    'branch_id' => $branchId,
                    'cert_type'    => $cert_type,
                    'file_url'     => $newFileName,   // null = keep old file in model
                    'updated_by'   => $registered_by,
                ];

                $result = $model->update($editData);

                if ($result) {
                    $uploadedFileName = null;
                    // ─── UPDATE AUDIT LOG ─────────────────────────────────
                    \App\Helpers\AuditHelper::log('archive_document_updated', 'archive', $document_id, null, [
                        'document_id'   => $document_id,
                        'employee_uuid' => $employee_uuid,
                        'cert_type'     => $cert_type,
                        'file_url'      => $newFileName ?? 'የድሮው ፋይል አልተቀየረም',
                        'updated_by'    => $registered_by,
                    ]);

                    $_SESSION['success'] = 'መረጃው በትክክል ተስተካክሏል!';
                    header("Location: " . $redirect_back);
                    exit();
                }

                throw new \Exception("ማስተካከል አልተቻለም።");
            }

            // ════════════════════════════════════════════════════════
            // UPLOAD MODE
            // ════════════════════════════════════════════════════════

            // File is required on upload
            if (empty($_FILES['certificate_file']['name']) || $_FILES['certificate_file']['error'] === UPLOAD_ERR_NO_FILE) {
                $_SESSION['error'] = 'እባክዎ ፋይል ይምረጡ።';
                header("Location: " . $redirect_back);
                exit();
            }

            $certificateFileName = $uploadedFileName = $this->uploadFile('certificate_file', 'documents');

            if (!$certificateFileName) {
                $fileError = $_FILES['certificate_file']['error'] ?? UPLOAD_ERR_NO_FILE;
                $_SESSION['error'] = 'የምስክር ፋይሉን መጫን አልተቻለም። ስህተት፡ ' . $this->getUploadErrorMessage($fileError);
                header("Location: " . $redirect_back);
                exit();
            }

            $generatedId = Uuid::uuid4()->toString();

            $archiveData = [
                'id'               => $generatedId,
                'employee_id'      => $employee_uuid,
                'organization_id'  => $organizationId,
                'branch_id'        => $branchId,
                'owner_type'       => 'employee',
                'owner_id'         => $employee_uuid,
                'cert_type'        => $cert_type,
                'certificate_file' => $certificateFileName,
                'registered_by'    => $registered_by,
            ];

            $result = $model->create($archiveData);

            if ($result) {
                $uploadedFileName = null;
                // ─── CREATE AUDIT LOG ─────────────────────────────────
                \App\Helpers\AuditHelper::log('archive_document_created', 'archive', $generatedId, null, [
                    'document_id'      => $generatedId,
                    'employee_id'      => $employee_uuid,
                    'owner_type'       => 'employee',
                    'owner_id'         => $employee_uuid,
                    'cert_type'        => $cert_type,
                    'certificate_file' => $certificateFileName,
                    'registered_by'    => $registered_by,
                ]);

                $_SESSION['success'] = 'መረጃው በትክክል ተመዝግቧል!';
                header("Location: " . $redirect_back);
                exit();
            }

            throw new \Exception("ዳታቤዝ ላይ መመዝገብ አልተቻለም።");

        } catch (\Exception $e) {
            // Cleanup uploaded file if DB failed
            if (!empty($uploadedFileName)) {
                $fullPath = dirname(__DIR__, 2) . '/storage/uploads/documents/' . $uploadedFileName;
                if (file_exists($fullPath)) {
                    unlink($fullPath);
                }
            }
            if (!empty($newFileName)) {
                $fullPath = dirname(__DIR__, 2) . '/storage/uploads/documents/' . $newFileName;
                if (file_exists($fullPath)) {
                    unlink($fullPath);
                }
            }

            $_SESSION['error'] = 'ስህተት ተፈጥሯል፡ ' . $e->getMessage();
            header("Location: " . $redirect_back);
            exit();
        }
    }
}
