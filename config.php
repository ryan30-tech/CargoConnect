<?php
// ─────────────────────────────────────────────
//  CargoConnect – config.php
//  Database connection & session start
//  Include this file at the top of every PHP file
// ─────────────────────────────────────────────

// DB_* prefer the MYSQL_ADDON_* env vars Clever Cloud injects when a MySQL
// add-on is linked to this app; fall back to XAMPP's local defaults so local
// dev is untouched.
define('DB_HOST', getenv('MYSQL_ADDON_HOST') ?: 'localhost');
define('DB_PORT', (int)(getenv('MYSQL_ADDON_PORT') ?: 3306));
define('DB_USER', getenv('MYSQL_ADDON_USER') ?: 'root');
define('DB_PASS', getenv('MYSQL_ADDON_PASSWORD') ?: '');           // XAMPP default: empty password
define('DB_NAME', getenv('MYSQL_ADDON_DB') ?: 'cargoconnect');
define('SESSION_TIMEOUT_SECONDS', 900); // 15 minutes of inactivity

// ── SMTP / Mail settings ──────────────────────────────────────────────────
// These are read by mailer.php via getenv(). putenv() here only sets a
// fallback if the real value isn't already present as a platform env var
// (e.g. one set via the Clever Cloud dashboard/CLI) -- otherwise putenv()
// would unconditionally clobber it on every request. XAMPP/local dev keeps
// working via these fallback values.
//
// Gmail: enable 2-Step Verification, then create an App Password at:
//   https://myaccount.google.com/apppasswords
// Use port 465 + ssl  OR  port 587 + tls  — both work with Gmail.
// ─────────────────────────────────────────────────────────────────────────
function cc_env_default(string $name, string $default): void {
    if (getenv($name) === false) putenv("$name=$default");
}
cc_env_default('CC_MAIL_DRIVER', 'smtp');
cc_env_default('CC_SMTP_HOST', 'smtp.gmail.com');
cc_env_default('CC_SMTP_PORT', '465');
cc_env_default('CC_SMTP_SECURE', 'ssl');
cc_env_default('CC_SMTP_USER', 'peaceamani880@gmail.com');
cc_env_default('CC_SMTP_PASS', 'zygufjthkeighdyc');      // Gmail App Password (no spaces)
cc_env_default('CC_MAIL_FROM_ADDR', 'peaceamani880@gmail.com');
cc_env_default('CC_MAIL_FROM_NAME', 'CargoConnect');
cc_env_default('CC_APP_URL', 'http://localhost/cargoconnect'); // set the real Clever Cloud URL as a platform env var

// ── Session cookie hardening ──────────────────────────────────────────────
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => !empty($_SERVER['HTTPS']), // true when served over HTTPS (e.g. Clever Cloud)
    'httponly' => true,
    'samesite' => 'Lax',
]);

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ── Session timeout enforcement ───────────────────────────────────────────
$session_timed_out = false;

function enforceSessionTimeout(): bool
{
    global $session_timed_out;
    $now             = time();
    $isAuthenticated = !empty($_SESSION['user_id'])
                    || !empty($_SESSION['admin_id'])
                    || !empty($_SESSION['driver_id']);

    if ($isAuthenticated) {
        $lastActivity = isset($_SESSION['last_activity']) ? (int)$_SESSION['last_activity'] : $now;

        if ($now - $lastActivity > SESSION_TIMEOUT_SECONDS) {
            $_SESSION = [];
            session_destroy();
            session_start();
            $_SESSION['last_activity'] = $now;
            $session_timed_out = true;
            return true;
        }

        $_SESSION['last_activity'] = $now;
    } elseif (!isset($_SESSION['last_activity'])) {
        $_SESSION['last_activity'] = $now;
    }

    return false;
}

$session_timed_out = enforceSessionTimeout();

// Respond to timed-out requests
if ($session_timed_out && php_sapi_name() !== 'cli') {
    $isXhr = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
          && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

    if ($isXhr) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['logged_in' => false, 'expired' => true]);
        exit();
    }

    header('Location: auth.html');
    exit();
}

// ── Database connection ───────────────────────────────────────────────────
$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);

if ($conn->connect_error) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode([
        'success' => false,
        'message' => 'Database connection failed: ' . $conn->connect_error,
    ]);
    exit();
}

$conn->set_charset('utf8mb4');