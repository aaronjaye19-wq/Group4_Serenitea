<?php
/**
 * Optional command-line worker: run it every minute (Windows Task Scheduler or cron) so the
 * "Order Received" emails still go out when no admin page is open.
 *   php C:\xampp\htdocs\Group4_Serenitea_Finals\cron\process-deliveries.php
 * Set "base_url" in includes/mail-config.php first (the command line cannot detect it).
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';
echo 'Completed orders: ' . process_due_deliveries($pdo) . PHP_EOL;
