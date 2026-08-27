<?php
// get_my_bookings.php
// Returns all bookings for the logged-in customer
require_once 'config.php';

if (empty($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not logged in', 'redirect' => 'auth.html']);
    exit();
}

$user_id = $_SESSION['user_id'];

// Include the ML price only if the migration (sql/add_price_column.sql) has run,
// so the page keeps working before the column is added.
$priceCol = '';
$colCheck = $conn->query("SHOW COLUMNS FROM bookings LIKE 'price_kes'");
if ($colCheck && $colCheck->num_rows > 0) {
    $priceCol = 'b.price_kes,';
}

$stmt = $conn->prepare(
    "SELECT b.id, b.ref_number, b.origin, b.destination,
            b.pickup_date, b.pickup_time, b.cargo_type, b.cargo_details,
            $priceCol
            b.priority, b.status, b.driver_status,
            b.created_at, b.delivered_at,
            r.full_name  AS recipient_name,
            r.phone      AS recipient_phone,
            d.id         AS driver_id,
            d.full_name  AS driver_name,
            d.phone      AS driver_phone,
            d.vehicle_type, d.vehicle_plate, d.avg_rating AS driver_rating,
            -- check if already rated
            (SELECT COUNT(*) FROM driver_ratings dr
             WHERE dr.booking_id = b.id AND dr.user_id = ?) AS already_rated
     FROM bookings b
     JOIN recipients r ON b.recipient_id = r.id
     LEFT JOIN drivers d ON b.driver_id  = d.id
     WHERE b.user_id = ?
     ORDER BY b.created_at DESC"
);
$stmt->bind_param("ii", $user_id, $user_id);
$stmt->execute();
$result   = $stmt->get_result();
$bookings = [];
while ($row = $result->fetch_assoc()) $bookings[] = $row;
$stmt->close();

echo json_encode(['success' => true, 'bookings' => $bookings]);
$conn->close();
?>