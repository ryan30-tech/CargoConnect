<?php
// driver/update_status.php
require_once 'config.php';
requireDriverLogin();

$data   = json_decode(file_get_contents('php://input'), true);
$status = $data['status'] ?? 'offline';
if (!in_array($status, ['online', 'offline'])) $status = 'offline';

$id   = $_SESSION['driver_id'];
$stmt = $conn->prepare("UPDATE drivers SET status = ? WHERE id = ?");
$stmt->bind_param("si", $status, $id);
$stmt->execute();
$stmt->close();

echo json_encode(['success' => true, 'status' => $status]);
$conn->close();
?>
