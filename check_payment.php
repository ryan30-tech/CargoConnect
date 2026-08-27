<?php
// CargoConnect – check_payment.php
// Called by the UI every 3 seconds while waiting for M-Pesa confirmation.
// Simulation: auto-confirms after the first poll (simulates customer entering PIN).
// Live: queries Daraja STK query endpoint.
ob_start();
require_once 'config.php';
require_once 'mpesa_config.php';
ob_clean();
header('Content-Type: application/json');

if (empty($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit();
}

$data       = json_decode(file_get_contents('php://input'), true);
$payment_id = (int)($data['payment_id'] ?? 0);
$user_id    = $_SESSION['user_id'];

if (!$payment_id) {
    echo json_encode(['success' => false, 'message' => 'Invalid payment ID']);
    exit();
}

// Fetch the payment record
$stmt = $conn->prepare(
    "SELECT id, status, is_simulated, checkout_request_id, amount_kes, platform_fee, driver_payout
     FROM payments WHERE id = ? AND user_id = ?"
);
$stmt->bind_param("ii", $payment_id, $user_id);
$stmt->execute();
$payment = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$payment) {
    echo json_encode(['success' => false, 'message' => 'Payment not found']);
    exit();
}

// Already confirmed
if ($payment['status'] === 'completed') {
    echo json_encode(['success' => true, 'status' => 'completed', 'payment_id' => $payment_id]);
    $conn->close(); exit();
}

if ($payment['status'] === 'failed' || $payment['status'] === 'cancelled') {
    echo json_encode(['success' => false, 'status' => $payment['status'], 'message' => 'Payment was not completed. Please try again.']);
    $conn->close(); exit();
}

// ── Simulation: confirm on first poll ─────────────────────────────────────
if ($payment['is_simulated']) {
    $receipt = 'SIM' . strtoupper(bin2hex(random_bytes(5)));
    $stmt = $conn->prepare(
        "UPDATE payments SET status = 'completed', mpesa_receipt = ?, completed_at = NOW() WHERE id = ?"
    );
    $stmt->bind_param("si", $receipt, $payment_id);
    $stmt->execute();
    $stmt->close();

    echo json_encode([
        'success'      => true,
        'status'       => 'completed',
        'payment_id'   => $payment_id,
        'receipt'      => $receipt,
        'amount_kes'   => $payment['amount_kes'],
        'platform_fee' => $payment['platform_fee'],
        'driver_payout'=> $payment['driver_payout'],
    ]);
    $conn->close(); exit();
}

// ── Live: query Daraja STK status ─────────────────────────────────────────
$token = mpesa_get_token();
if (!$token) {
    echo json_encode(['success' => false, 'status' => 'pending', 'message' => 'Could not reach M-Pesa. Retrying…']);
    $conn->close(); exit();
}

$timestamp = date('YmdHis');
$password  = base64_encode(MPESA_SHORTCODE . MPESA_PASSKEY . $timestamp);

$payload = [
    'BusinessShortCode' => MPESA_SHORTCODE,
    'Password'          => $password,
    'Timestamp'         => $timestamp,
    'CheckoutRequestID' => $payment['checkout_request_id'],
];

$ch = curl_init(MPESA_BASE_URL . '/mpesa/stkpushquery/v1/query');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => json_encode($payload),
    CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
    CURLOPT_TIMEOUT        => 15,
]);
$response = curl_exec($ch);
curl_close($ch);

$result = $response ? json_decode($response, true) : [];
$code   = $result['ResultCode'] ?? null;

if ($code === '0' || $code === 0) {
    // Success
    $receipt = $result['MpesaReceiptNumber'] ?? ('LIVE' . rand(100000,999999));
    $stmt = $conn->prepare(
        "UPDATE payments SET status = 'completed', mpesa_receipt = ?, completed_at = NOW() WHERE id = ?"
    );
    $stmt->bind_param("si", $receipt, $payment_id);
    $stmt->execute();
    $stmt->close();
    echo json_encode(['success' => true, 'status' => 'completed', 'payment_id' => $payment_id, 'receipt' => $receipt]);
} elseif ($code === '1032') {
    // Customer cancelled
    $conn->query("UPDATE payments SET status = 'cancelled' WHERE id = $payment_id");
    echo json_encode(['success' => false, 'status' => 'cancelled', 'message' => 'Payment was cancelled. Please try again.']);
} elseif ($code === '1037') {
    // Timeout — customer didn't respond
    $conn->query("UPDATE payments SET status = 'failed' WHERE id = $payment_id");
    echo json_encode(['success' => false, 'status' => 'failed', 'message' => 'M-Pesa request timed out. Please try again.']);
} else {
    // Still pending
    echo json_encode(['success' => false, 'status' => 'pending', 'message' => 'Waiting for M-Pesa confirmation…']);
}

$conn->close();