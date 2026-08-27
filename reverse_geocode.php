<?php
// reverse_geocode.php
// Converts GPS lat/lng to readable address using LocationIQ
ob_start();
require_once 'config.php';
ob_clean();
header('Content-Type: application/json');

define('LOCATIONIQ_KEY', 'pk.85a5be0ade7da7b2bf2d8653771a034b');

$data = json_decode(file_get_contents('php://input'), true);
$lat  = (float)($data['lat'] ?? 0);
$lng  = (float)($data['lng'] ?? 0);

if (!$lat || !$lng) {
    echo json_encode(['success' => false, 'message' => 'Invalid coordinates']);
    exit();
}

$url = 'https://us1.locationiq.com/v1/reverse?' . http_build_query([
    'key'    => LOCATIONIQ_KEY,
    'lat'    => $lat,
    'lon'    => $lng,
    'format' => 'json',
    'zoom'   => 16,
]);

$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 10);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['User-Agent: CargoConnect/1.0']);
$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if (!$response || $httpCode !== 200) {
    echo json_encode(['success' => false, 'message' => 'Could not determine your location']);
    exit();
}

$data = json_decode($response, true);

if (empty($data) || isset($data['error'])) {
    echo json_encode(['success' => false, 'message' => 'Could not determine your location']);
    exit();
}

$addr = $data['address'] ?? [];
$parts = [];

if (!empty($addr['suburb']))            $parts[] = $addr['suburb'];
elseif (!empty($addr['neighbourhood'])) $parts[] = $addr['neighbourhood'];
elseif (!empty($addr['quarter']))       $parts[] = $addr['quarter'];

if (!empty($addr['city']))       $parts[] = $addr['city'];
elseif (!empty($addr['town']))   $parts[] = $addr['town'];
elseif (!empty($addr['county'])) $parts[] = $addr['county'];

if (!empty($addr['country']) && empty($parts)) $parts[] = $addr['country'];

$address = !empty($parts) ? implode(', ', $parts) : ($data['display_name'] ?? 'Unknown location');

echo json_encode(['success' => true, 'address' => $address, 'lat' => $lat, 'lng' => $lng]);
?>