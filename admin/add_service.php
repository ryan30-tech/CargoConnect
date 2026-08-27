<?php
// admin/add_service.php
require_once 'config.php';
requireAdmin();

$data = json_decode(file_get_contents('php://input'), true) ?? [];
$keyName     = trim($data['key_name'] ?? '');
$displayName = trim($data['display_name'] ?? '');
$description = trim($data['description'] ?? '');

$keyName = strtolower(preg_replace('/[^a-z0-9_]+/i', '', $keyName));

if ($keyName === '' || $displayName === '') {
    echo json_encode(['success' => false, 'message' => 'Key and display name are required']);
    $conn->close();
    exit();
}

$stmt = $conn->prepare("SELECT id FROM services WHERE key_name = ?");
$stmt->bind_param("s", $keyName);
$stmt->execute();
if ($stmt->get_result()->fetch_assoc()) {
    $stmt->close();
    echo json_encode(['success' => false, 'message' => 'A service with that key already exists']);
    $conn->close();
    exit();
}
$stmt->close();

$stmt = $conn->prepare(
    "INSERT INTO services (key_name, display_name, description, active) VALUES (?, ?, ?, 1)"
);
$stmt->bind_param("sss", $keyName, $displayName, $description);
$stmt->execute();
$newId = $conn->insert_id;
$stmt->close();

echo json_encode(['success' => true, 'id' => $newId]);

$conn->close();
