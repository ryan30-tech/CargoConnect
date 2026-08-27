<?php
// ─────────────────────────────────────────────
//  CargoConnect Driver – dashboard.php
//  Returns all dashboard data as JSON
// ─────────────────────────────────────────────

require_once 'config.php';
requireDriverLogin();

$driver_id = $_SESSION['driver_id'];

// ── Driver profile ────────────────────────────
$driver = getDriver($conn);

// ── Earnings ─────────────────────────────────
// Today
$stmt = $conn->prepare(
    "SELECT COALESCE(SUM(amount), 0) AS total
     FROM driver_earnings
     WHERE driver_id = ? AND DATE(earned_at) = CURDATE()"
);
$stmt->bind_param("i", $driver_id);
$stmt->execute();
$earnings_today = $stmt->get_result()->fetch_assoc()['total'];
$stmt->close();

// This week
$stmt = $conn->prepare(
    "SELECT COALESCE(SUM(amount), 0) AS total
     FROM driver_earnings
     WHERE driver_id = ? AND YEARWEEK(earned_at, 1) = YEARWEEK(CURDATE(), 1)"
);
$stmt->bind_param("i", $driver_id);
$stmt->execute();
$earnings_week = $stmt->get_result()->fetch_assoc()['total'];
$stmt->close();

// This month
$stmt = $conn->prepare(
    "SELECT COALESCE(SUM(amount), 0) AS total
     FROM driver_earnings
     WHERE driver_id = ? AND MONTH(earned_at) = MONTH(CURDATE())
     AND YEAR(earned_at) = YEAR(CURDATE())"
);
$stmt->bind_param("i", $driver_id);
$stmt->execute();
$earnings_month = $stmt->get_result()->fetch_assoc()['total'];
$stmt->close();

// All time
$stmt = $conn->prepare(
    "SELECT COALESCE(SUM(amount), 0) AS total FROM driver_earnings WHERE driver_id = ?"
);
$stmt->bind_param("i", $driver_id);
$stmt->execute();
$earnings_total = $stmt->get_result()->fetch_assoc()['total'];
$stmt->close();

// ── Trip history ──────────────────────────────
$stmt = $conn->prepare(
    "SELECT b.id, b.ref_number, b.origin, b.destination, b.pickup_date,
            b.cargo_type, b.priority, b.status, b.driver_status,
            b.created_at, b.delivered_at,
            r.full_name AS recipient_name, r.phone AS recipient_phone,
            COALESCE(de.amount, 0) AS earning
     FROM bookings b
     LEFT JOIN recipients r ON b.recipient_id = r.id
     LEFT JOIN driver_earnings de ON de.booking_id = b.id AND de.driver_id = ?
     WHERE b.driver_id = ?
     ORDER BY b.created_at DESC
     LIMIT 50"
);
$stmt->bind_param("ii", $driver_id, $driver_id);
$stmt->execute();
$trips_result = $stmt->get_result();
$trips = [];
while ($row = $trips_result->fetch_assoc()) {
    $trips[] = $row;
}
$stmt->close();

// ── Ratings ───────────────────────────────────
$stmt = $conn->prepare(
    "SELECT dr.score, dr.comment, dr.created_at,
            u.full_name AS customer_name,
            b.ref_number, b.origin, b.destination
     FROM driver_ratings dr
     JOIN users u     ON dr.user_id    = u.id
     JOIN bookings b  ON dr.booking_id = b.id
     WHERE dr.driver_id = ?
     ORDER BY dr.created_at DESC
     LIMIT 20"
);
$stmt->bind_param("i", $driver_id);
$stmt->execute();
$ratings_result = $stmt->get_result();
$ratings = [];
while ($row = $ratings_result->fetch_assoc()) {
    $ratings[] = $row;
}
$stmt->close();

// ── Services ──────────────────────────────────
$stmt = $conn->prepare("SELECT cargo_type FROM driver_services WHERE driver_id = ?");
$stmt->bind_param("i", $driver_id);
$stmt->execute();
$services_result = $stmt->get_result();
$services = [];
while ($row = $services_result->fetch_assoc()) {
    $services[] = $row['cargo_type'];
}
$stmt->close();

// ── Return all data ───────────────────────────
echo json_encode([
    'success' => true,
    'driver'  => $driver,
    'earnings' => [
        'today'  => number_format((float)$earnings_today,  2),
        'week'   => number_format((float)$earnings_week,   2),
        'month'  => number_format((float)$earnings_month,  2),
        'total'  => number_format((float)$earnings_total,  2),
    ],
    'trips'    => $trips,
    'ratings'  => $ratings,
    'services' => $services,
]);

$conn->close();
?>