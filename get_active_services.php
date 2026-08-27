<?php
// get_active_services.php
// Public, read-only: the list of active cargo-type services offered by
// CargoConnect. Consumed by the customer booking form (index.html/app.js)
// and the driver signup/profile pages (driver/auth.html, driver/index.html)
// so a service added/deactivated in admin actually changes what's offered.
require_once 'config.php';

$services = [];
$result = $conn->query(
    "SELECT key_name, display_name FROM services WHERE active = 1 ORDER BY display_name ASC"
);
while ($row = $result->fetch_assoc()) {
    $services[] = ['key_name' => $row['key_name'], 'display_name' => $row['display_name']];
}

echo json_encode(['success' => true, 'services' => $services]);

$conn->close();
