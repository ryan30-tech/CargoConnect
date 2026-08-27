<?php
// driver/update_email.php
ob_start();
require_once 'config.php';
require_once __DIR__ . '/../notifications.php';
ob_clean();
header('Content-Type: application/json');
requireDriverLogin();

$data             = json_decode(file_get_contents('php://input'), true);
$new_email        = trim($data['new_email']        ?? '');
$current_password = $data['current_password']      ?? '';
$driver_id        = $_SESSION['driver_id'];

if (empty($new_email) || empty($current_password)) {
    echo json_encode(['success' => false, 'message' => 'New email and current password are required']);
    exit();
}

if (!filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'message' => 'Please enter a valid email address']);
    exit();
}

// Check email not already taken by another driver or any user
$chk = $conn->prepare("SELECT id FROM drivers WHERE email = ? AND id != ?");
$chk->bind_param("si", $new_email, $driver_id);
$chk->execute(); $chk->store_result();
if ($chk->num_rows > 0) {
    echo json_encode(['success' => false, 'message' => 'This email is already registered to another driver account']);
    $chk->close(); exit();
}
$chk->close();

// Verify current password
$stmt = $conn->prepare("SELECT password_hash FROM drivers WHERE id = ?");
$stmt->bind_param("i", $driver_id);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!password_verify($current_password, $row['password_hash'])) {
    echo json_encode(['success' => false, 'message' => 'Current password is incorrect']);
    exit();
}

// Update email
$stmt = $conn->prepare("UPDATE drivers SET email = ? WHERE id = ?");
$stmt->bind_param("si", $new_email, $driver_id);

if ($stmt->execute()) {
    $_SESSION['driver_email'] = $new_email;
    echo json_encode(['success' => true, 'message' => 'Email updated successfully', 'new_email' => $new_email]);
} else {
    echo json_encode(['success' => false, 'message' => 'Failed to update email. Please try again.']);
}

$stmt->close();
$conn->close();