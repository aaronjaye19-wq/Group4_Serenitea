<?php
/**
 * Customer email notifications (Gmail/SMTP) for order status changes.
 * Requires includes/mailer.php (send_mail) and the Gmail settings in includes/mail-config.php.
 */
require_once __DIR__ . '/mailer.php';

/**
 * Appends a line to logs/notifications.log (folder is created if missing).
 *
 * @param string $line
 */
function notify_log(string $line): void {
    $dir = __DIR__ . '/../logs';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    @file_put_contents($dir . '/notifications.log', '[' . date('Y-m-d H:i:s') . '] ' . $line . PHP_EOL, FILE_APPEND | LOCK_EX);
}

/**
 * Emails the customer (through Gmail) that their order is out for delivery.
 *
 * @param array       $order Row from the orders table
 * @param string|null $error Receives a reason when sending fails (by reference)
 * @return bool True when the email was sent
 */
function notify_out_for_delivery(array $order, ?string &$error = null): bool {
    $ref   = $order['order_reference'] ?: ('ST-' . str_pad((string) $order['id'], 8, '0', STR_PAD_LEFT));
    $name  = trim((string) $order['customer_name']) ?: 'Customer';
    $total = number_format((float) $order['total_amount'], 2);
    $shop  = (string) (mail_config()['from_name'] ?? 'Serenitea');

    $email = trim((string) $order['customer_email']);
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Customer has no valid email address.';
        notify_log("Order $ref out-for-delivery | email FAILED: $error");
        return false;
    }

    $subject = "Your order $ref is out for delivery";
    $text = "Hi $name,\n\nYour order is out for delivery!\n\n"
          . "Order reference: $ref\nTotal: PHP $total\nPayment: {$order['payment_method']}\n"
          . "Delivering to: {$order['delivery_address']}\n\n"
          . "Please keep your phone nearby so our rider can reach you.\n\nThank you for ordering from $shop!";

    $e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $html = '<div style="font-family:Arial,sans-serif;max-width:480px;margin:auto;padding:24px;border:1px solid #eee;border-radius:12px;">'
          . '<h2 style="color:#6B4EFF;margin-top:0;">Your order is out for delivery</h2>'
          . '<p>Hi ' . $e($name) . ',</p>'
          . '<p>Great news! Your order is on its way.</p>'
          . '<table style="width:100%;font-size:14px;border-collapse:collapse;">'
          . '<tr><td style="padding:6px 0;color:#888;">Order reference</td><td style="text-align:right;"><b>' . $e($ref) . '</b></td></tr>'
          . '<tr><td style="padding:6px 0;color:#888;">Total</td><td style="text-align:right;">&#8369;' . $e($total) . '</td></tr>'
          . '<tr><td style="padding:6px 0;color:#888;">Payment</td><td style="text-align:right;">' . $e($order['payment_method']) . '</td></tr>'
          . '<tr><td style="padding:6px 0;color:#888;">Delivering to</td><td style="text-align:right;">' . $e($order['delivery_address']) . '</td></tr>'
          . '</table>'
          . '<p style="margin-top:16px;">Please keep your phone nearby so our rider can reach you.</p>'
          . '<p style="color:#888;font-size:13px;">Thank you for ordering from ' . $e($shop) . '!</p></div>';

    $err = null;
    $ok = send_mail($email, $subject, $text, $html, $err);
    $error = (string) $err;
    notify_log("Order $ref out-for-delivery | email " . ($ok ? "sent to $email" : "FAILED: $error"));
    return $ok;
}


/**
 * Seconds between "Out for Delivery" and the automatic "Order Received" email.
 *
 * @return int
 */
function delivery_delay_seconds(): int {
    return max(5, (int) (mail_config()['received_email_delay'] ?? 60));
}

/**
 * Adds the delivery-tracking columns to the orders table if they are missing
 * (so existing databases upgrade themselves; no manual SQL needed).
 *
 * @param PDO $pdo
 */
function ensure_delivery_columns(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $have = $pdo->query('SHOW COLUMNS FROM `orders`')->fetchAll(PDO::FETCH_COLUMN);
        $cols = [
            'out_for_delivery_at'    => 'DATETIME NULL',
            'received_email_sent_at' => 'DATETIME NULL',
            'received_token'         => 'VARCHAR(64) NULL',
            'received_at'            => 'DATETIME NULL',
        ];
        foreach ($cols as $name => $def) {
            if (!in_array($name, $have, true)) $pdo->exec("ALTER TABLE `orders` ADD `$name` $def");
        }
    } catch (PDOException $e) {
        notify_log('Could not add delivery columns: ' . $e->getMessage());
    }
}

/**
 * Public base URL of the site for links inside emails (no trailing slash).
 * Uses "base_url" from mail-config.php, otherwise detects it from the current request.
 *
 * @return string Empty string when it cannot be determined (e.g. command line without base_url)
 */
function site_base_url(): string {
    $b = trim((string) (mail_config()['base_url'] ?? ''));
    if ($b !== '') return rtrim($b, '/');
    if (empty($_SERVER['HTTP_HOST']) || !function_exists('app_url')) return '';
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
    return ($https ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . rtrim(app_url(''), '/');
}

/**
 * Starts the delivery timer for an order: stores the start time and a fresh one-time token
 * used by the "Order Received" button.
 *
 * @param PDO $pdo
 * @param int $order_id
 * @return string The token
 */
function start_delivery_timer(PDO $pdo, int $order_id): string {
    ensure_delivery_columns($pdo);
    $token = bin2hex(random_bytes(24));
    $pdo->prepare('UPDATE orders SET out_for_delivery_at = NOW(), received_email_sent_at = NULL, received_at = NULL, received_token = ? WHERE id = ?')
        ->execute([$token, $order_id]);
    return $token;
}

/**
 * Stops a pending automatic "Order Received" email (used when the admin changes the status
 * away from "Out for Delivery" before the timer ran out).
 *
 * @param PDO $pdo
 * @param int $order_id
 */
function cancel_delivery_timer(PDO $pdo, int $order_id): void {
    ensure_delivery_columns($pdo);
    $pdo->prepare('UPDATE orders SET out_for_delivery_at = NULL WHERE id = ? AND received_email_sent_at IS NULL')->execute([$order_id]);
}

/**
 * Emails the customer an "Order Received" button (link to receive-order.php).
 *
 * @param array       $order Row from the orders table (must contain received_token)
 * @param string|null $error Receives a reason when sending fails (by reference)
 * @return bool True when the email was sent
 */
function notify_order_received(array $order, ?string &$error = null): bool {
    $ref  = $order['order_reference'] ?: ('ST-' . str_pad((string) $order['id'], 8, '0', STR_PAD_LEFT));
    $name = trim((string) $order['customer_name']) ?: 'Customer';
    $shop = (string) (mail_config()['from_name'] ?? 'Serenitea');

    $email = trim((string) $order['customer_email']);
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Customer has no valid email address.';
        return false;
    }
    $base = site_base_url();
    if ($base === '') {
        $error = 'Cannot build the button link. Set "base_url" in includes/mail-config.php.';
        return false;
    }
    $link = $base . '/receive-order.php?ref=' . rawurlencode($ref) . '&token=' . rawurlencode((string) $order['received_token']);

    $subject = "Order $ref delivered - please confirm you received it";
    $text = "Hi $name,\n\nYour order $ref should have arrived by now.\n"
          . "Please confirm that you received it by opening this link:\n$link\n\nThank you for ordering from $shop!";
    $e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $html = '<div style="font-family:Arial,sans-serif;max-width:480px;margin:auto;padding:24px;border:1px solid #eee;border-radius:12px;">'
          . '<h2 style="color:#6B3F29;margin-top:0;">Has your order arrived?</h2>'
          . '<p>Hi ' . $e($name) . ',</p>'
          . '<p>Your order <b>' . $e($ref) . '</b> should have reached you. Please let us know that you received it.</p>'
          . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:22px 0;"><tr><td style="background:#6B3F29;border-radius:100px;">'
          . '<a href="' . $e($link) . '" style="display:inline-block;padding:14px 32px;color:#ffffff;font-weight:bold;font-size:15px;text-decoration:none;">&#10003; Order Received</a>'
          . '</td></tr></table>'
          . '<p style="color:#888;font-size:12px;">If the button does not work, copy this link into your browser:<br>' . $e($link) . '</p>'
          . '<p style="color:#888;font-size:13px;">Thank you for ordering from ' . $e($shop) . '!</p></div>';

    $err = null;
    $ok = send_mail($email, $subject, $text, $html, $err);
    $error = (string) $err;
    notify_log("Order $ref order-received email " . ($ok ? "sent to $email" : "FAILED: $error"));
    return $ok;
}

/**
 * Finds orders that have been "Out for Delivery" longer than the delay, emails the customer the
 * "Order Received" button and then sets the order to Completed automatically.
 * Safe to call often: each order is claimed atomically, so the email is only sent once.
 *
 * @param PDO $pdo
 * @return int Number of orders completed
 */
function process_due_deliveries(PDO $pdo): int {
    ensure_delivery_columns($pdo);
    $delay = delivery_delay_seconds();
    try {
        $due = $pdo->query(
            "SELECT * FROM orders WHERE status = 'Out for Delivery' AND out_for_delivery_at IS NOT NULL
             AND received_email_sent_at IS NULL AND out_for_delivery_at <= (NOW() - INTERVAL $delay SECOND)"
        )->fetchAll();
    } catch (PDOException $e) {
        notify_log('Delivery check failed: ' . $e->getMessage());
        return 0;
    }

    $completed = 0;
    foreach ($due as $order) {
        // Claim the order so two requests cannot send the same email twice.
        $claim = $pdo->prepare("UPDATE orders SET received_email_sent_at = NOW() WHERE id = ? AND status = 'Out for Delivery' AND received_email_sent_at IS NULL");
        $claim->execute([$order['id']]);
        if ($claim->rowCount() !== 1) continue;

        if (empty($order['received_token'])) {
            $order['received_token'] = bin2hex(random_bytes(24));
            $pdo->prepare('UPDATE orders SET received_token = ? WHERE id = ?')->execute([$order['received_token'], $order['id']]);
        }

        $error = null;
        $sent = notify_order_received($order, $error);
        $no_email = !$sent && $error === 'Customer has no valid email address.';

        if ($sent || $no_email) {
            // Email sent (or impossible to send): finish the order automatically.
            $pdo->prepare("UPDATE orders SET status = 'Completed' WHERE id = ? AND status = 'Out for Delivery'")->execute([$order['id']]);
            $completed++;
        } else {
            // Sending failed: release the claim and try again after another delay.
            $pdo->prepare('UPDATE orders SET received_email_sent_at = NULL, out_for_delivery_at = NOW() WHERE id = ?')->execute([$order['id']]);
        }
    }
    return $completed;
}
