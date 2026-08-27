<?php
// get_loyalty_status.php
ob_start();
require_once 'config.php';
ob_clean();
header('Content-Type: application/json');

if (empty($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit();
}

$user_id = $_SESSION['user_id'];

$stmt = $conn->prepare("SELECT COUNT(*) AS c FROM bookings WHERE user_id = ? AND status = 'delivered'");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$completed_bookings = (int)$stmt->get_result()->fetch_assoc()['c'];
$stmt->close();

$tier_discount_percent = 0;
if ($completed_bookings >= 30)      $tier_discount_percent = 15;
elseif ($completed_bookings >= 15)  $tier_discount_percent = 10;
elseif ($completed_bookings >= 5)   $tier_discount_percent = 5;

// ── Monthly top-customer bonus (admin toggle, stacks on top of the tier) ──
$monthly_bonus_applied = false;
$bonusRow = $conn->query(
    "SELECT value FROM settings WHERE name = 'monthly_top_customer_bonus_enabled'"
)->fetch_assoc();
if ($bonusRow && $bonusRow['value'] === '1') {
    $topCustomer = $conn->query(
        "SELECT u.id
         FROM users u
         JOIN bookings b ON b.user_id = u.id
            AND b.status = 'delivered'
            AND MONTH(b.delivered_at) = MONTH(CURDATE())
            AND YEAR(b.delivered_at)  = YEAR(CURDATE())
         GROUP BY u.id
         ORDER BY COUNT(b.id) DESC, SUM(b.price_kes) DESC
         LIMIT 1"
    )->fetch_assoc();
    if ($topCustomer && (int)$topCustomer['id'] === (int)$user_id) {
        $monthly_bonus_applied = true;
    }
}

$monthly_bonus_percent = $monthly_bonus_applied ? 5 : 0;

echo json_encode([
    'success'                => true,
    'completed_bookings'     => $completed_bookings,
    'tier_discount_percent'  => $tier_discount_percent,
    'monthly_bonus_applied'  => $monthly_bonus_applied,
    'monthly_bonus_percent'  => $monthly_bonus_percent,
    'discount_percent'       => $tier_discount_percent + $monthly_bonus_percent,
]);

$conn->close();
