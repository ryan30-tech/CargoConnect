<?php
// ─────────────────────────────────────────────
//  CargoConnect – login.php
//  Handles user login
//  Called via fetch() from auth.html
// ─────────────────────────────────────────────

require_once 'config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit();
}

// Read JSON body
$data     = json_decode(file_get_contents('php://input'), true);
$email    = trim($data['email']    ?? '');
$password = $data['password']      ?? '';

// ── Validation ───────────────────────────────
if (empty($email) || empty($password)) {
    echo json_encode(['success' => false, 'message' => 'Email and password are required']);
    exit();
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'message' => 'Invalid email address']);
    exit();
}

// ── Look up user by email ────────────────────
$stmt = $conn->prepare(
    "SELECT id, full_name, email, phone, company, password_hash, email_verified FROM users WHERE email = ?"
);
$stmt->bind_param("s", $email);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    // Don't reveal whether email exists or not
    echo json_encode(['success' => false, 'message' => 'Invalid email or password']);
    $stmt->close();
    exit();
}

$user = $result->fetch_assoc();
$stmt->close();

// ── Verify password ──────────────────────────
if (!password_verify($password, $user['password_hash'])) {
    echo json_encode(['success' => false, 'message' => 'Invalid email or password']);
    exit();
}

// ── Require a verified email ─────────────────
if ((int)$user['email_verified'] === 0) {
    echo json_encode([
        'success'    => false,
        'unverified' => true,
        'email'      => $user['email'],
        'message'    => 'Please verify your email to continue.',
    ]);
    exit();
}

// ── Start session ────────────────────────────
$_SESSION['user_id']       = $user['id'];
$_SESSION['full_name']     = $user['full_name'];
$_SESSION['email']         = $user['email'];
$_SESSION['phone']         = $user['phone'];
$_SESSION['last_activity'] = time();

echo json_encode([
    'success' => true,
    'message' => 'Login successful',
    'user'    => [
        'id'        => $user['id'],
        'full_name' => $user['full_name'],
        'email'     => $user['email'],
        'phone'     => $user['phone'],
        'company'   => $user['company']
    ]
]);

$conn->close();
?>
