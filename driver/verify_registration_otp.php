<?php
// ─────────────────────────────────────────────
//  CargoConnect Driver – verify_registration_otp.php
//  Confirms the OTP sent by driver/register.php, marks the
//  account verified, and starts the session.
// ─────────────────────────────────────────────

require_once 'config.php';
require_once __DIR__ . '/../notifications.php';
require_once __DIR__ . '/../otp.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit();
}

$data  = json_decode(file_get_contents('php://input'), true);
$email = trim($data['email'] ?? '');
$otp   = trim($data['otp']   ?? '');

if (empty($email) || empty($otp)) {
    echo json_encode(['success' => false, 'message' => 'Email and code are required']);
    exit();
}

$result = cc_otp_verify($conn, 'driver', $email, 'register', $otp);
if (!$result['success']) {
    echo json_encode($result);
    exit();
}

$stmt = $conn->prepare("SELECT id, full_name, email, vehicle_type FROM drivers WHERE email = ?");
$stmt->bind_param("s", $email);
$stmt->execute();
$driver = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$driver) {
    echo json_encode(['success' => false, 'message' => 'Account not found. Please register again.']);
    exit();
}

$stmt = $conn->prepare("UPDATE drivers SET email_verified = 1 WHERE id = ?");
$stmt->bind_param("i", $driver['id']);
$stmt->execute();
$stmt->close();

// ── Start session ────────────────────────────
$_SESSION['driver_id']     = $driver['id'];
$_SESSION['driver_name']   = $driver['full_name'];
$_SESSION['driver_email']  = $driver['email'];
$_SESSION['last_activity'] = time();

// ── Welcome email ─────────────────────────────
try {
    cc_notify_driver_welcome(['full_name' => $driver['full_name'], 'email' => $driver['email']]);
} catch (\Throwable $e) {
    error_log('[CargoConnect] Notification error (driver welcome): ' . $e->getMessage());
}

echo json_encode([
    'success' => true,
    'message' => 'Email verified — account created successfully',
    'driver'  => [
        'id'           => $driver['id'],
        'full_name'    => $driver['full_name'],
        'email'        => $driver['email'],
        'vehicle_type' => $driver['vehicle_type'],
    ],
]);

$conn->close();
