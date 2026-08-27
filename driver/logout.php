<?php
// driver/logout.php
require_once 'config.php';
unset($_SESSION['driver_id'], $_SESSION['driver_name'], $_SESSION['driver_email']);
session_destroy();
header('Location: auth.html');
exit();
?>