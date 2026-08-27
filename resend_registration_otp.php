<?php
// ─────────────────────────────────────────────
//  CargoConnect – resend_registration_otp.php
//  Re-sends a fresh OTP for a pending (unverified) signup.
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

if (empty($email)) {
    echo json_encode(['success' => false, 'message' => 'Email is required']);
    exit();
}

$stmt = $conn->prepare("SELECT full_name, email_verified FROM users WHERE email = ?");
$stmt->bind_param("s", $email);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
    echo json_encode(['success' => false, 'message' => 'No pending registration found for this email']);
    exit();
}

if ((int)$user['email_verified'] === 1) {
    echo json_encode(['success' => false, 'message' => 'This account is already verified. Please log in.']);
    exit();
}

$result = cc_otp_request($conn, 'customer', $email, 'register', $user['full_name']);
echo json_encode($result);

$conn->close();
