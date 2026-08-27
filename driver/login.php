<?php
// ─────────────────────────────────────────────
//  CargoConnect Driver – login.php
// ─────────────────────────────────────────────

require_once 'config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit();
}

$data     = json_decode(file_get_contents('php://input'), true);
$email    = trim($data['email']    ?? '');
$password = $data['password']      ?? '';

if (empty($email) || empty($password)) {
    echo json_encode(['success' => false, 'message' => 'Email and password are required']);
    exit();
}

$stmt = $conn->prepare(
    "SELECT id, full_name, email, phone, vehicle_type, status, password_hash, email_verified
     FROM drivers WHERE email = ?"
);
$stmt->bind_param("s", $email);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid email or password']);
    $stmt->close();
    exit();
}

$driver = $result->fetch_assoc();
$stmt->close();

if (!password_verify($password, $driver['password_hash'])) {
    echo json_encode(['success' => false, 'message' => 'Invalid email or password']);
    exit();
}

if ($driver['status'] === 'suspended') {
    echo json_encode(['success' => false, 'message' => 'Your account has been suspended. Contact support.']);
    exit();
}

// ── Require a verified email ─────────────────
if ((int)$driver['email_verified'] === 0) {
    echo json_encode([
        'success'    => false,
        'unverified' => true,
        'email'      => $driver['email'],
        'message'    => 'Please verify your email to continue.',
    ]);
    exit();
}

// ── Start session ────────────────────────────
$_SESSION['driver_id']     = $driver['id'];
$_SESSION['driver_name']   = $driver['full_name'];
$_SESSION['driver_email']  = $driver['email'];
$_SESSION['last_activity'] = time();

echo json_encode([
    'success' => true,
    'message' => 'Login successful',
    'driver'  => [
        'id'           => $driver['id'],
        'full_name'    => $driver['full_name'],
        'email'        => $driver['email'],
        'vehicle_type' => $driver['vehicle_type'],
        'status'       => $driver['status']
    ]
]);

$conn->close();
?>
