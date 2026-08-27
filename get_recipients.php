<?php
// get_recipients.php
// Returns saved recipients for the logged-in customer
ob_start();
require_once 'config.php';
ob_clean();
header('Content-Type: application/json');

if (empty($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'recipients' => []]);
    exit();
}

$user_id = $_SESSION['user_id'];

$stmt = $conn->prepare(
    "SELECT id, full_name, phone, email,
            REPLACE(company, '[nosave]', '') AS company
     FROM recipients
     WHERE user_id = ?
     AND (company NOT LIKE '%[nosave]%' OR company IS NULL)
     ORDER BY created_at DESC"
);
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result     = $stmt->get_result();
$recipients = [];
while ($row = $result->fetch_assoc()) {
    $recipients[] = $row;
}
$stmt->close();
$conn->close();

echo json_encode(['success' => true, 'recipients' => $recipients]);
?>