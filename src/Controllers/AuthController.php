<?php
namespace App\Controllers;

use App\Models\User;
use App\Models\Branch;
use App\Models\PasswordResetModel;
use App\Helpers\SmsHelper;
// 1. BaseControllerን እንዲወርስ (Extends) እናደርጋለን
class AuthController extends BaseController {
private const MAX_OTP_ATTEMPTS = 5;

private function json(array $data): void {
    header('Content-Type: application/json');
    echo json_encode($data);
    exit();
}
    public function showLoginForm() {
        // BaseController ውስጥ ያለውን render በመጠቀም ቪው መጥራት
        $this->render('auth/login', [
            'title' => "HRMS - Login"
        ]);
    }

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
    public function showResetForm() {
        $token = $_GET['token'] ?? '';
        $id    = $_GET['id'] ?? '';

        if (empty($token) || empty($id)) {
            die("Invalid or missing reset link.");
        }

        $resetModel =new \App\Models\PasswordResetModel($this->db);
        $tokenHash = hash('sha256', $token);
        $record = $resetModel->findValidByHash($tokenHash);

        if (!$record || $record['id'] !== $id) {
            die("This reset link is invalid or has expired.");
        }

        $this->renderPrintable('auth/reset-password', [
            'title' => 'የይለፍ ቃል ዳግም አስጀምር',
            'token' => $token,
            'id'    => $id,
        ]);
    }

    // POST /reset-password-process
public function handleReset() {
    $token    = $_POST['token'] ?? '';
    $id       = $_POST['id'] ?? '';
    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['password_confirm'] ?? '';

    if (empty($token) || empty($id)) {
        die("Invalid reset request.");
    }

    $passwordErrors = [];

    if (strlen($password) < 8) {
        $passwordErrors[] = 'ቢያንስ 8 ፊደላት';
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

    $resetModel = new \App\Models\PasswordResetModel($this->db);
    $tokenHash = hash('sha256', $token);
    $record = $resetModel->findValidByHash($tokenHash);

    if (!$record || $record['id'] !== $id) {
        die("This reset link is invalid or has expired.");
    }
   $txtPassword = $password;
    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

    $userModel = new \App\Models\User($this->db);
    $userModel->updatePassword($record['user_id'], $hashedPassword, $txtPassword);
    $resetModel->markUsed($record['id']);

    $_SESSION['success'] = 'የይለፍ ቃልዎ በትክክል ተቀይሯል። ወደ ሲስተሙ ለመግባት አዲስ ያስገቡትን የይለፍ ቃል ይጠቀሙ።';
    header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/login");
    exit();
}
// GET /reset-by-sms
public function showResetBySms() {
    $this->renderPrintable('auth/reset-by-sms', [
        'title' => 'የይለፍ ቃል መቀየሪያ ኮድ',
    ]);
}

// POST /verify-reset-otp  (JSON)
public function verifyResetOtp() {
    $in    = json_decode(file_get_contents('php://input'), true) ?? [];
    $phone = SmsHelper::normalize($in['phone'] ?? '');
    $otp   = trim($in['otp'] ?? '');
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
    $model->rotateToken($row['id'], hash('sha256', $raw));

    $this->json([
        'status'   => 'success',
        'redirect' => rtrim($_ENV['BASE_URL'], '/') . "/reset-password?token={$raw}&id={$row['id']}",
    ]);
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