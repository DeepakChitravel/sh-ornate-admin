<?php
// C:\xampp\htdocs\sh-ornate-admin\config\database.php

$host = '127.0.0.1';
$db   = 'sh_ornate_db';
$user = 'root';
$pass = ''; // Default XAMPP MySQL password is empty
$charset = 'utf8mb4';

// Shared Upload Paths across separate htdocs folders
define('WEBSITE_URL', 'http://localhost/sh-ornate-website');
define('ADMIN_URL',   'http://localhost/sh-ornate-admin');
define('SHARED_UPLOAD_DIR', __DIR__ . '/../../sh-ornate-website/uploads/');

$dsn = "mysql:host=$host;dbname=$db;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
} catch (\PDOException $e) {
    error_log($e->getMessage());
    die("Database connection failed. Ensure MySQL is running in XAMPP.");
}

function notifyAdmins(PDO $pdo, string $title, string $message): void {
    $admins = $pdo->query("SELECT id FROM admins WHERE receive_alerts = 1 LIMIT 2")->fetchAll();
    $stmt = $pdo->prepare("INSERT INTO admin_notifications (admin_id, title, message) VALUES (?, ?, ?)");
    foreach ($admins as $admin) {
        $stmt->execute([$admin['id'], $title, $message]);
    }
}

function logAdminAction(PDO $pdo, int $adminId, string $action, string $details): void {
    $stmt = $pdo->prepare("INSERT INTO audit_logs (admin_id, action, details, ip_address) VALUES (?, ?, ?, ?)");
    $stmt->execute([$adminId, $action, $details, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);
}