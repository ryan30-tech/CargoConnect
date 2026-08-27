<?php
// driver/get_profile.php
// Returns driver profile data for the profile tab
require_once 'config.php';
requireDriverLogin();

$driver = getDriver($conn);

if (!$driver) {
    echo json_encode(['success' => false, 'message' => 'Driver not found']);
    exit();
}

// Fetch services
$stmt = $conn->prepare("SELECT cargo_type FROM driver_services WHERE driver_id = ?");
$stmt->bind_param("i", $driver['id']);
$stmt->execute();
$result = $stmt->get_result();
$services = [];
while ($row = $result->fetch_assoc()) $services[] = $row['cargo_type'];
$stmt->close();

echo json_encode([
    'success' => true,
    'driver'  => $driver,
    'services'=> $services,
]);
$conn->close();