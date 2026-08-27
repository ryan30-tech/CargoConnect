<?php
// CargoConnect – booking.php (payment-gated)
require_once 'config.php';
require_once 'price_client.php';
require_once 'notifications.php';

if (empty($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not logged in', 'redirect' => 'auth.html']);
    exit();
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit();
}

$data    = json_decode(file_get_contents('php://input'), true);
$user_id = $_SESSION['user_id'];

// ── 1. Verify payment first ───────────────────────────────────────────────
$payment_id = (int)($data['payment_id'] ?? 0);
if (!$payment_id) {
    echo json_encode(['success' => false, 'message' => 'Payment is required before confirming a booking.']);
    exit();
}

$pstmt = $conn->prepare(
    "SELECT id, amount_kes, platform_fee, driver_payout, discount_percent, original_amount_kes, insurance_kes
     FROM payments
     WHERE id = ? AND user_id = ? AND status = 'completed' AND booking_id = 0
     LIMIT 1"
);
$pstmt->bind_param("ii", $payment_id, $user_id);
$pstmt->execute();
$payment = $pstmt->get_result()->fetch_assoc();
$pstmt->close();

if (!$payment) {
    echo json_encode(['success' => false, 'message' => 'Payment not confirmed. Please complete M-Pesa payment first.']);
    exit();
}

// ── 2. Extract booking fields ─────────────────────────────────────────────
$origin       = trim($data['origin']       ?? '');
$destination  = trim($data['destination']  ?? '');
$pickup_date  = trim($data['pickup_date']  ?? '');
$pickup_time  = trim($data['pickup_time']  ?? '');
$instructions = trim($data['instructions'] ?? '');
$distance_km  = isset($data['distance_km']) ? (float)$data['distance_km'] : null;
$duration     = trim($data['duration']     ?? '');
$cargo_type   = trim($data['cargo_type']   ?? '');
$cargo_details= trim($data['cargo_details']?? '');
$priority     = trim($data['priority']     ?? 'Standard');
$vehicle_type = trim($data['vehicle_type'] ?? '');
$load_weight_kg = isset($data['load_weight_kg']) ? (float)$data['load_weight_kg'] : 0.0;
$recipient_id      = intval($data['recipient_id']      ?? 0);
$recipient_name    = trim($data['recipient_name']    ?? '');
$recipient_phone   = trim($data['recipient_phone']   ?? '');
$recipient_email   = trim($data['recipient_email']   ?? '');
$recipient_company = trim($data['recipient_company'] ?? '');
$save_recipient    = (bool)($data['save_recipient']  ?? true);

if (empty($origin) || empty($destination) || empty($pickup_date) || empty($cargo_type)) {
    echo json_encode(['success' => false, 'message' => 'Missing required booking fields.']);
    exit();
}
if (empty($recipient_name) || empty($recipient_phone)) {
    echo json_encode(['success' => false, 'message' => 'Recipient name and phone are required.']);
    exit();
}

// ── 3. Fetch customer ─────────────────────────────────────────────────────
$stmt = $conn->prepare("SELECT id, full_name, email, phone FROM users WHERE id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$customer = $stmt->get_result()->fetch_assoc();
$stmt->close();

// ── 4. Handle recipient ───────────────────────────────────────────────────
if ($recipient_id === 0) {
    $stmt = $conn->prepare("INSERT INTO recipients (user_id, full_name, phone, email, company) VALUES (?, ?, ?, ?, ?)");
    $stmt->bind_param("issss", $user_id, $recipient_name, $recipient_phone, $recipient_email, $recipient_company);
    if (!$stmt->execute()) {
        echo json_encode(['success' => false, 'message' => 'Failed to save recipient.']);
        $stmt->close(); exit();
    }
    $recipient_id = $conn->insert_id;
    $stmt->close();
    if (!$save_recipient) {
        $flag = $conn->prepare("UPDATE recipients SET company = CONCAT(IFNULL(company,''), '[nosave]') WHERE id = ? AND company NOT LIKE '%[nosave]%'");
        $flag->bind_param("i", $recipient_id);
        $flag->execute();
        $flag->close();
    }
} else {
    $stmt = $conn->prepare("SELECT id FROM recipients WHERE id = ? AND user_id = ?");
    $stmt->bind_param("ii", $recipient_id, $user_id);
    $stmt->execute();
    $stmt->store_result();
    if ($stmt->num_rows === 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid recipient.']);
        $stmt->close(); exit();
    }
    $stmt->close();
}

// ── 5. Generate unique ref ────────────────────────────────────────────────
do {
    $ref_number = 'CC-' . str_pad(rand(100000, 999999), 6, '0', STR_PAD_LEFT);
    $check = $conn->prepare("SELECT id FROM bookings WHERE ref_number = ?");
    $check->bind_param("s", $ref_number);
    $check->execute();
    $check->store_result();
    $exists = $check->num_rows > 0;
    $check->close();
} while ($exists);

// ── 6. Price split from confirmed payment ─────────────────────────────────
// payments.amount_kes is the TOTAL charged (fare + insurance) — bookings.price_kes
// tracks the fare only, with insurance broken out into its own column.
$insurance_kes      = (float)$payment['insurance_kes'];
$price_kes          = (float)$payment['amount_kes'] - $insurance_kes;
$platform_fee       = (float)$payment['platform_fee'];
$driver_payout      = (float)$payment['driver_payout'];
$discount_percent   = (int)$payment['discount_percent'];
$original_price_kes = $payment['original_amount_kes'] !== null ? (float)$payment['original_amount_kes'] : $price_kes;

// ── 7. Insert booking ─────────────────────────────────────────────────────
$stmt = $conn->prepare(
    "INSERT INTO bookings
        (user_id, recipient_id, origin, destination, distance_km, duration,
         pickup_date, pickup_time, instructions, cargo_type, cargo_details,
         priority, ref_number, price_kes, platform_fee_kes, driver_payout_kes,
         discount_percent, original_price_kes, insurance_kes, payment_status)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'paid')"
);
$stmt->bind_param(
    "iissdssssssssdddidd",
    $user_id, $recipient_id,
    $origin, $destination, $distance_km, $duration,
    $pickup_date, $pickup_time,
    $instructions, $cargo_type, $cargo_details, $priority,
    $ref_number,
    $price_kes, $platform_fee, $driver_payout,
    $discount_percent, $original_price_kes, $insurance_kes
);

if (!$stmt->execute()) {
    echo json_encode(['success' => false, 'message' => 'Failed to save booking. Please try again.']);
    $stmt->close(); exit();
}
$booking_id = $conn->insert_id;
$stmt->close();

// ── 8. Link payment to this booking ──────────────────────────────────────
$upd = $conn->prepare("UPDATE payments SET booking_id = ? WHERE id = ?");
$upd->bind_param("ii", $booking_id, $payment_id);
$upd->execute();
$upd->close();

// ── 9. Auto-match driver — single query, no sequential fallbacks ──────────
// Priority score: exact cargo match = 2, partial match = 1, any free driver = 0.
// Sorted by priority DESC then a blended rating+experience score DESC.
// Drivers busy on confirmed/in_transit bookings are excluded immediately.
$cargoFirst = explode(' ', $cargo_type)[0]; // e.g. "Cold" from "Cold chain"
$stmt = $conn->prepare(
    "SELECT d.id, d.full_name, d.phone, d.vehicle_type, d.vehicle_plate,
            d.avg_rating, IFNULL(d.email,'') AS email,
            MAX(
              CASE
                WHEN ds.cargo_type = ?       THEN 2
                WHEN ds.cargo_type LIKE ?    THEN 1
                ELSE 0
              END
            ) AS match_priority
     FROM drivers d
     LEFT JOIN driver_services ds ON ds.driver_id = d.id
     WHERE d.status = 'online'
       AND d.id NOT IN (
           SELECT DISTINCT driver_id FROM bookings
           WHERE driver_id IS NOT NULL
             AND status IN ('confirmed','in_transit')
       )
     GROUP BY d.id
     ORDER BY match_priority DESC, (d.avg_rating * 10 + LEAST(d.total_trips, 50)) DESC
     LIMIT 1"
);
$likeParam = '%' . $cargoFirst . '%';
$stmt->bind_param("ss", $cargo_type, $likeParam);
$stmt->execute();
$driver = $stmt->get_result()->fetch_assoc();
$stmt->close();

$driver_info = null;
if ($driver) {
    $upd = $conn->prepare("UPDATE bookings SET driver_id = ?, driver_status = 'accepted', status = 'confirmed' WHERE id = ?");
    $upd->bind_param("ii", $driver['id'], $booking_id);
    $upd->execute();
    $upd->close();
    $driver_info = $driver;
}

// ── 10. Notifications ─────────────────────────────────────────────────────
$bookingArr = [
    'id' => $booking_id, 'ref_number' => $ref_number,
    'origin' => $origin, 'destination' => $destination,
    'pickup_date' => $pickup_date, 'pickup_time' => $pickup_time,
    'cargo_type' => $cargo_type, 'priority' => $priority,
    'price_kes' => $price_kes,
    'recipient_name'  => $recipient_name,
    'recipient_phone' => $recipient_phone,
    'recipient_email' => $recipient_email,
];
try { cc_notify_booking_confirmed($bookingArr, $customer, $driver_info); }
catch (\Throwable $e) { error_log('[CargoConnect] Notification error: ' . $e->getMessage()); }

echo json_encode([
    'success'       => true,
    'message'       => 'Booking confirmed!',
    'ref_number'    => $ref_number,
    'booking_id'    => $booking_id,
    'price_kes'     => $price_kes,
    'platform_fee'  => $platform_fee,
    'driver_payout' => $driver_payout,
    'driver'        => $driver_info,
]);

$conn->close();