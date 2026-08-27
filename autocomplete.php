<?php
// autocomplete.php
// Live location suggestions via LocationIQ (free tier, autocomplete-friendly)
ob_start();
require_once 'config.php';
ob_clean();
header('Content-Type: application/json');

// ── Your LocationIQ Access Token ──────────────
define('LOCATIONIQ_KEY', 'pk.85a5be0ade7da7b2bf2d8653771a034b');

$query = trim($_GET['q'] ?? '');

if (strlen($query) < 3) {
    echo json_encode(['success' => true, 'results' => []]);
    exit();
}

$url = 'https://api.locationiq.com/v1/autocomplete?' . http_build_query([
    'key'          => LOCATIONIQ_KEY,
    'q'            => $query,
    'countrycodes' => 'ke',
    'limit'        => 6,
    'format'       => 'json',
]);

$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 8);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['User-Agent: CargoConnect/1.0']);
$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if (!$response || $httpCode !== 200) {
    echo json_encode(['success' => true, 'results' => []]);
    exit();
}

$data = json_decode($response, true);
$results = [];

if (is_array($data)) {
    foreach ($data as $item) {
        $results[] = [
            'display_name' => $item['display_name'],
            'lat'          => (float)$item['lat'],
            'lng'          => (float)$item['lon'],
        ];
    }
}

echo json_encode(['success' => true, 'results' => $results]);
?>