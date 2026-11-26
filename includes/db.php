<?php
// Database connection settings (XAMPP defaults). Change these if your MySQL setup is different.
$host = 'localhost';
$dbname = 'milktea_shop';
$username = 'root';
$password = '';

// Create the PDO connection used by every page as $pdo.
// Exceptions are turned on for errors and rows are returned as associative arrays.
// If the connection fails, show a generic 503 message (no technical details are leaked).
try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password,
    );
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    http_response_code(503);
    exit('Unable to connect. Please try again.');
}
