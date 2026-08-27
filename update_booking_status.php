<?php
// ─────────────────────────────────────────────
//  CargoConnect – update_booking_status.php
//  Called by the driver portal (or admin panel)
//  to move a booking through its lifecycle.
//
//  POST JSON: { booking_id, status }
//  status values: 'in_transit' | 'cancelled'
//  ('delivered' is NOT settable here -- that only happens via the driver's
//  own end_trip.php ending the trip, followed by admin/complete_trip.php
//  confirming payment. Neither drivers nor admins can jump straight to
//  'delivered' through this endpoint.)
//
//  On 'in_transit' → emails customer
// ─────────────────────────────────────────────

ob_start();
require_once 'config.php';
require_once 'notifications.php';
ob_clean();
header('Content-Type: application/json');

// Allow drivers (session role = 'driver') or admins.
// Adapt this guard to however your driver portal authenticates.
$isDriver = !empty($_SESSION['driver_id']);
$isAdmin  = !empty($_SESSION['admin_id']);

if (!$isDriver && !$isAdmin) {
    echo json_encode(['success' => false, 'message' => 'Unauthorised']);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit();
}

$data       = json_decode(file_get_contents('php://input'), true);
$booking_id = (int)($data['booking_id'] ?? 0);
$new_status = trim($data['status'] ?? '');
$allowed    = ['in_transit', 'cancelled'];

if (!$booking_id || !in_array($new_status, $allowed, true)) {
    $message = $new_status === 'delivered'
        ? "Status can't be set to Delivered directly -- the driver must end the trip, then an admin confirms payment."
        : 'Invalid booking ID or status';
    echo json_encode(['success' => false, 'message' => $message]);
    exit();
}

// Verify driver owns this booking (skip check for admins)
if ($isDriver) {
    $chk = $conn->prepare(
        "SELECT id FROM bookings WHERE id = ? AND driver_id = ?"
    );
    $chk->bind_param("ii", $booking_id, $_SESSION['driver_id']);
    $chk->execute();
    $chk->store_result();
    if ($chk->num_rows === 0) {
        echo json_encode(['success' => false, 'message' => 'Booking not found']);
        $chk->close(); exit();
    }
    $chk->close();
}

// ── Update status ─────────────────────────────────────────────────────────
$upd = $conn->prepare("UPDATE bookings SET status = ? WHERE id = ?");
$upd->bind_param("si", $new_status, $booking_id);

if (!$upd->execute()) {
    echo json_encode(['success' => false, 'message' => 'Failed to update status']);
    $upd->close(); exit();
}
$upd->close();

// ── Fetch full booking + customer + driver for notifications ──────────────
$stmt = $conn->prepare(
    "SELECT b.id, b.ref_number, b.origin, b.destination,
            b.pickup_date, b.pickup_time, b.cargo_type, b.priority,
            IFNULL(b.price_kes, 0) AS price_kes,
            r.full_name  AS recipient_name,
            r.phone      AS recipient_phone,
            u.id         AS customer_id,
            u.full_name  AS customer_name,
            u.email      AS customer_email,
            d.id         AS driver_db_id,
            d.full_name  AS driver_name,
            d.phone      AS driver_phone,
            d.vehicle_type, d.vehicle_plate,
            d.avg_rating AS driver_rating,
            IFNULL(d.email,'') AS driver_email
     FROM bookings b
     JOIN recipients r ON b.recipient_id = r.id
     JOIN users u      ON b.user_id      = u.id
     LEFT JOIN drivers d ON b.driver_id  = d.id
     WHERE b.id = ?"
);
$stmt->bind_param("i", $booking_id);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$row) {
    echo json_encode(['success' => true, 'message' => 'Status updated (notification skipped — booking not found)']);
    $conn->close(); exit();
}

$booking = [
    'id'             => $row['id'],
    'ref_number'     => $row['ref_number'],
    'origin'         => $row['origin'],
    'destination'    => $row['destination'],
    'pickup_date'    => $row['pickup_date'],
    'pickup_time'    => $row['pickup_time'],
    'cargo_type'     => $row['cargo_type'],
    'priority'       => $row['priority'],
    'price_kes'      => $row['price_kes'],
    'recipient_name' => $row['recipient_name'],
    'recipient_phone'=> $row['recipient_phone'],
];

$customer = [
    'id'        => $row['customer_id'],
    'full_name' => $row['customer_name'],
    'email'     => $row['customer_email'],
];

$driver = $row['driver_db_id'] ? [
    'id'           => $row['driver_db_id'],
    'full_name'    => $row['driver_name'],
    'phone'        => $row['driver_phone'],
    'vehicle_type' => $row['vehicle_type'],
    'vehicle_plate'=> $row['vehicle_plate'],
    'avg_rating'   => $row['driver_rating'],
    'email'        => $row['driver_email'],
] : null;

// ── Fire the right notification ───────────────────────────────────────────
try {
    if ($new_status === 'in_transit') {
        cc_notify_status_in_transit($booking, $customer, $driver);
    }
    // 'cancelled' — no email by default; add cc_notify_cancelled() if needed
} catch (\Throwable $e) {
    error_log('[CargoConnect] Notification error (status_update): ' . $e->getMessage());
}

echo json_encode([
    'success' => true,
    'message' => 'Status updated to ' . $new_status,
    'booking_id' => $booking_id,
]);

$conn->close();