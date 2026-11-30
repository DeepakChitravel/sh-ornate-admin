<?php
// C:\xampp\htdocs\sh-ornate-admin\includes\auth.php
if (session_status() === PHP_SESSION_NONE) {
    session_name('SH_ORNATE_ADMIN_SESS'); // Isolated session cookie separate from customer website
    session_start();
}

if (empty($_SESSION['admin_id'])) {
    header('Location: login.php');
    exit;
}

$adminId   = (int)$_SESSION['admin_id'];
$adminName = $_SESSION['admin_name'];
$adminRole = $_SESSION['admin_role'];