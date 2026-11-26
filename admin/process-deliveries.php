<?php
// Called by the admin pages every few seconds (JavaScript). Sends due "Order Received" emails,
// completes those orders and replies with how many were processed.
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';
require_admin();
header('Content-Type: application/json');
echo json_encode(['processed' => process_due_deliveries($pdo)]);
