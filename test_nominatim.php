<?php
// test_nominatim.php
// Temporary debug file — delete after testing!
header('Content-Type: text/plain');

echo "=== PHP Config Check ===\n";
echo "allow_url_fopen: " . (ini_get('allow_url_fopen') ? 'ON' : 'OFF — THIS IS THE PROBLEM') . "\n";
echo "OpenSSL loaded: " . (extension_loaded('openssl') ? 'YES' : 'NO — THIS IS THE PROBLEM') . "\n\n";

echo "=== Testing Nominatim directly ===\n";

$url = 'https://nominatim.openstreetmap.org/search?q=Nairobi&format=json&limit=3&countrycodes=ke';

$ctx = stream_context_create([
    'http' => [
        'header'  => "User-Agent: CargoConnect/1.0 (test@example.com)\r\n",
        'timeout' => 10,
    ]
]);

$response = @file_get_contents($url, false, $ctx);

if ($response === false) {
    echo "FAILED to reach Nominatim.\n";
    $error = error_get_last();
    echo "Error: " . ($error['message'] ?? 'Unknown error') . "\n";
} else {
    echo "SUCCESS! Response:\n";
    echo $response . "\n";
}

echo "\n=== Testing with cURL instead ===\n";
if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['User-Agent: CargoConnect/1.0 (test@example.com)']);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // for testing only
    $curlResponse = curl_exec($ch);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($curlResponse) {
        echo "cURL SUCCESS! Response:\n";
        echo $curlResponse . "\n";
    } else {
        echo "cURL FAILED: " . $curlError . "\n";
    }
} else {
    echo "cURL extension not available\n";
}
?>