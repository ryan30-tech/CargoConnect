<?php
// CargoConnect – initiate_payment.php
ob_start();
require_once 'config.php';
require_once 'mpesa_config.php';
ob_clean();
header('Content-Type: application/json');

if (empty($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not logged in', 'redirect' => 'auth.html']);
    exit();
}

$data      = json_decode(file_get_contents('php://input'), true);
$user_id   = $_SESSION['user_id'];
$price_kes = (float)($data['price_kes'] ?? 0);
$phone_raw = trim($data['phone'] ?? '');
$insured   = !empty($data['insured']);

if ($price_kes <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid price. Please recalculate the route.']);
    exit();
}
if (empty($phone_raw)) {
    echo json_encode(['success' => false, 'message' => 'Please enter your M-Pesa phone number.']);
    exit();
}

// ── Loyalty discount (3-tier, based on completed bookings) ────────────────
$loyaltyStmt = $conn->prepare("SELECT COUNT(*) AS c FROM bookings WHERE user_id = ? AND status = 'delivered'");
$loyaltyStmt->bind_param("i", $user_id);
$loyaltyStmt->execute();
$completed_bookings = (int)$loyaltyStmt->get_result()->fetch_assoc()['c'];
$loyaltyStmt->close();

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

$discount_percent = $tier_discount_percent + ($monthly_bonus_applied ? 5 : 0);

$original_price_kes = $price_kes;
if ($discount_percent > 0) {
    $price_kes = round($price_kes * (1 - $discount_percent / 100), 2);
}

// ── Insurance (1.2% of the original, pre-discount fare) ────────────────────
$insurance_kes = $insured ? round($original_price_kes * 0.012, 2) : 0;
$total_charge  = round($price_kes + $insurance_kes, 2);

// Normalise phone to 254XXXXXXXXX
$phone = preg_replace('/[^0-9]/', '', $phone_raw);
if (substr($phone, 0, 1) === '0')   $phone = '254' . substr($phone, 1);
if (substr($phone, 0, 4) === '+254') $phone = substr($phone, 1);
if (!preg_match('/^254[17]\d{8}$/', $phone)) {
    echo json_encode(['success' => false, 'message' => 'Please enter a valid Safaricom number (07XX or 01XX).']);
    exit();
}

// Platform fee is locked to the ORIGINAL (pre-discount) price — the loyalty
// discount comes entirely out of the driver's share, not a proportional split.
// Insurance is a platform add-on service — its full amount goes to the
// platform, not split with the driver.
$fare_fee      = round($original_price_kes * (PLATFORM_FEE_PERCENT / 100), 2);
$platform_fee  = round($fare_fee + $insurance_kes, 2);
$driver_payout = round($price_kes - $fare_fee, 2);

if (MPESA_SIMULATE) {
    $fake_checkout_id = 'SIM-' . strtoupper(bin2hex(random_bytes(8)));
    $stmt = $conn->prepare(
        "INSERT INTO payments (booking_id, user_id, phone, amount_kes, platform_fee, driver_payout,
                               discount_percent, original_amount_kes, insurance_kes,
                               checkout_request_id, status, is_simulated)
         VALUES (0, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', 1)"
    );
    $stmt->bind_param("isdddidds", $user_id, $phone, $total_charge, $platform_fee, $driver_payout,
        $discount_percent, $original_price_kes, $insurance_kes, $fake_checkout_id);
    if (!$stmt->execute()) {
        echo json_encode(['success' => false, 'message' => 'Could not initiate payment. Please try again.']);
        $stmt->close(); exit();
    }
    $payment_id = $conn->insert_id;
    $stmt->close();
    echo json_encode([
        'success'                => true,
        'simulated'              => true,
        'payment_id'             => $payment_id,
        'checkout_request_id'    => $fake_checkout_id,
        'amount_kes'             => $total_charge,
        'platform_fee'           => $platform_fee,
        'driver_payout'          => $driver_payout,
        'phone_display'          => substr($phone_raw, 0, 4) . '****' . substr($phone_raw, -3),
        'discount_percent'       => $discount_percent,
        'tier_discount_percent'  => $tier_discount_percent,
        'monthly_bonus_applied'  => $monthly_bonus_applied,
        'original_amount_kes'    => $discount_percent > 0 ? $original_price_kes : null,
        'insurance_kes'          => $insurance_kes,
    ]);
    $conn->close();
    exit();
}

// Live Daraja
$result = mpesa_stk_push($phone, $total_charge, 'CC-PAY');
if (!$result['success']) {
    echo json_encode(['success' => false, 'message' => $result['message']]);
    $conn->close(); exit();
}
$stmt = $conn->prepare(
    "INSERT INTO payments (booking_id, user_id, phone, amount_kes, platform_fee, driver_payout,
                           discount_percent, original_amount_kes, insurance_kes,
                           merchant_request_id, checkout_request_id, status, is_simulated)
     VALUES (0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', 0)"
);
$stmt->bind_param("isdddiddss", $user_id, $phone, $total_charge, $platform_fee, $driver_payout,
    $discount_percent, $original_price_kes, $insurance_kes, $result['merchant_request_id'], $result['checkout_request_id']);
if (!$stmt->execute()) {
    echo json_encode(['success' => false, 'message' => 'Payment initiated but could not record it.']);
    $stmt->close(); exit();
}
$payment_id = $conn->insert_id;
$stmt->close();

echo json_encode([
    'success'                => true,
    'simulated'              => false,
    'payment_id'             => $payment_id,
    'checkout_request_id'    => $result['checkout_request_id'],
    'amount_kes'             => $total_charge,
    'platform_fee'           => $platform_fee,
    'driver_payout'          => $driver_payout,
    'phone_display'          => substr($phone_raw, 0, 4) . '****' . substr($phone_raw, -3),
    'message'                => $result['message'],
    'discount_percent'       => $discount_percent,
    'tier_discount_percent'  => $tier_discount_percent,
    'monthly_bonus_applied'  => $monthly_bonus_applied,
    'original_amount_kes'    => $discount_percent > 0 ? $original_price_kes : null,
    'insurance_kes'          => $insurance_kes,
]);
$conn->close();