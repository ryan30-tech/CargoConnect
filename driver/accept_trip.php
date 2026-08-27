<?php
// driver/accept_trip.php
// Driver accepts an assigned booking → status becomes in_transit
require_once 'config.php';
require_once __DIR__ . '/../notifications.php';   // ← email notifications
requireDriverLogin();

$data       = json_decode(file_get_contents('php://input'), true);
$booking_id = (int)($data['booking_id'] ?? 0);
$driver_id  = $_SESSION['driver_id'];

if (!$booking_id) {
    echo json_encode(['success' => false, 'message' => 'Invalid booking']);
    exit();
}

// Verify this booking belongs to this driver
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

if ($booking['driver_status'] !== 'accepted') {
    echo json_encode(['success' => false, 'message' => 'Trip already in progress or completed']);
    exit();
}

// Defense in depth: refuse if this driver is already actively on a
// different trip (covers the rare race where two bookings get matched
// to the same driver before either is accepted).
$busyCheck = $conn->prepare(
    "SELECT id, ref_number FROM bookings
     WHERE driver_id = ? AND status = 'in_transit' AND id != ?
     LIMIT 1"
);
$busyCheck->bind_param("ii", $driver_id, $booking_id);
$busyCheck->execute();
$activeJob = $busyCheck->get_result()->fetch_assoc();
$busyCheck->close();

if ($activeJob) {
    echo json_encode([
        'success' => false,
        'message' => 'You already have an active trip in progress (' . $activeJob['ref_number'] . '). Finish it before starting another.'
    ]);
    exit();
}

// Update to in_transit
$stmt = $conn->prepare(
    "UPDATE bookings SET status = 'in_transit', driver_status = 'accepted' WHERE id = ?"
);
$stmt->bind_param("i", $booking_id);
$stmt->execute();
$stmt->close();

// ── Fetch full details + fire customer notification ────────────────────────
$detailsStmt = $conn->prepare(
    "SELECT b.id, b.ref_number, b.origin, b.destination, b.pickup_date, b.pickup_time,
            b.cargo_type, b.priority, IFNULL(b.price_kes, 0) AS price_kes,
            r.full_name AS recipient_name, r.phone AS recipient_phone,
            u.id AS customer_id, u.full_name AS customer_name, u.email AS customer_email,
            d.id AS driver_db_id, d.full_name AS driver_name, d.phone AS driver_phone,
            d.vehicle_type, d.vehicle_plate, d.avg_rating AS driver_rating,
            IFNULL(d.email,'') AS driver_email
     FROM bookings b
     JOIN recipients r ON b.recipient_id = r.id
     JOIN users u      ON b.user_id      = u.id
     LEFT JOIN drivers d ON b.driver_id  = d.id
     WHERE b.id = ?"
);
$detailsStmt->bind_param("i", $booking_id);
$detailsStmt->execute();
$row = $detailsStmt->get_result()->fetch_assoc();
$detailsStmt->close();

if ($row) {
    $bookingArr = [
        'id'              => $row['id'],
        'ref_number'      => $row['ref_number'],
        'origin'          => $row['origin'],
        'destination'     => $row['destination'],
        'pickup_date'     => $row['pickup_date'],
        'pickup_time'     => $row['pickup_time'],
        'cargo_type'      => $row['cargo_type'],
        'priority'        => $row['priority'],
        'price_kes'       => $row['price_kes'],
        'recipient_name'  => $row['recipient_name'],
        'recipient_phone' => $row['recipient_phone'],
    ];

    $customerArr = [
        'id'        => $row['customer_id'],
        'full_name' => $row['customer_name'],
        'email'     => $row['customer_email'],
    ];

    $driverArr = $row['driver_db_id'] ? [
        'id'            => $row['driver_db_id'],
        'full_name'     => $row['driver_name'],
        'phone'         => $row['driver_phone'],
        'vehicle_type'  => $row['vehicle_type'],
        'vehicle_plate' => $row['vehicle_plate'],
        'avg_rating'    => $row['driver_rating'],
        'email'         => $row['driver_email'],
    ] : null;

    // Customer gets the "confirmed" email — this is the moment the driver
    // actually accepted, so it's the real confirmation point for the customer.
    try {
        cc_notify_booking_confirmed($bookingArr, $customerArr, $driverArr);
    } catch (\Throwable $e) {
        error_log('[CargoConnect] Notification error (accept_trip): ' . $e->getMessage());
    }

    // Also send the "in transit" email since accept_trip.php moves status
    // straight to in_transit (there's no separate "confirmed" stage in this app).
    try {
        cc_notify_status_in_transit($bookingArr, $customerArr, $driverArr);
    } catch (\Throwable $e) {
        error_log('[CargoConnect] Notification error (accept_trip in_transit): ' . $e->getMessage());
    }
}

echo json_encode(['success' => true, 'message' => 'Trip started! Drive safe.']);
$conn->close();