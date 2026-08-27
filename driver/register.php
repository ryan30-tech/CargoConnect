<?php
// ─────────────────────────────────────────────
//  CargoConnect Driver – register.php
//  Handles new driver signup
// ─────────────────────────────────────────────

require_once 'config.php';
require_once __DIR__ . '/../notifications.php';
require_once __DIR__ . '/../otp.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit();
}

$data           = json_decode(file_get_contents('php://input'), true);
$full_name      = trim($data['full_name']      ?? '');
$email          = trim($data['email']          ?? '');
$phone          = trim($data['phone']          ?? '');
$id_number      = trim($data['id_number']      ?? '');
$license_number = trim($data['license_number'] ?? '');
$vehicle_type   = trim($data['vehicle_type']   ?? '');
$vehicle_plate  = trim($data['vehicle_plate']  ?? '');
$services       = $data['services']            ?? []; // array of cargo types
$password       = $data['password']            ?? '';

// ── Validation ───────────────────────────────
if (empty($full_name) || empty($email) || empty($phone) || empty($id_number) ||
    empty($license_number) || empty($vehicle_type) || empty($vehicle_plate) || empty($password)) {
    echo json_encode(['success' => false, 'message' => 'All required fields must be filled']);
    exit();
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'message' => 'Invalid email address']);
    exit();
}

if (strlen($password) < 6) {
    echo json_encode(['success' => false, 'message' => 'Password must be at least 6 characters']);
    exit();
}

if (empty($services)) {
    echo json_encode(['success' => false, 'message' => 'Please select at least one service']);
    exit();
}

// ── Check email separately (may be a re-attempt of an unverified signup) ──
$stmt = $conn->prepare("SELECT id, email_verified FROM drivers WHERE email = ?");
$stmt->bind_param("s", $email);
$stmt->execute();
$existing = $stmt->get_result()->fetch_assoc();
$stmt->close();

if ($existing && (int)$existing['email_verified'] === 1) {
    echo json_encode(['success' => false, 'message' => 'An account with this email already exists']);
    exit();
}

$existing_id = $existing ? (int)$existing['id'] : 0;

// ── Check other unique fields, excluding this driver's own pending row ──
$checks = [
    ['id_number',      $id_number,      'This ID number is already registered'],
    ['license_number', $license_number, 'This license number is already registered'],
];

foreach ($checks as [$field, $value, $msg]) {
    $stmt = $conn->prepare("SELECT id FROM drivers WHERE $field = ? AND id != ?");
    $stmt->bind_param("si", $value, $existing_id);
    $stmt->execute();
    $stmt->store_result();
    if ($stmt->num_rows > 0) {
        echo json_encode(['success' => false, 'message' => $msg]);
        $stmt->close();
        exit();
    }
    $stmt->close();
}

// ── Insert (or, if a prior signup was never verified, update) driver ────
$password_hash = password_hash($password, PASSWORD_BCRYPT);

if ($existing) {
    $driver_id = $existing_id;
    $stmt = $conn->prepare(
        "UPDATE drivers SET full_name = ?, phone = ?, id_number = ?, license_number = ?, vehicle_type = ?, vehicle_plate = ?, password_hash = ?
         WHERE id = ?"
    );
    $stmt->bind_param("sssssssi",
        $full_name, $phone, $id_number, $license_number,
        $vehicle_type, $vehicle_plate, $password_hash, $driver_id
    );
    $saved = $stmt->execute();
    $stmt->close();

    // Replace previously selected services with the freshly submitted list.
    $stmt = $conn->prepare("DELETE FROM driver_services WHERE driver_id = ?");
    $stmt->bind_param("i", $driver_id);
    $stmt->execute();
    $stmt->close();
} else {
    $stmt = $conn->prepare(
        "INSERT INTO drivers (full_name, email, phone, id_number, license_number, vehicle_type, vehicle_plate, password_hash, email_verified)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)"
    );
    $stmt->bind_param("ssssssss",
        $full_name, $email, $phone, $id_number,
        $license_number, $vehicle_type, $vehicle_plate, $password_hash
    );
    $saved = $stmt->execute();
    $driver_id = $conn->insert_id;
    $stmt->close();
}

if (!$saved) {
    echo json_encode(['success' => false, 'message' => 'Registration failed. Please try again.']);
    exit();
}

// ── Insert services ──────────────────────────
$stmt = $conn->prepare("INSERT INTO driver_services (driver_id, cargo_type) VALUES (?, ?)");
foreach ($services as $cargo_type) {
    $cargo_type = trim($cargo_type);
    if (!empty($cargo_type)) {
        $stmt->bind_param("is", $driver_id, $cargo_type);
        $stmt->execute();
    }
}
$stmt->close();

// ── Send OTP instead of starting the session ─────────────────────────────
$otpResult = cc_otp_request($conn, 'driver', $email, 'register', $full_name);

if (!$otpResult['success']) {
    echo json_encode(['success' => false, 'message' => $otpResult['message']]);
    exit();
}

echo json_encode([
    'success'   => true,
    'message'   => 'Verification code sent to your email',
    'next_step' => 'verify_otp',
    'email'     => $email,
]);

$conn->close();
?>
