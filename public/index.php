<?php
// Main request flow: load configuration and session -> merge src/Routes -> check authentication -> instantiate src/Controllers -> call the route method. Controllers use src/Models for data and views for HTML.
// የፕሮጀክቱ ኮድ መፈለጊያ መመሪያ
// 1. የሜኑ ቦታ ለመቀየር views/layout/sidebar.php ይክፈቱ።
// 2. የገጹን URL በ src/Routes ፋይሎች ውስጥ ይፈልጉ፤ ከዚያ Controller እና method ይገኛሉ።
// 3. በ src/Controllers የምዝገባ፣ ማጽደቂያ፣ ፍለጋና የገጽ መክፈቻ ሥራዎች ይገኛሉ።
// 4. የዳታቤዝ ጥያቄዎችንና የሂሳብ ሕጎችን ለማረም src/Models እና src/Helpers ይመልከቱ።
// 5. የቅጽ፣ የዝርዝርና የደብዳቤ መልክ views ውስጥ፤ የገጹ ተግባራት public/js ውስጥ ይገኛሉ።
// 6. የዳታቤዝ ሰንጠረዥ አወቃቀርና ማዘመኛ ስክሪፕቶች database ውስጥ ይገኛሉ።
require_once __DIR__ . '/../vendor/autoload.php';

// 1. .env ፋይሉን መጫን
$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->safeLoad();

// 2. ኮንዲሽኑን (Condition) እዚህ ጋር እንጠቀማለን
// 'SESSION_PATH' በ .env ውስጥ ተጽፎ ከሆነ እና ባዶ ካልሆነ
if (!empty($_ENV['SESSION_PATH'])) {
    
    // የፎልደሩን መንገድ ለ PHP ንገረው
    $path = $_ENV['SESSION_PATH'];

    // ፎልደሩ መኖሩን ቼክ አድርግ፣ ከሌለ ፍጠርለት
    if (!is_dir($path)) {
        mkdir($path, 0700, true);
    }

    // የሴሽን መቀመጫውን ቀይር
    session_save_path($path);
}
$isSecure = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on';
session_name($isSecure ? '__Host-HRMSESSION' : 'HRMSESSION');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'domain'   => '',
    'secure'   => $isSecure,
    'httponly' => true,
    'samesite' => 'Strict'
]);
session_start();
$GLOBALS['nonce'] = base64_encode(random_bytes(16));
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-{$GLOBALS['nonce']}' https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com https://code.ionicframework.com; font-src 'self' https://fonts.gstatic.com https://code.ionicframework.com; img-src 'self' data:; frame-ancestors 'none'");
if (($_ENV['APP_ENV'] ?? '') === 'local') {
    ini_set('display_errors', 1);
    error_reporting(E_ALL);
}

$db = \App\Config\Database::getConnection();

/* ---------------- ROUTES ---------------- */
$baseRoutes = [
    'login' => ['AuthController', 'showLoginForm', false],
    'login_process' => ['AuthController', 'handleLogin', false],
    'logout' => ['AuthController', 'handleLogout', true],
    'reset-password'                => ['AuthController', 'showResetForm', false],
    'reset-password-process'  => ['AuthController', 'handleReset', false],
    'reset-by-sms'      => ['AuthController', 'showResetBySms', false],
    'verify-reset-otp'  => ['AuthController', 'verifyResetOtp', false],
    'dashboard' => ['DashboardController', 'index', true],
];

$teddyRoutes = require __DIR__ . '/../src/Routes/Teddyroutes.php';
$yoniRoutes  = require __DIR__ . '/../src/Routes/Yoniroutes.php';
$yibeRoutes  = require __DIR__ . '/../src/Routes/YibeRoutes.php';

$routes = array_merge($baseRoutes, $teddyRoutes, $yoniRoutes, $yibeRoutes);

/* ---------------- ROUTING FIX ---------------- */

// Get full action string
$rawAction = $_GET['action'] ?? 'login';

// Normalize
$rawAction = trim($rawAction, '/');

// Split into segments
$segments = explode('/', $rawAction);

// Route name
$action = $segments[0] ?? 'login';

/* ---------------- DEBUG (temporary if needed) */
// var_dump($segments); die();

/* ---------------- PARAMS ---------------- */
$params = [
    'uuid'      => isset($segments[1]) ? urldecode($segments[1]) : null,
    'record_id' => isset($segments[2]) ? urldecode($segments[2]) : null,
    'extra'     => array_map('urldecode', array_slice($segments, 3))
];

/* ---------------- ROUTE CHECK ---------------- */
if (!isset($routes[$action])) {
    header("Location: " . rtrim($_ENV['BASE_URL'], '/') . "/login");
    exit();
}

[$controllerName, $method, $requiresAuth] = $routes[$action];

/* ---------------- AUTH ---------------- */
if ($requiresAuth) {
    \App\Controllers\AuthController::checkAuth();
}

// Check every file before an update can mistake a rejected replacement for an omitted file.
// Employee registration and edit validate their own per-field limits and redirects.
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && !in_array($action, ['employee-registration-save', 'employee-edit-save'], true)
    && ($_FILES || str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data'))) {
    $uploadError = \App\Helpers\UploadLimits::defaultUploadError();
    if ($uploadError !== null) {
        if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
            || strcasecmp($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '', 'XMLHttpRequest') === 0) {
            header('Content-Type: application/json');
            echo json_encode(['status' => 'error', 'success' => false, 'message' => $uploadError]);
        } else {
            $_SESSION['error'] = $uploadError;
            // BASE_URL may be a path such as /HRM. Only redirect to a local path.
            $base = rtrim((string) parse_url($_ENV['BASE_URL'], PHP_URL_PATH), '/') . '/';
            $from = parse_url($_SERVER['HTTP_REFERER'] ?? '');
            $path = $from['path'] ?? '';
            $back = $base . 'dashboard';
            if (str_starts_with($path, $base) && !str_starts_with($path, '//') && !str_contains($path, '\\')) {
                $back = $path . (isset($from['query']) ? '?' . $from['query'] : '');
            }
            header('Location: ' . $back, true, 303);
        }
        exit;
    }
}

/* ---------------- CONTROLLER ---------------- */
$controllerClass = "\\App\\Controllers\\$controllerName";

if (!class_exists($controllerClass)) {
    die("Controller '$controllerClass' not found");
}

$controller = new $controllerClass($db);

/* ---------------- METHOD CALL ---------------- */
if (!method_exists($controller, $method)) {
    die("Method '$method' not found in $controllerClass");
}

$ref = new ReflectionMethod($controller, $method);

if ($ref->getNumberOfParameters() > 0) {
    $controller->$method($params);
} else {
    $controller->$method();
}
