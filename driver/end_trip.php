<?php
// driver/end_trip.php
// Driver marks delivery complete at destination.
// Status → awaiting_payment (admin must authorise payout before it becomes delivered).
require_once 'config.php';
require_once __DIR__ . '/../notifications.php';
requireDriverLogin();

$data       = json_decode(file_get_contents('php://input'), true);
$booking_id = (int)($data['booking_id'] ?? 0);
$driver_id  = $_SESSION['driver_id'];

if (!$booking_id) {
    echo json_encode(['success' => false, 'message' => 'Invalid booking']);
    exit();
}

// Verify booking belongs to this driver and is in_transit
$stmt = $conn->prepare(
    "SELECT id, status, driver_status FROM bookings WHERE id = ? AND driver_id = ?"
);
$stmt->bind_param("ii", $booking_id, $driver_id);
$stmt->execute();
$booking = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$booking) {
    echo json_encode(['success' => false, 'message' => 'Booking not found or not assigned to you']);
    exit();
}

// Already waiting for payment — don't double-submit
if ($booking['status'] === 'awaiting_payment') {
    echo json_encode(['success' => false, 'message' => 'Trip already submitted. Awaiting admin payment authorisation.']);
    exit();
}

// Already fully delivered
if ($booking['status'] === 'delivered') {
    echo json_encode(['success' => false, 'message' => 'This trip has already been completed and paid.']);
    exit();
}

if ($booking['status'] !== 'in_transit') {
    echo json_encode(['success' => false, 'message' => 'Trip is not currently in transit.']);
    exit();
}

// Defense in depth — block if already on another active trip
$busyCheck = $conn->prepare(
    "SELECT id, ref_number FROM bookings
     WHERE driver_id = ? AND status = 'in_transit' AND id != ?
     LIMIT 1"
);
$busyCheck->bind_param("ii", $driver_id, $booking_id);
$busyCheck->execute();
$otherActive = $busyCheck->get_result()->fetch_assoc();
$busyCheck->close();

// (Not blocking here — driver is ending their own trip, that's fine even if
//  another was somehow assigned. Just let it through.)

// ── Set awaiting_payment — admin must authorise payout ────────────────────
// delivered_at is stamped now (when driver physically delivered).
// The admin payment step later won't change this timestamp.
$stmt = $conn->prepare(
    "UPDATE bookings
     SET status = 'awaiting_payment',
         driver_status = 'completed',
         delivered_at = NOW()
     WHERE id = ?"
);
$stmt->bind_param("i", $booking_id);
$stmt->execute();
$stmt->close();

// Increment total trips on driver profile
$stmt = $conn->prepare("UPDATE drivers SET total_trips = total_trips + 1 WHERE id = ?");
$stmt->bind_param("i", $driver_id);
$stmt->execute();
$stmt->close();

echo json_encode([
    'success'      => true,
    'message'      => 'Delivery confirmed! Awaiting admin payment authorisation.',
    'delivered_at' => date('Y-m-d H:i:s'),
]);
$conn->close();