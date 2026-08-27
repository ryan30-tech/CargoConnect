<?php
// driver/update_profile.php
ob_start();
require_once 'config.php';
require_once __DIR__ . '/../notifications.php';
ob_clean();
header('Content-Type: application/json');
requireDriverLogin();

$data           = json_decode(file_get_contents('php://input'), true);
$full_name      = trim($data['full_name']      ?? '');
$phone          = trim($data['phone']          ?? '');
$vehicle_type   = trim($data['vehicle_type']   ?? '');
$vehicle_plate  = trim($data['vehicle_plate']  ?? '');
$services       = $data['services']            ?? [];
$driver_id      = $_SESSION['driver_id'];

if (empty($full_name) || empty($phone) || empty($vehicle_type) || empty($vehicle_plate)) {
    echo json_encode(['success' => false, 'message' => 'All required fields must be filled']);
    exit();
}

// Update main driver record
$stmt = $conn->prepare(
    "UPDATE drivers SET full_name = ?, phone = ?, vehicle_type = ?, vehicle_plate = ? WHERE id = ?"
);
$stmt->bind_param("ssssi", $full_name, $phone, $vehicle_type, $vehicle_plate, $driver_id);
if (!$stmt->execute()) {
    echo json_encode(['success' => false, 'message' => 'Failed to update profile']);
    $stmt->close(); exit();
}
$stmt->close();

// Update services if provided
if (!empty($services)) {
    $del = $conn->prepare("DELETE FROM driver_services WHERE driver_id = ?");
    $del->bind_param("i", $driver_id);
    $del->execute();
    $del->close();

    $ins = $conn->prepare("INSERT INTO driver_services (driver_id, cargo_type) VALUES (?, ?)");
    foreach ($services as $cargo_type) {
        $cargo_type = trim($cargo_type);
        if (!empty($cargo_type)) {
            $ins->bind_param("is", $driver_id, $cargo_type);
            $ins->execute();
        }
    }
    $ins->close();
}

// Update session name
$_SESSION['driver_name'] = $full_name;

echo json_encode(['success' => true, 'message' => 'Profile updated successfully']);
$conn->close();