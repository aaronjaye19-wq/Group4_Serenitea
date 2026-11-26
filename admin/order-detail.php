<?php
// Order id from the URL.
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$page_title = 'Order Details';
require_once __DIR__ . '/includes/admin-header.php';

if (!$id) { redirect('admin/orders.php'); }

// Load the order and its items (redirect to the list if not found).
$stmt = $pdo->prepare("SELECT * FROM orders WHERE id = ?");
$stmt->execute([$id]);
$order = $stmt->fetch();
if (!$order) { redirect('admin/orders.php'); }

$items_stmt = $pdo->prepare("SELECT * FROM order_items WHERE order_id = ?");
$items_stmt->execute([$id]);
$items = $items_stmt->fetchAll();

// $all_statuses lists the allowed statuses for the dropdown and for validation.
$message = '';
$message_type = 'success';
$all_statuses = ['Pending', 'Confirmed', 'Preparing', 'Out for Delivery', 'Completed', 'Cancelled'];

// A Completed order is locked: its status can no longer be changed.
require_once __DIR__ . '/../includes/notifications.php';
ensure_delivery_columns($pdo);
$is_locked = ($order['status'] === 'Completed');

// Handle status update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['status'])) {
    $new_status = $_POST['status'];
    if ($is_locked) {
        $message = 'This order is Completed, so its status is locked and cannot be changed.';
        $message_type = 'error';
    } elseif (in_array($new_status, $all_statuses)) {
        $previous_status = $order['status'];
        $pdo->prepare("UPDATE orders SET status = ? WHERE id = ?")->execute([$new_status, $id]);
        $order['status'] = $new_status;
        $message = 'Order status updated to ' . $new_status . '.';

        if ($new_status === 'Out for Delivery' && $previous_status !== 'Out for Delivery') {
            // Start the timer, then email the customer that the order is out for delivery.
            $order['received_token'] = start_delivery_timer($pdo, $id);
            $mail_error = null;
            if (notify_out_for_delivery($order, $mail_error)) {
                $message .= ' Email notification sent to the customer. They will get an "Order Received" email in ' . delivery_delay_seconds() . ' seconds and the order will then be set to Completed automatically.';
            } else {
                $message .= ' Email notification failed (' . $mail_error . ').';
                $message_type = 'error';
            }
        } elseif ($new_status !== 'Out for Delivery' && $previous_status === 'Out for Delivery') {
            cancel_delivery_timer($pdo, $id); // admin changed it before the timer ran out
        }
        $is_locked = ($new_status === 'Completed');
    }
}

// Seconds left before the automatic "Order Received" email (null when no timer is running).
$seconds_left = null;
if ($order['status'] === 'Out for Delivery') {
    $t = $pdo->prepare("SELECT GREATEST(0, ? - TIMESTAMPDIFF(SECOND, out_for_delivery_at, NOW())) FROM orders WHERE id = ? AND out_for_delivery_at IS NOT NULL AND received_email_sent_at IS NULL");
    $t->execute([delivery_delay_seconds(), $id]);
    $left = $t->fetchColumn();
    if ($left !== false && $left !== null) $seconds_left = (int)$left;
}

// Maps each status to a CSS class for its coloured badge.
$status_badge = [
    'Pending'          => 'badge-pending',
    'Confirmed'        => 'badge-confirmed',
    'Preparing'        => 'badge-preparing',
    'Out for Delivery' => 'badge-delivery',
    'Completed'        => 'badge-completed',
    'Cancelled'        => 'badge-cancelled',
];
?>

<div class="page-actions">
    <h2>Order <?= sanitize($order['order_reference'] ?: ('ST-' . str_pad((string)$order['id'], 8, '0', STR_PAD_LEFT))) ?></h2>
    <a href="<?= app_url('admin/orders.php') ?>" class="btn btn-secondary">Back to Orders</a>
</div>

<?php if ($message): ?>
    <div class="alert <?= $message_type === 'error' ? 'alert-error' : 'alert-success' ?>"><?= sanitize($message) ?></div>
<?php endif; ?>

<div class="order-detail-grid">
    <!-- Left: Items + Customer Info -->
    <div>
        <!-- Items -->
        <div class="info-card">
            <h4>Items Ordered</h4>
            <table class="admin-table" style="margin:-4px 0;">
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Customization</th>
                        <th>Qty</th>
                        <th>Unit Price</th>
                        <th>Subtotal</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $item): ?>
                    <tr>
                        <td style="font-weight:600;"><?= sanitize($item['product_name']) ?></td>
                        <td style="font-size:12px;color:#9898B5;">
                            <?= sanitize($item['size']) ?> &bull; <?= sanitize($item['sugar_level']) ?> Sugar &bull; <?= sanitize($item['ice_level']) ?>
                        </td>
                        <td><?= (int)$item['quantity'] ?></td>
                        <td>&#8369;<?= number_format($item['unit_price'], 2) ?></td>
                        <td style="font-weight:600;">&#8369;<?= number_format($item['subtotal'], 2) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <div style="padding:14px 0 0;text-align:right;font-weight:700;font-size:15px;color:#1E1E2D;border-top:1px solid #E8E8EF;margin-top:8px;">
                Total: &#8369;<?= number_format($order['total_amount'], 2) ?>
            </div>
        </div>

        <!-- Customer Info -->
        <div class="info-card">
            <h4>Customer Information</h4>
            <div class="info-row">
                <span class="label">Name</span>
                <span class="value"><?= sanitize($order['customer_name']) ?></span>
            </div>
            <div class="info-row">
                <span class="label">Email</span>
                <span class="value"><?= sanitize($order['customer_email']) ?></span>
            </div>
            <div class="info-row">
                <span class="label">Phone</span>
                <span class="value"><?= sanitize($order['customer_phone']) ?></span>
            </div>
            <div class="info-row">
                <span class="label">Delivery Address</span>
                <span class="value"><?= sanitize($order['delivery_address']) ?></span>
            </div>
        </div>
    </div>

    <!-- Right: Order Info + Status Update -->
    <div>
        <!-- Order Meta -->
        <div class="info-card">
            <h4>Order Information</h4>
            <div class="info-row">
                <span class="label">Order reference</span>
                <span class="value"><?= sanitize($order['order_reference'] ?: ('ST-' . str_pad((string)$order['id'], 8, '0', STR_PAD_LEFT))) ?></span>
            </div>
            <div class="info-row">
                <span class="label">Order #</span>
                <span class="value">#<?= str_pad($order['id'], 6, '0', STR_PAD_LEFT) ?></span>
            </div>
            <div class="info-row">
                <span class="label">Date Placed</span>
                <span class="value"><?= date('M j, Y g:i A', strtotime($order['created_at'])) ?></span>
            </div>
            <div class="info-row">
                <span class="label">Payment</span>
                <span class="value"><?= sanitize($order['payment_method']) ?></span>
            </div>
            <div class="info-row">
                <span class="label">Current Status</span>
                <span class="value"><span class="badge <?= $status_badge[$order['status']] ?? '' ?>"><?= sanitize($order['status']) ?></span></span>
            </div>
        </div>

        <!-- Update Status -->
        <div class="info-card">
            <h4>Update Order Status</h4>
            <?php if ($is_locked): ?>
                <div class="alert alert-success" style="margin-bottom:12px;">&#128274; This order is <strong>Completed</strong>. The status is locked.</div>
            <?php elseif ($seconds_left !== null): ?>
                <div class="alert alert-success" style="margin-bottom:12px;">The customer will get the &ldquo;Order Received&rdquo; email in <strong id="delivery-countdown"><?= $seconds_left ?></strong>s, then this order is set to Completed automatically.</div>
            <?php endif; ?>
            <form method="POST">
                <div class="form-group">
                    <label class="form-label" style="color:#1E1E2D;">New Status</label>
                    <select name="status" class="form-control status-select" style="width:100%;margin-bottom:12px;<?= $is_locked ? 'opacity:.6;cursor:not-allowed;' : '' ?>" <?= $is_locked ? 'disabled' : '' ?>>
                        <?php foreach ($all_statuses as $s): ?>
                            <option value="<?= $s ?>" <?= $order['status'] === $s ? 'selected' : '' ?>><?= $s ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn btn-primary btn-block" <?= $is_locked ? 'disabled style="opacity:.6;cursor:not-allowed;"' : '' ?>><?= $is_locked ? 'Locked' : 'Update Status' ?></button>
            </form>

        </div>
    </div>
</div>

<script>window.ORDER_POLL = { id: <?= (int)$id ?>, status: <?= json_encode($order['status']) ?> };</script>
<?php include __DIR__ . '/includes/admin-footer.php'; ?>
