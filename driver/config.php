<?php
// ─────────────────────────────────────────────
//  CargoConnect Driver – config.php
//  Shared DB connection for driver pages
// ─────────────────────────────────────────────

require_once '../config.php'; // reuse main DB connection

// ── Driver session guard ─────────────────────
function requireDriverLogin() {
    if (empty($_SESSION['driver_id'])) {
        header('Location: auth.html');
        exit();
    }
}

// ── Get logged-in driver data ────────────────
// id_number and license_number added — they were missing
// which caused those fields to appear blank in the profile panel.
function getDriver($conn) {
    $id   = $_SESSION['driver_id'];
    $stmt = $conn->prepare(
        "SELECT id, full_name, email, phone,
                id_number, license_number,
                vehicle_type, vehicle_plate,
                status, avg_rating, total_trips
         FROM drivers WHERE id = ?"
    );
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $driver = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $driver;
}