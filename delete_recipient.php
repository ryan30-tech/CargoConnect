<?php
// delete_recipient.php
ob_start();
require_once 'config.php';
ob_clean();
header('Content-Type: application/json');

if (empty($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit();
}

$data         = json_decode(file_get_contents('php://input'), true);
$recipient_id = (int)($data['recipient_id'] ?? 0);
$user_id      = $_SESSION['user_id'];

if (!$recipient_id) {
    echo json_encode(['success' => false, 'message' => 'Invalid recipient']);
    exit();
}

// Make sure recipient belongs to this user
$stmt = $conn->prepare(
    "SELECT id FROM recipients WHERE id = ? AND user_id = ?"
);
$stmt->bind_param("ii", $recipient_id, $user_id);
$stmt->execute();
$stmt->store_result();

if ($stmt->num_rows === 0) {
    echo json_encode(['success' => false, 'message' => 'Recipient not found']);
    $stmt->close();
    exit();
}
$stmt->close();

// Tag as nosave instead of deleting
// (keeps booking history intact since bookings reference recipient_id)
$stmt = $conn->prepare(
    "UPDATE recipients
     SET company = CONCAT('[nosave]', IFNULL(company, ''))
     WHERE id = ? AND user_id = ?"
);
$stmt->bind_param("ii", $recipient_id, $user_id);

if ($stmt->execute()) {
    echo json_encode(['success' => true, 'message' => 'Recipient removed from address book']);
} else {
    echo json_encode(['success' => false, 'message' => 'Failed to remove recipient']);
}

$stmt->close();
$conn->close();
?>