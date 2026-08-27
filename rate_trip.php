<?php
// rate_trip.php  (with driver rating email notification)
// Customer rates driver after delivery
ob_start();
require_once 'config.php';
require_once 'notifications.php';   // ← email notifications
ob_clean();
header('Content-Type: application/json');

if (empty($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit();
}

$data       = json_decode(file_get_contents('php://input'), true);
$booking_id = (int)($data['booking_id'] ?? 0);
$score      = (int)($data['score']      ?? 0);
$comment    = trim($data['comment']     ?? '');
$user_id    = $_SESSION['user_id'];

if (!$booking_id || $score < 1 || $score > 5) {
    echo json_encode(['success' => false, 'message' => 'Invalid rating']);
    exit();
}

// Verify booking belongs to this user and is delivered
$stmt = $conn->prepare(
    "SELECT id, driver_id, status FROM bookings WHERE id = ? AND user_id = ?"
);
$stmt->bind_param("ii", $booking_id, $user_id);
$stmt->execute();
$booking = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$booking) {
    echo json_encode(['success' => false, 'message' => 'Booking not found']);
    exit();
}

if ($booking['status'] !== 'delivered') {
    echo json_encode(['success' => false, 'message' => 'Can only rate delivered bookings']);
    exit();
}

if (!$booking['driver_id']) {
    echo json_encode(['success' => false, 'message' => 'No driver assigned to rate']);
    exit();
}

// Check not already rated
$stmt = $conn->prepare("SELECT id FROM driver_ratings WHERE booking_id = ? AND user_id = ?");
$stmt->bind_param("ii", $booking_id, $user_id);
$stmt->execute();
$stmt->store_result();
if ($stmt->num_rows > 0) {
    echo json_encode(['success' => false, 'message' => 'You have already rated this trip']);
    $stmt->close();
    exit();
}
$stmt->close();

// Insert rating
$driver_id = $booking['driver_id'];
$stmt = $conn->prepare(
    "INSERT INTO driver_ratings (driver_id, booking_id, user_id, score, comment) VALUES (?, ?, ?, ?, ?)"
);
$stmt->bind_param("iiiis", $driver_id, $booking_id, $user_id, $score, $comment);
$stmt->execute();
$stmt->close();

// Update driver average rating
$stmt = $conn->prepare(
    "UPDATE drivers SET avg_rating = (
        SELECT AVG(score) FROM driver_ratings WHERE driver_id = ?
     ) WHERE id = ?"
);
$stmt->bind_param("ii", $driver_id, $driver_id);
$stmt->execute();
$stmt->close();

// ── Fetch driver + customer for notification ──────────────────────────────
$driverStmt = $conn->prepare(
    "SELECT id, full_name, phone, IFNULL(email,'') AS email, avg_rating FROM drivers WHERE id = ?"
);
$driverStmt->bind_param("i", $driver_id);
$driverStmt->execute();
$driver = $driverStmt->get_result()->fetch_assoc();
$driverStmt->close();

$custStmt = $conn->prepare("SELECT id, full_name, email FROM users WHERE id = ?");
$custStmt->bind_param("i", $user_id);
$custStmt->execute();
$customer = $custStmt->get_result()->fetch_assoc();
$custStmt->close();

// ── Send notification email to driver ────────────────────────────────────
if ($driver && $customer) {
    try {
        cc_notify_rating_received(
            ['score' => $score, 'comment' => $comment],
            $driver,
            $customer
        );
    } catch (\Throwable $e) {
        error_log('[CargoConnect] Notification error (rating_received): ' . $e->getMessage());
    }
}

echo json_encode(['success' => true, 'message' => 'Thank you for your rating!']);
$conn->close();