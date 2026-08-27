<?php
// driver/check_session.php
require_once 'config.php';

if (!empty($_SESSION['driver_id'])) {
    echo json_encode([
        'logged_in' => true,
        'driver' => [
            'id'        => $_SESSION['driver_id'],
            'full_name' => $_SESSION['driver_name'],
            'email'     => $_SESSION['driver_email']
        ]
    ]);
} else {
    echo json_encode(['logged_in' => false]);
}
?>
