<?php
// ─────────────────────────────────────────────
//  CargoConnect – logout.php
//  Clears session and redirects to auth page
// ─────────────────────────────────────────────

require_once 'config.php';

// Destroy session
$_SESSION = [];
session_destroy();

// Redirect to auth page
header('Location: auth.html');
exit();
?>