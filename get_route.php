<?php
// get_route.php
// Geocoding via LocationIQ + routing via OSRM (public routing server)
ob_start();
require_once 'config.php';
ob_clean();
header('Content-Type: application/json');

define('LOCATIONIQ_KEY', 'pk.85a5be0ade7da7b2bf2d8653771a034b');

$data        = json_decode(file_get_contents('php://input'), true);
$origin      = trim($data['origin']      ?? '');
$destination = trim($data['destination'] ?? '');
$origin_lat  = $data['origin_lat']       ?? null;
$origin_lng  = $data['origin_lng']       ?? null;
$dest_lat    = $data['dest_lat']         ?? null;
$dest_lng    = $data['dest_lng']         ?? null;

if (empty($origin) || empty($destination)) {
    echo json_encode(['success' => false, 'message' => 'Origin and destination are required']);
    exit();
}

// ── Geocode via LocationIQ (only if coords not already provided from autocomplete selection) ──
function geocodeViaLocationIQ($query) {
    $url = 'https://us1.locationiq.com/v1/search?' . http_build_query([
        'key'          => LOCATIONIQ_KEY,
        'q'            => $query,
        'format'       => 'json',
        'limit'        => 1,
        'countrycodes' => 'ke',
    ]);

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['User-Agent: CargoConnect/1.0']);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (!$response || $httpCode !== 200) return null;

    $results = json_decode($response, true);
    if (empty($results) || !is_array($results)) return null;

    return [
        'lat'  => (float)$results[0]['lat'],
        'lng'  => (float)$results[0]['lon'],
        'name' => $results[0]['display_name'],
    ];
}

$originGeo = ($origin_lat && $origin_lng)
    ? ['lat' => (float)$origin_lat, 'lng' => (float)$origin_lng, 'name' => $origin]
    : geocodeViaLocationIQ($origin);

if (!$originGeo) {
    echo json_encode(['success' => false, 'message' => 'Could not find origin location. Please be more specific.']);
    exit();
}

$destGeo = ($dest_lat && $dest_lng)
    ? ['lat' => (float)$dest_lat, 'lng' => (float)$dest_lng, 'name' => $destination]
    : geocodeViaLocationIQ($destination);

if (!$destGeo) {
    echo json_encode(['success' => false, 'message' => 'Could not find destination location. Please be more specific.']);
    exit();
}

// ── Get route from OSRM (public routing — no key needed, fine for confirmed coordinate pairs) ──
$coordString = $originGeo['lng'] . ',' . $originGeo['lat'] . ';' . $destGeo['lng'] . ',' . $destGeo['lat'];
$osrmUrl = "https://router.project-osrm.org/route/v1/driving/{$coordString}?overview=full&geometries=geojson&steps=true";

$ch = curl_init($osrmUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 15);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['User-Agent: CargoConnect/1.0']);
$osrmResponse = curl_exec($ch);
$osrmHttpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if (!$osrmResponse || $osrmHttpCode !== 200) {
    echo json_encode(['success' => false, 'message' => 'Could not reach routing service. Please try again.']);
    exit();
}

$osrmData = json_decode($osrmResponse, true);

if (($osrmData['code'] ?? '') !== 'Ok' || empty($osrmData['routes'])) {
    echo json_encode(['success' => false, 'message' => 'Could not calculate a route between these locations.']);
    exit();
}

$route       = $osrmData['routes'][0];
$distance_m  = $route['distance'];
$duration_s  = $route['duration'];
$distance_km = round($distance_m / 1000, 1);

$hours   = floor($duration_s / 3600);
$minutes = round(($duration_s % 3600) / 60);
$duration_txt = '';
if ($hours > 0) $duration_txt .= $hours . ' hr ' . ($minutes > 0 ? $minutes . ' min' : '');
else $duration_txt = $minutes . ' min';

$geometry = $route['geometry']['coordinates'] ?? [];
$routeCoords = array_map(function($c) { return [$c[1], $c[0]]; }, $geometry);

echo json_encode([
    'success'      => true,
    'distance_km'  => $distance_km,
    'distance_txt' => $distance_km . ' km',
    'duration_txt' => trim($duration_txt),
    'duration_s'   => $duration_s,
    'origin_name'  => $originGeo['name'],
    'dest_name'    => $destGeo['name'],
    'origin_lat'   => $originGeo['lat'],
    'origin_lng'   => $originGeo['lng'],
    'dest_lat'     => $destGeo['lat'],
    'dest_lng'     => $destGeo['lng'],
    'route_coords' => $routeCoords,
]);

$conn->close();
?>