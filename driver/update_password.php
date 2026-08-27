<?php
// driver/update_password.php
ob_start();
require_once 'config.php';
require_once __DIR__ . '/../notifications.php';
ob_clean();
header('Content-Type: application/json');
requireDriverLogin();

$data             = json_decode(file_get_contents('php://input'), true);
$current_password = $data['current_password'] ?? '';
$new_password     = $data['new_password']     ?? '';
$confirm_password = $data['confirm_password'] ?? '';
$driver_id        = $_SESSION['driver_id'];

if (empty($current_password) || empty($new_password) || empty($confirm_password)) {
    echo json_encode(['success' => false, 'message' => 'All password fields are required']);
    exit();
}
if (strlen($new_password) < 6) {
    echo json_encode(['success' => false, 'message' => 'New password must be at least 6 characters']);
    exit();
}
if ($new_password !== $confirm_password) {
    echo json_encode(['success' => false, 'message' => 'Passwords do not match']);
    exit();
}

$stmt = $conn->prepare("SELECT full_name, email, password_hash FROM drivers WHERE id = ?");
$stmt->bind_param("i", $driver_id);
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
$stmt = $conn->prepare("UPDATE drivers SET password_hash = ? WHERE id = ?");
$stmt->bind_param("si", $new_hash, $driver_id);

if ($stmt->execute()) {
    // Security notification email
    try {
        cc_notify_password_reset_confirm(['full_name' => $row['full_name'], 'email' => $row['email']]);
    } catch (\Throwable $e) {
        error_log('[CargoConnect] Driver password notification error: ' . $e->getMessage());
    }
    echo json_encode(['success' => true, 'message' => 'Password updated successfully']);
} else {
    echo json_encode(['success' => false, 'message' => 'Failed to update password']);
}

$stmt->close();
$conn->close();