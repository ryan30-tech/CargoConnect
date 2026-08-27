<?php
// update_profile.php
ob_start();
require_once 'config.php';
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

$data      = json_decode(file_get_contents('php://input'), true);
$full_name = trim($data['full_name'] ?? '');
$phone     = trim($data['phone']     ?? '');
$company   = trim($data['company']   ?? '');
$user_id   = $_SESSION['user_id'];

if (empty($full_name) || empty($phone)) {
    echo json_encode(['success' => false, 'message' => 'Name and phone are required']);
    exit();
}

if (!preg_match('/^[\+]?[\d\s\-\(\)]{7,15}$/', $phone)) {
    echo json_encode(['success' => false, 'message' => 'Please enter a valid phone number']);
    exit();
}

$stmt = $conn->prepare(
    "UPDATE users SET full_name = ?, phone = ?, company = ? WHERE id = ?"
);
$stmt->bind_param("sssi", $full_name, $phone, $company, $user_id);

if ($stmt->execute()) {
    // Update session name
    $_SESSION['full_name'] = $full_name;
    echo json_encode(['success' => true, 'message' => 'Profile updated successfully']);
} else {
    echo json_encode(['success' => false, 'message' => 'Update failed. Please try again.']);
}

$stmt->close();
$conn->close();
?>