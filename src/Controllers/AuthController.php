<?php
// Login, session checks, email-token password reset and SMS OTP reset. User and PasswordResetModel persist authentication details; views/auth contains the screens.
namespace App\Controllers;

use App\Models\User;
use App\Models\Branch;
use App\Models\PasswordResetModel;
use App\Helpers\SmsHelper;
use Ramsey\Uuid\Uuid;
// 1. BaseControllerን እንዲወርስ (Extends) እናደርጋለን
class AuthController extends BaseController {
private const MAX_OTP_ATTEMPTS = 5;

private function json(array $data): void {
    header('Content-Type: application/json');
    echo json_encode($data);
    exit();
}
    // HTTP route /login (registered in the router).
    public function showLoginForm() {
        // BaseController ውስጥ ያለውን render በመጠቀም ቪው መጥራት
        $this->render('auth/login', [
            'title' => "HRMS - Login"
        ]);
    }

    // HTTP route /login_process (registered in the router).
    public function handleLogin() {
        // ሴሽን አስቀድሞ በ index.php ተጀምሯል (session_start())
        
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            // 1. ዳታውን መቀበል እና trim ማድረግ
            $email = isset($_POST['email']) ? trim($_POST['email']) : '';
            $password = $_POST['password'] ?? '';
// 2. Server-Side Validation: ዳታው ባዶ አለመሆኑን ማረጋገጥ
        if (empty($email) || empty($password)) {
            $_SESSION['error'] = "እባክዎ ኢሜይል እና ፓስወርድ በትክክል ያስገቡ!";
            header("Location: " . $_ENV['BASE_URL'] . "/login");
            exit();
        }
            // 2. የ User ሞዴልን መጥራት (ከ BaseController የመጣውን $this->db በመስጠት)
            $userModel = new User($this->db);
            $user = $userModel->findByEmail($email);

            // 3. ተጠቃሚው መኖሩን እና ፓስወርዱን ማረጋገጥ
            if ($user && password_verify($password, $user['password'])) {
                
                // ለደህንነት ሴሽን ማደስ
                session_regenerate_id(true);

                $_SESSION['user'] = [
                    'id'                 => $user['id'],
                    'first_name'         => $user['first_name'],
                    'father_name'        => $user['father_name'],
                    'grand_father_name'  => $user['grand_father_name'],
                    'branch_id'          => $user['branch_id'] ?? null,
                    'organization_id'    => $user['organization_id'] ?? null,
                    'email'              => $user['email'],
                    'role'               => $user['role']
                ];
// 2. Safely resolve Branch details if a branch assignment exists
    if (!empty($user['branch_id'])) {
        $branchModel = new Branch($this->db);
        $branchData  = $branchModel->getBranchById($user['branch_id']);
        
        $_SESSION['user']['branch_name']     = !empty($branchData['name']) ? $branchData['name'] : 'Unknown Branch';
        $_SESSION['user']['alt_name'] = !empty($branchData['alt_name']) ? $branchData['alt_name'] : null;
        $_SESSION['user']['phone_number'] = !empty($branchData['phone_number']) ? $branchData['phone_number'] : null;
        $_SESSION['user']['postal_code'] = !empty($branchData['postal_code']) ? $branchData['postal_code'] : null;
        $_SESSION['user']['logo_url'] = !empty($branchData['logo_url']) ? $branchData['logo_url'] : null;
       

    } else {
        // Fallback defaults for system-wide/global administrators
        $_SESSION['user']['branch_name']     = 'ዋናው መስሪያ ቤት (Headquarters)';
        $_SESSION['user']['alt_name'] = null;
        $_SESSION['user']['phone_number'] = null;
        $_SESSION['user']['postal_code'] = null;
        $_SESSION['user']['logo_url'] = null; // Dashboard code falls back to icon cleanly
    }     
// Log successful login
                \App\Helpers\AuditHelper::logAs($user['id'], 'login_success', 'auth', $user['id']);

                header("Location:" . $_ENV['BASE_URL'] . "/dashboard");
                exit();
            } else {
                // Log failed login attempt
                \App\Helpers\AuditHelper::logAs(null, 'login_failed', 'auth', null);

                $_SESSION['error'] = "ኢሜይል ወይም ፓስወርድ አልተዛመደም። እባክዎ እንደገና ይሞክሩ!";
                header("Location: " . $_ENV['BASE_URL'] . "/login");
                exit();
            }
        }
    }

    /**
     * ተጠቃሚው መግባቱን ማረጋገጫ (Middleware)
     */
 public static function checkAuth() {
    // ተጠቃሚው Login ካላደረገ
    if (!isset($_SESSION['user'])) {
        
        // ጥያቄው የመጣው በ Fetch/AJAX መሆኑን ማረጋገጥ
        // ይህ የሚታወቀው በ Header ውስጥ application/json ሲኖር ነው
        if (isset($_SERVER['HTTP_ACCEPT']) 
    && strpos($_SERVER['SERVER_PROTOCOL'], 'HTTP') !== false 
    && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) {

    header('Content-Type: application/json');
    http_response_code(401); // Unauthorized status code
    echo json_encode([
        'status' => 'error', 
        'message' => 'session_expired',
        'redirect' => rtrim($_ENV['BASE_URL'], '/') . '/login'
    ]);
    exit();
}

        // ለተለመደ የገጽ ጥያቄ (Direct Page Access)
        header("Location: " . $_ENV['BASE_URL'] . "/login");
        exit();
    }
}
// GET /reset-password?token=...&id=...
    // HTTP route /reset-password (registered in the router).
    public function showResetForm() {
        $token = $_GET['token'] ?? '';
        $id    = $_GET['id'] ?? '';

        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        if (!$this->validResetParameters($token, $id)) {
            $this->invalidResetLink();
            return;
        }

        $resetModel = new PasswordResetModel($this->db);
        $tokenHash = hash('sha256', $token);
        $record = $resetModel->findValidByHash($tokenHash);

        if (!$record || $record['id'] !== $id) {
            $this->invalidResetLink();
            return;
        }

        $this->renderPrintable('auth/reset-password', [
            'title' => 'የይለፍ ቃል ዳግም አስጀምር',
            'token' => $token,
            'id'    => $id,
        ]);
    }

    // POST /reset-password-process
// HTTP route /reset-password-process (registered in the router).
public function handleReset() {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        return;
    }
    $token    = $_POST['token'] ?? '';
    $id       = $_POST['id'] ?? '';
    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['password_confirm'] ?? '';

    if (!$this->validResetParameters($token, $id) || !is_string($password) || !is_string($confirm)) {
        $this->invalidResetLink();
        return;
    }

    $passwordErrors = [];

    if (strlen($password) < 8) {
        $passwordErrors[] = 'ቢያንስ 8 ፊደላት';
    }
    if (strlen($password) > 72 || str_contains($password, "\0")) {
        $passwordErrors[] = 'እስከ 72 ባይት የሚደርስ የይለፍ ቃል';
    }
    if (!preg_match('/[a-z]/', $password)) {
        $passwordErrors[] = 'ትንሽ ፊደል (a-z)';
    }
    if (!preg_match('/[A-Z]/', $password)) {
        $passwordErrors[] = 'ትልቅ ፊደል (A-Z)';
    }
    if (!preg_match('/[0-9]/', $password)) {
        $passwordErrors[] = 'ቁጥር (0-9)';
    }
    if (!preg_match('/[^A-Za-z0-9]/', $password)) {
        $passwordErrors[] = 'የተለየ ምልክት (!@#$%...)';
    }

    if (!empty($passwordErrors)) {
        $_SESSION['error'] = 'የይለፍ ቃል የሚከተሉትን ማካተት አለበት: ' . implode(', ', $passwordErrors);
        header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/reset-password?token={$token}&id={$id}");
        exit();
    }

    if ($password !== $confirm) {
        $_SESSION['error'] = 'የይለፍ ቃላት አይመሳሰሉም።';
        header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/reset-password?token={$token}&id={$id}");
        exit();
    }

    $resetModel = new PasswordResetModel($this->db);
    $tokenHash = hash('sha256', $token);
    $record = $resetModel->findValidByHash($tokenHash);

    if (!$record || $record['id'] !== $id || empty($record['user_id'])) {
        $this->invalidResetLink();
        return;
    }
    try {
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        $this->db->beginTransaction();
        if (!$resetModel->lockActiveUser($record['user_id']) || !$resetModel->claimToken($id, $tokenHash)) {
            $this->db->rollBack();
            $this->invalidResetLink();
            return;
        }
        if (!(new User($this->db))->updatePassword($record['user_id'], $hashedPassword)) {
            throw new \RuntimeException('Password update affected no rows');
        }
        $resetModel->invalidateOtherRequests($record['user_id'], $id);
        $this->db->commit();
    } catch (\Throwable $error) {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
        error_log('Password reset could not commit: ' . $error->getMessage());
        $_SESSION['error'] = 'የይለፍ ቃሉን ማስቀመጥ አልተቻለም። እንደገና ይሞክሩ።';
        header('Location: ' . rtrim($_ENV['BASE_URL'], '/') . "/reset-password?token={$token}&id={$id}", true, 303);
        exit();
    }

    $_SESSION['success'] = 'የይለፍ ቃልዎ በትክክል ተቀይሯል። ወደ ሲስተሙ ለመግባት አዲስ ያስገቡትን የይለፍ ቃል ይጠቀሙ።';
    header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/login");
    exit();
}
// GET /reset-by-sms
// HTTP route /reset-by-sms (registered in the router).
public function showResetBySms() {
    $this->renderPrintable('auth/reset-by-sms', [
        'title' => 'የይለፍ ቃል መቀየሪያ ኮድ',
    ]);
}

// POST /verify-reset-otp  (JSON)
// HTTP route /verify-reset-otp (registered in the router).
public function verifyResetOtp() {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        $this->json(['status' => 'error', 'message' => 'የተሳሳተ ጥያቄ ነው።']);
    }
    header('Cache-Control: no-store');
    $in    = json_decode(file_get_contents('php://input'), true) ?? [];
    $phone = is_string($in['phone'] ?? null) ? SmsHelper::normalize($in['phone']) : null;
    $otp   = is_string($in['otp'] ?? null) ? trim($in['otp']) : '';
    $ip    = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

    $fail  = 'ኮዱ ትክክል አይደለም ወይም ጊዜው አልፏል።';
    $model = new PasswordResetModel($this->db);

    // የ IP ገደብ: በ15 ደቂቃ ከ10 ያልተሳኩ ሙከራዎች በላይ አይፈቀድም
    if ($model->countRecentFailures($ip, 15) >= 10) {
        $this->json(['status' => 'error', 'message' => 'ብዙ ሙከራ ተደርጓል። ከ15 ደቂቃ በኋላ ይሞክሩ።']);
    }

    if (!$phone || !preg_match('/^\d{6}$/', $otp) || empty($_ENV['APP_KEY'])) {
        $model->recordFailure($ip);
        $this->json(['status' => 'error', 'message' => $fail]);
    }

    $row = $model->findActiveOtpByPhone(substr($phone, -9));

    if (!$row || (int) $row['attempts'] >= self::MAX_OTP_ATTEMPTS) {
        $model->recordFailure($ip);
        $this->json(['status' => 'error', 'message' => $fail]);
    }

    $given = hash_hmac('sha256', $otp, $_ENV['APP_KEY']);
    if (!hash_equals((string) $row['otp_hash'], $given)) {
        $model->incrementAttempts($row['id']);
        $model->recordFailure($ip);
        $this->json(['status' => 'error', 'message' => $fail]);
    }

    $raw = bin2hex(random_bytes(32));
    if (!$model->rotateToken($row['id'], $given, hash('sha256', $raw), self::MAX_OTP_ATTEMPTS)) {
        $model->recordFailure($ip);
        $this->json(['status' => 'error', 'message' => $fail]);
    }

    $this->json([
        'status'   => 'success',
        'redirect' => rtrim($_ENV['BASE_URL'], '/') . "/reset-password?token={$raw}&id={$row['id']}",
    ]);
}

private function validResetParameters(mixed $token, mixed $id): bool {
    return is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token) === 1
        && is_string($id) && Uuid::isValid($id);
}

private function invalidResetLink(): void {
    http_response_code(400);
    echo 'ማስፈንጠሪያው ትክክል አይደለም፣ ተጠቅሞበታል ወይም ጊዜው አልፏል።';
}

    /**
     * መውጫ (Logout)
     */
    public function logout() {
        $userId = $_SESSION['user']['id'] ?? null;
        
        // Log logout before destroying session
        if ($userId) {
            \App\Helpers\AuditHelper::logAs($userId, 'logout', 'auth', $userId);
        }
        
        session_destroy();
        header("Location:  " . $_ENV['BASE_URL'] . "/login");
        exit();
    }
}
