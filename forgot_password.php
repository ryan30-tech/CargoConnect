<?php
// forgot_password.php  (OTP-based, with password reset confirmation email)
// Step 1: check_email      – verify an account exists
// Step 2: request_otp      – email a one-time code
// Step 3: verify_otp       – confirm the code, issue a short-lived reset token
// Step 4: reset_password   – redeem the reset token, set the new password
ob_start();
require_once 'config.php';
require_once 'notifications.php';   // ← email notifications
require_once 'otp.php';             // ← OTP verification
ob_clean();
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit();
}

$data = json_decode(file_get_contents('php://input'), true);
$step = $data['step'] ?? '';

// ── Step 1: Check email exists ────────────
if ($step === 'check_email') {
    $email = trim($data['email'] ?? '');
    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['success' => false, 'message' => 'Please enter a valid email address']);
        exit();
    }
    $stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $stmt->store_result();
    if ($stmt->num_rows === 0) {
        echo json_encode(['success' => false, 'message' => 'No account found with this email']);
        $stmt->close(); exit();
    }
    $stmt->close();
    echo json_encode(['success' => true, 'message' => 'Email found.']);
    exit();
}

// ── Step 2: Request OTP ───────────────────
if ($step === 'request_otp') {
    $email = trim($data['email'] ?? '');
    if (empty($email)) {
        echo json_encode(['success' => false, 'message' => 'Email is required']);
        exit();
    }
    $stmt = $conn->prepare("SELECT full_name FROM users WHERE email = ?");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$user) {
        echo json_encode(['success' => false, 'message' => 'No account found with this email']);
        exit();
    }

    $result = cc_otp_request($conn, 'customer', $email, 'password_reset', $user['full_name']);
    echo json_encode($result);
    exit();
}

// ── Step 3: Verify OTP ────────────────────
if ($step === 'verify_otp') {
    $email = trim($data['email'] ?? '');
    $otp   = trim($data['otp']   ?? '');
    if (empty($email) || empty($otp)) {
        echo json_encode(['success' => false, 'message' => 'Email and code are required']);
        exit();
    }

    $result = cc_otp_verify($conn, 'customer', $email, 'password_reset', $otp);
    if (!$result['success']) {
        echo json_encode($result);
        exit();
    }

    $resetToken = cc_otp_issue_reset_token($conn, 'customer', $email);
    echo json_encode(['success' => true, 'message' => 'Code verified. Set your new password.', 'reset_token' => $resetToken]);
    exit();
}

// ── Step 4: Reset password ────────────────
if ($step === 'reset_password') {
    $email        = trim($data['email']        ?? '');
    $reset_token  = trim($data['reset_token']  ?? '');
    $new_password = $data['new_password']      ?? '';
    $confirm      = $data['confirm_password']  ?? '';

    if (empty($email) || empty($reset_token) || empty($new_password)) {
        echo json_encode(['success' => false, 'message' => 'All fields are required']);
        exit();
    }
    if (strlen($new_password) < 6) {
        echo json_encode(['success' => false, 'message' => 'Password must be at least 6 characters']);
        exit();
    }
    if ($new_password !== $confirm) {
        echo json_encode(['success' => false, 'message' => 'Passwords do not match']);
        exit();
    }

    if (!cc_otp_consume_reset_token($conn, 'customer', $email, $reset_token)) {
        echo json_encode(['success' => false, 'message' => 'Verification expired. Please start over.']);
        exit();
    }

    $stmt = $conn->prepare("SELECT id, full_name FROM users WHERE email = ?");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$user) {
        echo json_encode(['success' => false, 'message' => 'Verification failed. Please start over.']);
        exit();
    }

    $hash = password_hash($new_password, PASSWORD_BCRYPT);
    $stmt = $conn->prepare("UPDATE users SET password_hash = ? WHERE email = ?");
    $stmt->bind_param("ss", $hash, $email);

    if ($stmt->execute()) {
        // ── Send confirmation email ─────────────────────────────────────
        try {
            cc_notify_password_reset_confirm([
                'full_name' => $user['full_name'],
                'email'     => $email,
            ]);
        } catch (\Throwable $e) {
            error_log('[CargoConnect] Notification error (password_reset): ' . $e->getMessage());
        }

        echo json_encode(['success' => true, 'message' => 'Password reset successfully! You can now log in.']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Failed to reset password. Please try again.']);
    }
    $stmt->close();
    exit();
}

echo json_encode(['success' => false, 'message' => 'Invalid step']);
$conn->close();
