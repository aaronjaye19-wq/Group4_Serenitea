<?php
// Page opened from the "Order Received" button in the customer's email.
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/notifications.php';
$page_title = 'Order Received';
ensure_delivery_columns($pdo);

$ref   = trim((string)($_GET['ref'] ?? ''));
$token = (string)($_GET['token'] ?? '');
$order = null;

if ($ref !== '' && $token !== '') {
    $stmt = $pdo->prepare('SELECT * FROM orders WHERE order_reference = ?');
    $stmt->execute([$ref]);
    $row = $stmt->fetch();
    if ($row && !empty($row['received_token']) && hash_equals($row['received_token'], $token)) {
        $order = $row;
        // Remember when the customer confirmed (first click only).
        if (empty($row['received_at'])) {
            $pdo->prepare('UPDATE orders SET received_at = NOW() WHERE id = ?')->execute([$row['id']]);
        }
    }
}
?>
<?php include __DIR__ . '/includes/header.php'; ?>

<div class="container">
    <div class="confirmation-page">
        <?php if ($order): ?>
            <div class="confirmation-icon">&#10003;</div>
            <h1>Thank you!</h1>
            <p class="subtitle">Hi <?= sanitize($order['customer_name']) ?>, we've recorded that you received your order. Enjoy your drink!</p>
            <div class="order-reference-card">
                <span>ORDER REFERENCE</span>
                <strong><?= sanitize($order['order_reference']) ?></strong>
            </div>
            <a href="<?= app_url('index.php') ?>" class="btn btn-primary">Order Again</a>
        <?php else: ?>
            <h1>Link not valid</h1>
            <p class="subtitle">This confirmation link is invalid or has expired.</p>
            <a href="<?= app_url('index.php') ?>" class="btn btn-primary">Back to menu</a>
        <?php endif; ?>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
