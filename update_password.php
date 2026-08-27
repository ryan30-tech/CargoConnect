<?php
// update_password.php  (with security notification email)
ob_start();
require_once 'config.php';
require_once 'notifications.php';   // ← email notifications
ob_clean();
header('Content-Type: application/json');

if (empty($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit();
}

$data             = json_decode(file_get_contents('php://input'), true);
$current_password = $data['current_password'] ?? '';
$new_password     = $data['new_password']     ?? '';
$confirm_password = $data['confirm_password'] ?? '';
$user_id          = $_SESSION['user_id'];

if (empty($current_password) || empty($new_password) || empty($confirm_password)) {
    echo json_encode(['success' => false, 'message' => 'All password fields are required']);
    exit();
}

if (strlen($new_password) < 6) {
    echo json_encode(['success' => false, 'message' => 'New password must be at least 6 characters']);
    exit();
}

if ($new_password !== $confirm_password) {
    echo json_encode(['success' => false, 'message' => 'New passwords do not match']);
    exit();
}

// Fetch current hash + user details for notification
$stmt = $conn->prepare("SELECT full_name, email, password_hash FROM users WHERE id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!password_verify($current_password, $row['password_hash'])) {
    echo json_encode(['success' => false, 'message' => 'Current password is incorrect']);
    exit();
}

if (password_verify($new_password, $row['password_hash'])) {
    echo json_encode(['success' => false, 'message' => 'New password must be different from current password']);
    exit();
}

$new_hash = password_hash($new_password, PASSWORD_BCRYPT);
$stmt = $conn->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
$stmt->bind_param("si", $new_hash, $user_id);

if ($stmt->execute()) {
    // ── Send security notification ──────────────────────────────────────
    try {
        cc_notify_password_reset_confirm([
            'full_name' => $row['full_name'],
            'email'     => $row['email'],
        ]);
    } catch (\Throwable $e) {
        error_log('[CargoConnect] Notification error (password_changed): ' . $e->getMessage());
    }

    echo json_encode(['success' => true, 'message' => 'Password changed successfully']);
} else {
    echo json_encode(['success' => false, 'message' => 'Failed to update password']);
}

$stmt->close();
$conn->close();