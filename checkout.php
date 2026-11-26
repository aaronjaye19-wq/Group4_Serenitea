<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
$page_title = 'Checkout';
$extra_css = '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css">';
$body_class = 'no-scroll-page';

// Only signed-in customers can check out; others are sent to login and returned here afterwards.
if (!is_user_logged_in()) {
    redirect('login.php?next=' . rawurlencode('checkout.php'));
}

// An empty cart cannot be checked out, so go back to the cart page.
$cart = get_cart();
if (empty($cart)) { redirect('/cart.php'); }

// $errors collects validation messages shown above the form.
$errors = [];
$order_id = null;
$order_reference = null;

// Form submitted: read and trim the customer details and payment choice.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name    = trim($_POST['name'] ?? '');
    $email   = trim($_POST['email'] ?? '');
    $phone   = trim($_POST['phone'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $payment = trim($_POST['payment'] ?? '');

    $allowed_payments = ['Cash on Delivery', 'GCash', 'Maya'];

    if (empty($name))    $errors[] = 'Full name is required.';
    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'A valid email is required.';
    // Philippine mobile number: 09XXXXXXXXX (11 digits) or +639XXXXXXXXX / 639XXXXXXXXX.
    $phone_clean = preg_replace('/[\s\-()]/', '', $phone);
    if (empty($phone)) {
        $errors[] = 'Phone number is required.';
    } elseif (!preg_match('/^(09\d{9}|\+?639\d{9})$/', $phone_clean)) {
        $errors[] = 'Enter a valid Philippine mobile number (09XXXXXXXXX or +639XXXXXXXXX).';
    } else {
        // Store every number in the same 11-digit local format (09XXXXXXXXX).
        $phone = '0' . substr(preg_replace('/^\+?63/', '', $phone_clean), -10);
    }
    if (empty($address)) $errors[] = 'Delivery address is required.';
    if (!in_array($payment, $allowed_payments)) $errors[] = 'Please select a payment method.';

    // All inputs are valid: create the order.
    // A unique order reference (e.g. ST-AB12CD34EF) is generated for the customer.
    if (empty($errors)) {
        $total = cart_total();
        $order_reference = 'ST-' . strtoupper(bin2hex(random_bytes(5)));

        // Use a transaction so the order and all its items are saved together or not at all.
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO orders (order_reference, customer_name, customer_email, customer_phone, delivery_address, payment_method, total_amount, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending')"
            );
            $stmt->execute([$order_reference, $name, $email, $phone, $address, $payment, $total]);
            $order_id = $pdo->lastInsertId();

            // Save each cart line as a row in order_items.
            $item_stmt = $pdo->prepare(
                "INSERT INTO order_items (order_id, product_id, product_name, size, sugar_level, ice_level, quantity, unit_price, subtotal)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            foreach ($cart as $item) {
                $item_stmt->execute([
                    $order_id,
                    $item['product_id'],
                    $item['product_name'],
                    $item['size'],
                    $item['sugar_level'],
                    $item['ice_level'],
                    $item['quantity'],
                    $item['unit_price'],
                    $item['subtotal'],
                ]);
            }

            // Order saved. Remember which products were just ordered (for the "order again?" prompt),
            // empty the cart, and show the confirmation page.
            $pdo->commit();
            $_SESSION['recent_order_products'] = array_values(array_unique(array_merge(
                $_SESSION['recent_order_products'] ?? [],
                array_map(static fn($item) => (int)$item['product_id'], $cart)
            )));
            clear_cart();
            redirect('/order-confirmation.php?order_id=' . $order_id);
        } catch (Exception $e) {
            // Something failed: undo everything and show a friendly error.
            $pdo->rollBack();
            $errors[] = 'Something went wrong. Please try again.';
        }
    }
}

// Payment options displayed as radio buttons.
$payment_methods = [
    ['value' => 'Cash on Delivery', 'icon' => '&#128176;', 'label' => 'Cash on Delivery'],
    ['value' => 'GCash',            'icon' => '&#128241;', 'label' => 'GCash'],
    ['value' => 'Maya',             'icon' => '&#128179;', 'label' => 'Maya'],
];

$total = cart_total();
?>
<?php include __DIR__ . '/includes/header.php'; ?>

<section class="checkout-heading">
    <div class="container checkout-heading-inner">
        <div><p class="checkout-kicker">SERENITEA · SECURE CHECKOUT</p><h1>Almost yours.</h1><p>Review your order and delivery details below.</p></div>
        <a class="checkout-back" href="<?= app_url('cart.php') ?>">← Back to cart</a>
    </div>
</section>

<div class="container">
    <div class="checkout-layout">

        <!-- Left: Form -->
        <div>
            <?php if (!empty($errors)): ?>
                <div class="alert alert-error">
                    <?php foreach ($errors as $e): ?>
                        <div><?= sanitize($e) ?></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <form method="POST" class="checkout-form">
                <section class="checkout-card">
                    <p class="checkout-step">01 · YOUR DETAILS</p><h3>Contact information</h3>
                    <div class="form-group"><label class="form-label" for="checkout-name">Full name</label><input id="checkout-name" type="text" name="name" class="form-control" value="<?= sanitize($_POST['name'] ?? '') ?>" autocomplete="name" placeholder="Juan dela Cruz" required></div>
                    <div class="form-row">
                        <div class="form-group"><label class="form-label" for="checkout-email">Email address</label><input id="checkout-email" type="email" name="email" class="form-control" value="<?= sanitize($_POST['email'] ?? '') ?>" autocomplete="email" placeholder="you@email.com" required></div>
                        <div class="form-group"><label class="form-label" for="checkout-phone">Phone number</label><input id="checkout-phone" type="tel" inputmode="tel" name="phone" class="form-control" value="<?= sanitize($_POST['phone'] ?? '') ?>" autocomplete="tel" placeholder="09XXXXXXXXX or +639XXXXXXXXX" maxlength="13" pattern="(09[0-9]{9}|\+?639[0-9]{9})" title="Philippine mobile number: 09XXXXXXXXX (11 digits) or +639XXXXXXXXX" required></div>
                    </div>
                </section>
                <section class="checkout-card">
                    <p class="checkout-step">02 · DELIVERY</p><h3>Where should we bring it?</h3>
                    <div class="form-group"><div class="address-label-row"><label class="form-label" for="checkout-address">Delivery address</label><button type="button" class="map-open-btn" id="open-map-btn"><span aria-hidden="true">&#128205;</span> Pin on map</button></div><textarea id="checkout-address" name="address" class="form-control" autocomplete="street-address" placeholder="Street, Barangay, City, Province" required><?= sanitize($_POST['address'] ?? '') ?></textarea></div>
                </section>
                <section class="checkout-card checkout-payment-card">
                    <p class="checkout-step">03 · PAYMENT</p><h3>Choose a payment method</h3>
                    <div class="payment-options"><?php foreach ($payment_methods as $pm): ?><label class="payment-option"><input type="radio" name="payment" value="<?= sanitize($pm['value']) ?>" <?= ($_POST['payment'] ?? '') === $pm['value'] ? 'checked' : '' ?> required><span class="payment-option-icon"><?= $pm['icon'] ?></span><span class="payment-option-label"><?= sanitize($pm['label']) ?></span></label><?php endforeach; ?></div>
                </section>
                <button type="submit" class="btn btn-primary btn-lg btn-block checkout-submit">Place order <span aria-hidden="true">→</span></button>
                <p class="checkout-secure">Your order details are submitted securely and used only to fulfill your order.</p>
            </form>
        </div>

        <!-- Right: Summary -->
        <div>
            <div class="order-summary checkout-summary">
                <p class="checkout-step">YOUR ORDER</p><h3>Order summary</h3>
                <div class="summary-items">
                <?php foreach ($cart as $item): ?>
                <div class="summary-row">
                    <span><?= sanitize($item['product_name']) ?><br>
                        <small style="font-size:11px;color:var(--text-muted);"><?= sanitize($item['size']) ?> &bull; <?= sanitize($item['sugar_level']) ?> &bull; <?= sanitize($item['ice_level']) ?></small>
                        &times; <?= (int)$item['quantity'] ?>
                    </span>
                    <span><?= format_price($item['subtotal']) ?></span>
                </div>
                <?php endforeach; ?>
                </div>
                <div class="summary-row">
                    <span>Delivery Fee</span>
                    <span>FREE</span>
                </div>
                <div class="summary-row total">
                    <span>Total</span>
                    <span><?= format_price($total) ?></span>
                </div>
            </div>
        </div>

    </div>
</div>

<!-- Map picker modal (Leaflet + OpenStreetMap, free and open source) -->
<div class="map-modal" id="map-modal" hidden>
    <div class="map-modal-backdrop" data-map-close></div>
    <div class="map-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="map-modal-title">
        <div class="map-modal-head">
            <h3 id="map-modal-title">Pin your delivery location</h3>
            <button type="button" class="map-modal-x" data-map-close aria-label="Close map">&times;</button>
        </div>
        <div class="map-search">
            <input type="text" id="map-search-input" class="form-control" placeholder="Search a place or street (Philippines)" autocomplete="off">
            <button type="button" class="btn btn-secondary" id="map-search-btn">Search</button>
            <button type="button" class="btn btn-secondary" id="map-locate-btn" title="Use my current location">&#127919; My location</button>
        </div>
        <div id="map-canvas" class="map-canvas"></div>
        <p class="map-hint">Tap the map or drag the pin to set your exact location.</p>
        <div class="map-selected" id="map-selected" aria-live="polite">No location selected yet.</div>
        <div class="map-modal-actions">
            <button type="button" class="btn btn-secondary" data-map-close>Cancel</button>
            <button type="button" class="btn btn-primary" id="map-confirm-btn" disabled>Use this address</button>
        </div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>
<script src="<?= app_url('assets/js/checkout-map.js') ?>"></script>

<?php include __DIR__ . '/includes/footer.php'; ?>
