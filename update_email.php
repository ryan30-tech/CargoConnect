<?php
// update_email.php
ob_start();
require_once 'config.php';
ob_clean();
header('Content-Type: application/json');

if (empty($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit();
}

$data             = json_decode(file_get_contents('php://input'), true);
$new_email        = trim($data['new_email']        ?? '');
$current_password = $data['current_password']      ?? '';
$user_id          = $_SESSION['user_id'];

if (empty($new_email) || empty($current_password)) {
    echo json_encode(['success' => false, 'message' => 'New email and current password are required']);
    exit();
}

if (!filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'message' => 'Please enter a valid email address']);
    exit();
}

// Check email not already taken
$stmt = $conn->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
$stmt->bind_param("si", $new_email, $user_id);
$stmt->execute();
$stmt->store_result();
if ($stmt->num_rows > 0) {
    echo json_encode(['success' => false, 'message' => 'This email is already used by another account']);
    $stmt->close(); exit();
}
$stmt->close();

// Verify current password
$stmt = $conn->prepare("SELECT password_hash FROM users WHERE id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!password_verify($current_password, $row['password_hash'])) {
    echo json_encode(['success' => false, 'message' => 'Current password is incorrect']);
    exit();
}

// Update email
$stmt = $conn->prepare("UPDATE users SET email = ? WHERE id = ?");
$stmt->bind_param("si", $new_email, $user_id);
if ($stmt->execute()) {
    $_SESSION['email'] = $new_email;
    echo json_encode(['success' => true, 'message' => 'Email updated successfully', 'new_email' => $new_email]);
} else {
    echo json_encode(['success' => false, 'message' => 'Failed to update email']);
}
$stmt->close();
$conn->close();
?>