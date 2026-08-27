<?php
// add_recipient.php
ob_start();
require_once 'config.php';
ob_clean();
header('Content-Type: application/json');

if (empty($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit();
}

$data      = json_decode(file_get_contents('php://input'), true);
$full_name = trim($data['full_name'] ?? '');
$phone     = trim($data['phone']     ?? '');
$email     = trim($data['email']     ?? '');
$company   = trim($data['company']   ?? '');
$user_id   = $_SESSION['user_id'];

if (empty($full_name) || empty($phone)) {
    echo json_encode(['success' => false, 'message' => 'Name and phone are required']);
    exit();
}

$stmt = $conn->prepare(
    "INSERT INTO recipients (user_id, full_name, phone, email, company)
     VALUES (?, ?, ?, ?, ?)"
);
$stmt->bind_param("issss", $user_id, $full_name, $phone, $email, $company);

if ($stmt->execute()) {
    echo json_encode([
        'success'   => true,
        'message'   => 'Recipient added successfully',
        'recipient' => [
            'id'        => $conn->insert_id,
            'full_name' => $full_name,
            'phone'     => $phone,
            'email'     => $email,
            'company'   => $company
        ]
    ]);
} else {
    echo json_encode(['success' => false, 'message' => 'Failed to add recipient']);
}

$stmt->close();
$conn->close();
?>