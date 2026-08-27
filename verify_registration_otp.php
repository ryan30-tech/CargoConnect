<?php
// ─────────────────────────────────────────────
//  CargoConnect – verify_registration_otp.php
//  Confirms the OTP sent by register.php, marks the
//  account verified, and starts the session.
// ─────────────────────────────────────────────

require_once 'config.php';
require_once 'notifications.php';
require_once 'otp.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit();
}

$data  = json_decode(file_get_contents('php://input'), true);
$email = trim($data['email'] ?? '');
$otp   = trim($data['otp']   ?? '');

if (empty($email) || empty($otp)) {
    echo json_encode(['success' => false, 'message' => 'Email and code are required']);
    exit();
}

$result = cc_otp_verify($conn, 'customer', $email, 'register', $otp);
if (!$result['success']) {
    echo json_encode($result);
    exit();
}

$stmt = $conn->prepare("SELECT id, full_name, email, phone, company FROM users WHERE email = ?");
$stmt->bind_param("s", $email);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
    echo json_encode(['success' => false, 'message' => 'Account not found. Please register again.']);
    exit();
}

$stmt = $conn->prepare("UPDATE users SET email_verified = 1 WHERE id = ?");
$stmt->bind_param("i", $user['id']);
$stmt->execute();
$stmt->close();

// ── Start session ────────────────────────────
$_SESSION['user_id']       = $user['id'];
$_SESSION['full_name']     = $user['full_name'];
$_SESSION['email']         = $user['email'];
$_SESSION['phone']         = $user['phone'];
$_SESSION['last_activity'] = time();

// ── Welcome email ─────────────────────────────
try {
    cc_notify_welcome(['full_name' => $user['full_name'], 'email' => $user['email']]);
} catch (\Throwable $e) {
    error_log('[CargoConnect] Notification error (welcome): ' . $e->getMessage());
}

echo json_encode([
    'success' => true,
    'message' => 'Email verified — account created successfully',
    'user'    => [
        'id'        => $user['id'],
        'full_name' => $user['full_name'],
        'email'     => $user['email'],
        'phone'     => $user['phone'],
    ],
]);

$conn->close();
