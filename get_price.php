<?php
// ─────────────────────────────────────────────
//  CargoConnect – get_price.php
//  Returns an ML-based price quote (KES) for the booking form.
//  Called via fetch() from app.js as the user fills in the booking.
//
//  Input  (JSON POST):
//    distance_km, load_weight_kg, vehicle_type, cargo_type,
//    priority, pickup_date (Y-m-d), pickup_time (H:i)
//  Output (JSON):
//    { success, price_kes, currency, source, demand }
// ─────────────────────────────────────────────

header('Content-Type: application/json');

require_once 'price_client.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit();
}

$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    echo json_encode(['success' => false, 'message' => 'Invalid request body']);
    exit();
}

if (!isset($data['distance_km']) || (float)$data['distance_km'] <= 0) {
    echo json_encode(['success' => false, 'message' => 'A valid distance is required to price the trip']);
    exit();
}

$result = cc_predict_price($data);
$f = $result['features'];

echo json_encode([
    'success'      => true,
    'price_kes'    => $result['price_kes'],
    'currency'     => 'KES',
    'source'       => $result['source'],            // 'ml' or 'fallback'
    'vehicle_type' => $f['vehicle_type'],
    'demand'       => [
        'score'        => $f['demand_score'],
        'is_peak_hour' => (bool)$f['is_peak_hour'],
        'is_weekend'   => (bool)$f['is_weekend'],
        'is_month_end' => (bool)$f['is_month_end'],
    ],
]);