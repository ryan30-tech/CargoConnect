<?php
// admin/assign_driver.php
// Auto-matches or manually assigns a driver to a booking
require_once 'config.php';
require_once __DIR__ . '/../notifications.php';   // ← email notifications (replaces sendEmail())
requireAdmin();

$data       = json_decode(file_get_contents('php://input'), true);
$booking_id = (int)($data['booking_id'] ?? 0);
$driver_id  = (int)($data['driver_id']  ?? 0); // 0 = auto-match

if (!$booking_id) {
    echo json_encode(['success' => false, 'message' => 'Invalid booking']);
    exit();
}

// ── Get booking details ───────────────────────
$stmt = $conn->prepare(
    "SELECT id, cargo_type, driver_id FROM bookings WHERE id = ?"
);
$stmt->bind_param("i", $booking_id);
$stmt->execute();
$booking = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$booking) {
    echo json_encode(['success' => false, 'message' => 'Booking not found']);
    exit();
}

if ($booking['driver_id']) {
    echo json_encode(['success' => false, 'message' => 'Booking already has a driver assigned']);
    exit();
}

// ── Auto-match logic ──────────────────────────
if ($driver_id === 0) {
    $cargo_type = $booking['cargo_type'];

    // A driver counts as "busy" if they have any booking that is confirmed
    // (accepted, not yet started) or in_transit (actively driving).
    $stmt = $conn->prepare(
        "SELECT d.id, d.full_name, d.phone, d.vehicle_type, d.vehicle_plate, d.avg_rating,
                IFNULL(d.email,'') AS email
         FROM drivers d
         JOIN driver_services ds ON ds.driver_id = d.id
         WHERE d.status = 'online'
         AND ds.cargo_type = ?
         AND d.id NOT IN (
             SELECT DISTINCT driver_id FROM bookings
             WHERE driver_id IS NOT NULL
             AND status IN ('confirmed', 'in_transit')
         )
         ORDER BY (d.avg_rating * 10 + LEAST(d.total_trips, 50)) DESC
         LIMIT 1"
    );
    $stmt->bind_param("s", $cargo_type);
    $stmt->execute();
    $driver = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$driver) {
        echo json_encode([
            'success' => false,
            'message' => 'No available drivers found for this cargo type. Try again later or assign manually.'
        ]);
        exit();
    }

    $driver_id = $driver['id'];
} else {
    // Manual assignment — fetch driver details and verify they're not busy
    $stmt = $conn->prepare(
        "SELECT id, full_name, phone, vehicle_type, vehicle_plate, avg_rating,
                IFNULL(email,'') AS email
         FROM drivers WHERE id = ?"
    );
    $stmt->bind_param("i", $driver_id);
    $stmt->execute();
    $driver = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$driver) {
        echo json_encode(['success' => false, 'message' => 'Driver not found']);
        exit();
    }

    // Block manual assignment to a driver who already has an active trip.
    $busyCheck = $conn->prepare(
        "SELECT id, ref_number FROM bookings
         WHERE driver_id = ? AND status IN ('confirmed', 'in_transit')
         LIMIT 1"
    );
    $busyCheck->bind_param("i", $driver_id);
    $busyCheck->execute();
    $activeJob = $busyCheck->get_result()->fetch_assoc();
    $busyCheck->close();

    if ($activeJob) {
        echo json_encode([
            'success' => false,
            'message' => $driver['full_name'] . ' is already on an active trip (' . $activeJob['ref_number'] . '). Assign a different driver or wait until they finish.'
        ]);
        exit();
    }
}

// ── Assign driver to booking ──────────────────
$stmt = $conn->prepare(
    "UPDATE bookings SET driver_id = ?, driver_status = 'accepted', status = 'confirmed' WHERE id = ?"
);
$stmt->bind_param("ii", $driver_id, $booking_id);

if ($stmt->execute()) {
    $stmt->close();

    // ── Fetch full booking + customer details for the email templates ──────
    $detailsStmt = $conn->prepare(
        "SELECT b.id, b.ref_number, b.origin, b.destination, b.pickup_date, b.pickup_time,
                b.cargo_type, b.priority, IFNULL(b.price_kes, 0) AS price_kes,
                r.full_name AS recipient_name, r.phone AS recipient_phone,
                r.email     AS recipient_email,
                u.id AS customer_id, u.full_name AS customer_name, u.email AS customer_email
         FROM bookings b
         JOIN recipients r ON b.recipient_id = r.id
         JOIN users u      ON b.user_id      = u.id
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
            'recipient_email' => $row['recipient_email'] ?? '',
            'recipient_phone' => $row['recipient_phone'],
        ];

        $customerArr = [
            'id'        => $row['customer_id'],
            'full_name' => $row['customer_name'],
            'email'     => $row['customer_email'],
        ];

        $driverArr = [
            'id'            => $driver['id'],
            'full_name'     => $driver['full_name'],
            'phone'         => $driver['phone'],
            'vehicle_type'  => $driver['vehicle_type'],
            'vehicle_plate' => $driver['vehicle_plate'],
            'avg_rating'    => $driver['avg_rating'],
            'email'         => $driver['email'],
        ];

        // Mirrors the automatic-match behaviour in booking.php:
        // customer gets "confirmed + driver details", driver gets "new job".
        try {
            cc_notify_booking_confirmed($bookingArr, $customerArr, $driverArr);
        } catch (\Throwable $e) {
            error_log('[CargoConnect] Notification error (assign_driver): ' . $e->getMessage());
        }
    }

    echo json_encode([
        'success' => true,
        'message' => 'Driver assigned successfully',
        'driver'  => [
            'id'           => $driver['id'],
            'full_name'    => $driver['full_name'],
            'phone'        => $driver['phone'],
            'vehicle_type' => $driver['vehicle_type'],
            'vehicle_plate'=> $driver['vehicle_plate'],
            'avg_rating'   => $driver['avg_rating'],
        ]
    ]);
} else {
    echo json_encode(['success' => false, 'message' => 'Failed to assign driver']);
}

$conn->close();