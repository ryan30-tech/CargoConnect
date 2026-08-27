<?php
// ─────────────────────────────────────────────
//  CargoConnect – register.php  (with welcome email)
//  Handles new user signup
//  Called via fetch() from auth.html
// ─────────────────────────────────────────────

require_once 'config.php';
require_once 'notifications.php';   // ← email notifications
require_once 'otp.php';             // ← OTP verification

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit();
}

$data      = json_decode(file_get_contents('php://input'), true);
$full_name = trim($data['full_name'] ?? '');
$email     = trim($data['email']     ?? '');
$phone     = trim($data['phone']     ?? '');
$company   = trim($data['company']   ?? '');
$password  = $data['password']       ?? '';

// ── Server-side validation ───────────────────
if (empty($full_name) || empty($email) || empty($phone) || empty($password)) {
    echo json_encode(['success' => false, 'message' => 'All required fields must be filled']);
    exit();
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'message' => 'Invalid email address']);
    exit();
}

if (strlen($password) < 6) {
    echo json_encode(['success' => false, 'message' => 'Password must be at least 6 characters']);
    exit();
}

// ── Check if email already exists ───────────
$stmt = $conn->prepare("SELECT id, email_verified FROM users WHERE email = ?");
$stmt->bind_param("s", $email);
$stmt->execute();
$existing = $stmt->get_result()->fetch_assoc();
$stmt->close();

if ($existing && (int)$existing['email_verified'] === 1) {
    echo json_encode(['success' => false, 'message' => 'An account with this email already exists']);
    exit();
}

// ── Hash password ────────────────────────────
$password_hash = password_hash($password, PASSWORD_BCRYPT);

// ── Insert (or, if a prior signup was never verified, update) ──────────
if ($existing) {
    $user_id = (int)$existing['id'];
    $stmt = $conn->prepare(
        "UPDATE users SET full_name = ?, phone = ?, company = ?, password_hash = ? WHERE id = ?"
    );
    $stmt->bind_param("ssssi", $full_name, $phone, $company, $password_hash, $user_id);
    $saved = $stmt->execute();
    $stmt->close();
} else {
    $stmt = $conn->prepare(
        "INSERT INTO users (full_name, email, phone, company, password_hash, email_verified)
         VALUES (?, ?, ?, ?, ?, 0)"
    );
    $stmt->bind_param("sssss", $full_name, $email, $phone, $company, $password_hash);
    $saved = $stmt->execute();
    $user_id = $conn->insert_id;
    $stmt->close();
}

if (!$saved) {
    echo json_encode(['success' => false, 'message' => 'Registration failed. Please try again.']);
    exit();
}

// ── Send OTP instead of starting the session ────────────────────────────
$otpResult = cc_otp_request($conn, 'customer', $email, 'register', $full_name);

if (!$otpResult['success']) {
    echo json_encode(['success' => false, 'message' => $otpResult['message']]);
    exit();
}

echo json_encode([
    'success'   => true,
    'message'   => 'Verification code sent to your email',
    'next_step' => 'verify_otp',
    'email'     => $email,
]);

$conn->close();
