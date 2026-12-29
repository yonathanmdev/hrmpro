<?php
// User registration, editing, deletion, restoration and administrator-triggered password reset. User/PasswordResetModel store account data; MailHelper and SmsHelper send reset information.
namespace App\Controllers;
use App\Models\Organization;
use App\Models\Branch;
use App\Models\User;
use App\Models\Director;
use App\Models\PasswordResetModel;
use App\Helpers\AuthHelper;
use App\Helpers\MailHelper;
use App\Helpers\SmsHelper;
use Ramsey\Uuid\Uuid;

// 1. BaseControllerን እንዲወርስ እናደርጋለን
class UserController extends BaseController {
    
  // HTTP route /register-user (registered in the router).
  public function showRegisterForm() {
    AuthHelper::checkRole(['system_admin', 'org_admin']);

    $myBranchId = $_SESSION['user']['branch_id'];
    $id         = $_SESSION['user']['id'] ?? null;
    $role       = $_SESSION['user']['role'];

    $userModel   = new User($this->db);
    $branchModel = new Branch($this->db);
    $branchName  = $branchModel->getBranchById($myBranchId);

    $users       = [];
    $organizations = [];
    $subBranches   = [];

    if ($role === 'system_admin') {
        $users         = $userModel->getAllOrgAdmins();
        $organizations = (new Organization($this->db))->getAll();

    } elseif ($role === 'org_admin') {
        $users       = $userModel->getUsersForMyBranchHierarchy($myBranchId, $id);
        $subBranches = $branchModel->getImmediateSubBranches($myBranchId);
    }

    $this->render('register-user', [
        'title'         => 'ተጠቃሚ መመዝገቢያ',
        'organizations' => $organizations,
        'users'         => $users,
        'branchName'    => $branchName,
        'subBranches'   => $subBranches,
    ]);
}

   // HTTP route /register-process (registered in the router).
   public function handleRegistration() {
    AuthHelper::checkRole(['system_admin', 'org_admin']);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        // 1. Receive inputs
        $firstName       = isset($_POST['firstname'])       ? trim($_POST['firstname'])       : '';
        $fatherName      = isset($_POST['fathername'])      ? trim($_POST['fathername'])      : '';
        $gFatherName     = isset($_POST['grandfathername']) ? trim($_POST['grandfathername']) : '';
        $email           = isset($_POST['email'])           ? trim($_POST['email'])           : '';
        $password        = $_POST['password'] ?? '';
        $phone           = isset($_POST['phone'])           ? trim($_POST['phone'])           : '';
        $postedBranchId  = isset($_POST['branch_id'])       ? trim($_POST['branch_id'])       : '';

        $branchModel     = new Branch($this->db);
        $sessionRole     = $_SESSION['user']['role'];

        if ($sessionRole === 'system_admin') {
            $role = 'org_admin';

            // system_admin: organization comes from POST (selected org)
            $organization_id = isset($_POST['organization_id']) ? trim($_POST['organization_id']) : '';

            if (empty($organization_id)) {
                $_SESSION['error'] = "እባክዎ ድርጅት ይምረጡ!";
                header("Location: " . $_ENV['BASE_URL'] . "/register-user");
                exit();
            }

            // branch is the main office of the selected org
            $mainBranchId = $branchModel->getMainOfficeId($organization_id);
            if (!$mainBranchId) {
                $_SESSION['error'] = "የዚህ ድርጅት ዋና መሥሪያ ቤት አልተገኘም!";
                header("Location: " . $_ENV['BASE_URL'] . "/register-user");
                exit();
            }

        } else {
            // org_admin: organization is ALWAYS from session
            $role            = $_POST['role'] ?? '';
            $organization_id = $_SESSION['user']['organization_id'];

            $allowedRoles = ['org_admin', 'hr_director', 'hr_officer'];
            if (!in_array($role, $allowedRoles)) {
                $_SESSION['error'] = "የተፈቀደ Role አልተመረጠም!";
                header("Location: " . $_ENV['BASE_URL'] . "/register-user");
                exit();
            }

            if ($role === 'org_admin') {
                // branch comes from POST (selected sub-branch)
                if (empty($postedBranchId)) {
                    $_SESSION['error'] = "እባክዎ ቅርንጫፍ ይምረጡ!";
                    header("Location: " . $_ENV['BASE_URL'] . "/register-user");
                    exit();
                }

                $isValidSubBranch = $branchModel->isSubBranchOf(
                    $postedBranchId,
                    $_SESSION['user']['branch_id']
                );
                if (!$isValidSubBranch) {
                    $_SESSION['error'] = "የተመረጠው ቅርንጫፍ የእርስዎ ንዑስ ቅርንጫፍ አይደለም!";
                    header("Location: " . $_ENV['BASE_URL'] . "/register-user");
                    exit();
                }

                $mainBranchId = $postedBranchId;

            } else {
                // hr_director / hr_officer: branch is always session branch — ignore POST
                $mainBranchId = $_SESSION['user']['branch_id'];
            }
        }

        $registeredBy = $_SESSION['user']['id'] ?? null;

        // 2. Basic validation
        if (empty($firstName) || empty($email) || empty($password) || empty($role)
            || empty($fatherName) || empty($gFatherName) || empty($phone)) {
            $_SESSION['error'] = "እባክዎ ሁሉንም አስፈላጊ መረጃዎች በትክክል ያስገቡ!";
            header("Location: " . $_ENV['BASE_URL'] . "/register-user");
            exit();
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['error'] = "እባክዎ ትክክለኛ ኢሜይል ያስገቡ!";
            header("Location: " . $_ENV['BASE_URL'] . "/register-user");
            exit();
        }
if (!\App\Helpers\SmsHelper::normalize($phone)) {
    $_SESSION['error'] = "እባክዎ ትክክለኛ ስልክ ቁጥር ያስገቡ! (09XXXXXXXX)";
    header("Location: " . $_ENV['BASE_URL'] . "/register-user");
    exit();
}
        // 3. UUID and password hash
        $uuid           = Uuid::uuid4()->toString();
        $txtPassword = $password;
        $hashedPassword = password_hash($password, PASSWORD_BCRYPT);

        $userModel = new User($this->db);

        try {
            $result = $userModel->create(
                $uuid,
                $organization_id,
                $mainBranchId,
                $firstName,
                $fatherName,
                $gFatherName,
                $phone,
                $email,
                $hashedPassword,
                $txtPassword,
                $role,
                $registeredBy
            );

           if ($result) {
    \App\Helpers\AuditHelper::log('user_created', 'user', $uuid, null, [
        'organization_id'   => $organization_id,
        'branch_id'         => $mainBranchId,
        'first_name'        => $firstName,
        'father_name'       => $fatherName,
        'grand_father_name' => $gFatherName,
        'phone'             => $phone,
        'email'             => $email,
        'role'              => $role,
        'registered_by'     => $registeredBy
    ]);

    $msg = "ተጠቃሚው በተሳካ ሁኔታ ተመዝግቧል!";

    if (!empty($_POST['send_sms_code'])) {
       $smsOk = $this->sendSmsResetCode($uuid, $phone, $email, $registeredBy, 'Welcome to HRM. Your code to set a password is');
        $msg  .= $smsOk
            ? " የይለፍ ቃል መቀየሪያ ኮድ በኤስኤምኤስ ተልኳል።"
            : " ነገር ግን ኤስኤምኤስ መላክ አልተሳካም፤ ከተጠቃሚ ዝርዝር ውስጥ እንደገና ይላኩ።";
    }

    $_SESSION['success'] = $msg;
    header("Location: " . $_ENV['BASE_URL'] . "/register-user");
    exit();
} else {
                $_SESSION['error'] = "ምዝገባው አልተሳካም፤ እባክዎ እንደገና ይሞክሩ።";
                header("Location: " . $_ENV['BASE_URL'] . "/register-user");
                exit();
            }

        } catch (\PDOException $e) {
            if ($e->getCode() == 23000) {
                $_SESSION['error'] = "ይህ ኢሜይል ቀደም ብሎ ተመዝግቧል!";
            } else {
                error_log("Registration Error: " . $e->getMessage());
                $_SESSION['error'] = "የቴክኒክ ስህተት አጋጥሟል፤ እባክዎ ቆይተው ይሞክሩ።";
            }
            header("Location: " . $_ENV['BASE_URL'] . "/register-user");
            exit();
        }
    }
}

// HTTP route /edit-user (registered in the router).
public function getUserById()
{
     AuthHelper::checkRole(['system_admin', 'org_admin']);
    header('Content-Type: application/json');

    $id = $_GET['id'] ?? null;

    if (!$id) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Invalid ID'
        ]);
        return;
    }

    $userModel = new User($this->db);
    $user = $userModel->findById($id);

    if ($user) {
        echo json_encode([
            'status' => 'success',
            'data' => $user
        ]);
    } else {
        echo json_encode([
            'status' => 'error',
            'message' => 'User not found'
        ]);
    }
}
// HTTP route /edit-user-process (registered in the router).
public function handleUpdateUser()
{
    AuthHelper::checkRole(['system_admin', 'org_admin']);

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header("Location: " . $_ENV['BASE_URL'] . "/register-user");
        exit();
    }

    try {
        // 1. መረጃዎችን መቀበል
        $id = $_POST['id'] ?? null; // በ Form ውስጥ <input type="hidden" name="id"> መኖሩን አረጋግጥ
        
        $data = [
            'first_name'        => trim($_POST['edit_firstname']),
            'father_name'       => trim($_POST['edit_fathername']),
            'grand_father_name' => trim($_POST['edit_grandfathername']),
            'phone'             => trim($_POST['edit_phone']),
            'email'             => trim($_POST['edit_email'])
        ];

        // 2. Validation (መሰረታዊ ማረጋገጫ)
        if (empty($id) || in_array("", $data)) {
            $_SESSION['error'] = "እባክዎ ሁሉንም አስፈላጊ መረጃዎች በትክክል ያስገቡ!";
            header("Location: " . $_ENV['BASE_URL'] . "/register-user");
            exit();
        }

        if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $_SESSION['error'] = "ትክክለኛ ኢሜይል ያስገቡ!";
            header("Location: " . $_ENV['BASE_URL'] . "/register-user");
            exit();
        }

        // 3. Update ለማድረግ መሞከር
        $userModel = new User($this->db);
        
        // Get old data for logging
        $oldData = $userModel->findById($id);
        
        $isUpdated = $userModel->updateUser($id, $data);

        if ($isUpdated) {
            // Log the user update
            \App\Helpers\AuditHelper::log('user_updated', 'user', $id, $oldData, $data);
            
            $_SESSION['success'] = "መረጃው በተሳካ ሁኔታ ተቀይሯል!";
        } else {
            // እዚህ ጋር ዳታቤዙ ላይ ምንም ለውጥ ካልተደረገ (ለምሳሌ መረጃው ያው ከሆነ)
            $_SESSION['info'] = "ምንም የተቀየረ አዲስ መረጃ የለም።";
        }

    } catch (\Exception $e) {
        error_log("Update Error: " . $e->getMessage());
        $_SESSION['error'] = "የቴክኒክ ስህተት ተፈጥሯል።";
    }

    header("Location: " . $_ENV['BASE_URL'] . "/register-user");
    exit();
}
// in UserController, alongside showRegisterForm()
// HTTP route /admin-reset-password (registered in the router).
public function adminSendResetLink() {
    AuthHelper::checkRole(['system_admin', 'org_admin']);

    header('Content-Type: application/json');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'የተሳሳተ ጥያቄ ነው።']);
        return;
    }

    $input       = json_decode(file_get_contents('php://input'), true) ?? [];
    $userId      = $input['user_id'] ?? null;
    $channel     = $input['channel'] ?? 'email';
    $requestedBy = $_SESSION['user']['id'] ?? null;

    if (!is_string($userId) || !Uuid::isValid($userId)) {
        echo json_encode(['status' => 'error', 'message' => 'User ID is required.']);
        exit();
    }

    if (!in_array($channel, ['email', 'sms'], true)) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid channel.']);
        exit();
    }

    $userModel = new User($this->db);
    $user = $userModel->findPasswordResetTarget($userId, $_SESSION['user']);

    if (!$user) {
        echo json_encode(['status' => 'error', 'message' => 'User not found.']);
        exit();
    }

    $resetModel = new PasswordResetModel($this->db);

    if ($channel === 'sms') {
        // ---------- SMS: 6-digit code ----------
        if (empty($user['phone']) || !SmsHelper::normalize($user['phone'])) {
            echo json_encode(['status' => 'error', 'message' => 'ተጠቃሚው ትክክለኛ ስልክ ቁጥር የለውም።']);
            exit();
        }

        if (empty($_ENV['APP_KEY'])) {
            error_log('APP_KEY is not set in .env');
            echo json_encode(['status' => 'error', 'message' => 'Server configuration error.']);
            exit();
        }

        // SMS cost / flooding limit (must run before the helper creates a new row)
        if ($resetModel->countRecentSms($user['id'], 60) >= 3) {
            echo json_encode(['status' => 'error', 'message' => 'በሰዓት ከ3 ጊዜ በላይ ኮድ መላክ አይቻልም። ቆይተው ይሞክሩ።']);
            exit();
        }

       $sent = $this->sendSmsResetCode($user['id'], $user['phone'], $user['email'], $requestedBy);

        $okMsg   = 'ኮድ ወደ ተጠቃሚው ስልክ ተልኳል።';
        $failMsg = 'ኤስኤምኤስ መላክ አልተሳካም።';

    } else {
        // ---------- Email: link ----------
        if (empty($user['email'])) {
            echo json_encode(['status' => 'error', 'message' => 'ተጠቃሚው ኢሜይል የለውም።']);
            exit();
        }

        $id = Uuid::uuid4()->toString();
        $rawToken  = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $resetLink = rtrim($_ENV['APP_URL'] ?? '', '/') . "/reset-password?token={$rawToken}&id={$id}";
        $fullName  = trim($user['first_name'] . ' ' . $user['father_name']);

        $sent = filter_var($resetLink, FILTER_VALIDATE_URL) !== false && $this->deliverReset(
            $resetModel, $user['id'], $id,
            static fn (): bool => $resetModel->create($id, $user['id'], $tokenHash, $requestedBy)
                && MailHelper::sendResetLink($user['email'], $fullName, $resetLink)
        );
        $okMsg   = 'ማስፈንጠሪያ ወደ ተጠቃሚው ኢሜይል ተልኳል።';
        $failMsg = 'ኢሜይል መላክ አልተሳካም።';
    }

    echo json_encode($sent
        ? ['status' => 'success', 'message' => $okMsg]
        : ['status' => 'error',   'message' => $failMsg]);
    exit();
}


// HTTP route /delete-user-process (registered in the router).
public function delete(): void
{
    AuthHelper::checkRole(['system_admin', 'org_admin']);
    header('Content-Type: application/json');

    $data   = json_decode(file_get_contents('php://input'), true);
    $id     = (string) ($data['id']   ?? '');
    $adminId = $_SESSION['user']['id'] ?? '';
    $type = 'user'; // ለ Audit Log
   
    $reason = trim($data['reason']      ?? '');
        $source = 'INDIVIDUAL';
        $password = $data['confirm_password'] ?? '';

        // Validate input
        if (!$id || !$reason || !$password || !$source) {
            echo json_encode([
                'status'  => 'error',
                'message' => 'ሁሉም መስኮች አስፈላጊ ናቸው።'
            ]);
            return;
        }

        $user           = $_SESSION['user'] ?? [];
        $organizationId = $user['organization_id'] ?? null;
        $branchId = $user['branch_id'] ?? null;
if($user['role'] === 'org_admin') {
    

        if (!$organizationId || !$branchId) {
            echo json_encode([
                'status'  => 'error',
                'message' => 'ያልተፈቀደ ድርጊት።'
            ]);
            return;
        }
}
       

    if (empty($id)) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid ID']);
        return;
    }

    if (empty($adminId)) {
        echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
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

    try {
            $model = new User($this->db);
            $action = 'user_deleted';
            $metaKey = 'affected_records'; // ለድርጅት ቅርንጫፎች ይባላሉ
        $result = $model->softDelete($id, $adminId, $reason, $source);

        if ($result['status'] === 'success') {
   

    $metadata = [
        $metaKey          =>$result['branchCount'] ?? 0,
        'affected_users'  => $result['userCount'] ?? 0,
        'afected_directors' => $result['directorCount'] ?? 0,
        'affected_job_properties' => $result['jobPropertyCount'] ?? 0,
        'affected_employees' => $result['employeeCount'] ?? 0,
        'affected_scholarships' => $result['scholarshipCount'] ?? 0,
        'affected_debt_suspensions' => $result['debtSuspensionCount'] ?? 0,
        'deletion_source' => $source
    ];

    \App\Helpers\AuditHelper::log(
        action:     $action,
        entityType: $type,
        entityId:   $id,
        newValues:  ['status' => 'inactive'],
        metadata:   $metadata
    );

    unset($result['branchCount'], $result['userCount']);
}

        echo json_encode($result);

    } catch (\Exception $e) {
        error_log("Delete Error ({$type}): " . $e->getMessage());
        echo json_encode(['status' => 'error', 'message' => 'ስህተት ተፈጥሯል፤ እባክዎ በድጋሚ ይሞክሩ።']);
    }
}
// HTTP route /deleted-users (registered in the router).
public function showDeletedLists() {
     AuthHelper::checkRole(['system_admin', 'org_admin']);

        $myBranchId = $_SESSION['user']['branch_id'] ?? null;
        $userModel = (new User($this->db));
            $users = $userModel->findAllDeleted($myBranchId);
        $this->render('deleted-users', [
        'title' => 'የተሰረዙ ተቆጣጣሪዎች',
        'users' => $users
    ]);
   
}
 // HTTP route /restore-user (registered in the router).
 public function restore(): void
{
    AuthHelper::checkRole(['system_admin', 'org_admin']);
    header('Content-Type: application/json');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        echo json_encode(['status' => 'error', 'message' => 'Invalid request']);
        return;
    }

    $data   = json_decode(file_get_contents('php://input'), true);
    $id     = (string) ($data['id']   ?? '');
    $userId = (string) ($_SESSION['user']['id'] ?? '');

    if (empty($id)) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid ID']);
        return;
    }

    try {
   
            // org_admin ወይም system_admin ቅርንጫፍ ሲመልሱ
            $model = new User($this->db);
            $action = 'user_restored';
            $metaKey = 'restored_user';
        

        $result = $model->restore($id, $userId);

        if ($result['status'] === 'success') {
            // 2. ኦዲት ሎግ መመዝገብ
            \App\Helpers\AuditHelper::log(
                action:     $action,
                entityType: 'user',
                entityId:   $id,
                newValues:  ['status' => 'active'],
                metadata:   [
                    $metaKey => 1, 'restored_users'  => 1,
                    'restore_type'    => 'individual_restore'
                ]
            );

           
            }

        echo json_encode($result);

    } catch (\Exception $e) {
        echo json_encode(['status' => 'error', 'message' => 'ስህተት፡ ' . $e->getMessage()]);
    }
}

    // ============================================================
    // PURGE (permanent delete)
    // ============================================================
  // HTTP route /purge-user (registered in the router).
  public function purge(): void
{
    AuthHelper::checkRole(['system_admin', 'org_admin']);
    header('Content-Type: application/json');

    $data     = json_decode(file_get_contents('php://input'), true);
    $id       = (string) ($data['id']               ?? '');
    $adminId  = (string) ($_SESSION['user']['id']   ?? '');
    $password = (string) ($data['confirm_password'] ?? '');

    if (empty($id) || empty($password)) {
        echo json_encode(['status' => 'error', 'message' => 'መለያ ወይም ሚስጥራዊ ቁጥር አልገባም']);
        return;
    }

    // ============================================================
    // 1. Verify admin password
    // ============================================================
    $userModel = new User($this->db);
    if (!$userModel->verifyPassword($adminId, $password)) {
        echo json_encode(['status' => 'error', 'message' => 'የእርስዎ ሚስጥራዊ ቁጥር (Password) ትክክል አይደለም።']);
        return;
    }

    try {
        // ============================================================
        // 2. Pick model based on role
        // ============================================================
        $oldRecord = null;
        $archiveId = Uuid::uuid4()->toString();
       
            $model      = new User($this->db);
            $action     = 'user_purged';
            $entityType = 'user';
            $metaKey    = 'purged_users';
            $oldRecord  = $model->findById($id);

        if (!$oldRecord) {
            echo json_encode(['status' => 'error', 'message' => 'መረጃው አልተገኘም።']);
            return;
        }

        // ============================================================
        // 3. Purge — model handles archive + hard delete internally
        // ============================================================
        $result = $model->purge($id, $archiveId);

        // ============================================================
        // 4. Audit log — includes archiveId so you can trace back
        // ============================================================
        if ($result['status'] === 'success') {
            \App\Helpers\AuditHelper::log(
                action:     $action,
                entityType: $entityType,
                entityId:   $id,
                oldValues:  $oldRecord,
                newValues:  null,
                metadata:   [
                    $metaKey          => 1,
                    'purged_users'    => 1,
                    'archive_id'      => $result['archiveId']   ?? null, // ← trace to archive
                    'deletion_type'   => 'permanent_purge',
                    'confirmed_by'    => $adminId
                ]
            );

            unset(
                $result['oldRecord'],
                $result['archiveId'],   // ← don't expose to frontend
                $result['userCount']
            );
        }

        echo json_encode($result);

    } catch (\Exception $e) {
        error_log("Purge Error: " . $e->getMessage());
        echo json_encode(['status' => 'error', 'message' => 'መሰረዝ አልተቻለም።']);
    }
}private function sendSmsResetCode(
    string $userId,
    string $phone,
    string $email,
    ?string $requestedBy,
   string $intro = 'Your password reset code is'
): bool {
    if (empty($_ENV['APP_KEY']) || !SmsHelper::normalize($phone)) {
        return false;
    }

    $resetModel = new PasswordResetModel($this->db);

    $id      = Uuid::uuid4()->toString();
    $otp     = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $otpHash = hash_hmac('sha256', $otp, $_ENV['APP_KEY']);
    $dummy   = hash('sha256', bin2hex(random_bytes(32)));

   $message = "HRM: {$intro} {$otp} (valid 1 hour). Do not share it.\n"
         . "Username: {$email}\n"
         . rtrim($_ENV['APP_URL'] ?? '', '/') . "/reset-by-sms";

    return $this->deliverReset($resetModel, $userId, $id,
        static fn (): bool => $resetModel->createOtp($id, $userId, $dummy, $otpHash, $requestedBy)
            && SmsHelper::send($phone, $message)
    );
}

// Send a generated password-reset link or OTP through the selected delivery helper.
private function deliverReset(PasswordResetModel $model, string $userId, string $id, callable $send): bool
{
    try {
        $this->db->beginTransaction();
        if (!$model->lockActiveUser($userId)) {
            $this->db->rollBack();
            return false;
        }
        $sent = $send();
        if ($sent) {
            $model->invalidateOtherRequests($userId, $id);
        } else {
            $model->markUsed($id);
        }
        $this->db->commit();
        return $sent;
    } catch (\Throwable $error) {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
        error_log('Could not issue password reset: ' . $error->getMessage());
        return false;
    }
}
}
