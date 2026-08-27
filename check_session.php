<?php
// ─────────────────────────────────────────────
//  CargoConnect – check_session.php
//  Called by index.html on load to check
//  if a PHP session exists (user is logged in)
// ─────────────────────────────────────────────

require_once 'config.php';

if ($session_timed_out) {
    echo json_encode(['logged_in' => false, 'expired' => true]);
    exit();
}

if (!empty($_SESSION['user_id'])) {
    echo json_encode([
        'logged_in' => true,
        'user' => [
            'id'        => $_SESSION['user_id'],
            'full_name' => $_SESSION['full_name'],
            'email'     => $_SESSION['email'],
            'phone'     => $_SESSION['phone']
        ]
    ]);
} else {
    echo json_encode(['logged_in' => false, 'expired' => false]);
}
?>
