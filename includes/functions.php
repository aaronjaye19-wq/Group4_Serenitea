<?php
// Start the PHP session once so $_SESSION (cart, login state, tokens) is available on every page.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Builds a URL relative to the app root, so links work whether the site sits in
 * the web root or in a sub-folder (e.g. /milktea/).
 * It compares the document root with this project's folder to find the base path.
 *
 * @param string $path Path inside the project, e.g. "assets/css/style.css"
 * @return string Absolute-path URL such as "/milktea/assets/css/style.css"
 */
function app_url($path = '') {
    $document_root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    $app_root = realpath(__DIR__ . '/..');
    $base_url = '';

    if ($document_root && $app_root) {
        $document_root = str_replace('\\', '/', rtrim($document_root, '\\/'));
        $app_root = str_replace('\\', '/', $app_root);
        if (stripos($app_root, $document_root) === 0) {
            $base_url = substr($app_root, strlen($document_root));
        }
    }

    return rtrim($base_url, '/') . '/' . ltrim($path, '/');
}

/**
 * Returns the cart stored in the session (empty array if nothing was added yet).
 *
 * @return array Cart items keyed by a unique md5 key
 */
function get_cart() {
    return $_SESSION['cart'] ?? [];
}

/**
 * Counts the total number of drinks in the cart (sum of all item quantities).
 * Used for the cart badge in the header.
 *
 * @return int
 */
function cart_count() {
    $total = 0;
    foreach (get_cart() as $item) {
        $total += $item['quantity'];
    }
    return $total;
}

/**
 * Calculates the grand total price of everything in the cart (sum of subtotals).
 *
 * @return float
 */
function cart_total() {
    $total = 0.0;
    foreach (get_cart() as $item) {
        $total += $item['subtotal'];
    }
    return $total;
}

/**
 * Adds a drink to the cart with its chosen options.
 * The price is the product price plus a size surcharge (Large +15, Extra Large +25).
 * The cart key is an md5 of product + size + sugar + ice, so the same drink with the
 * same options is merged into one line (quantity increases) instead of duplicated.
 *
 * @param array  $product Product row from the database
 * @param string $size    Regular | Large | Extra Large
 * @param string $sugar   Sugar level, e.g. "50%"
 * @param string $ice     Ice level, e.g. "Less Ice"
 * @param int    $qty     Quantity to add (default 1)
 */
function add_to_cart($product, $size, $sugar, $ice, $qty = 1) {
    $size_prices = ['Regular' => 0, 'Large' => 15, 'Extra Large' => 25];
    $size_add    = $size_prices[$size] ?? 0;
    $unit_price  = $product['price'] + $size_add;
    $key         = md5($product['id'] . $size . $sugar . $ice);

    if (!isset($_SESSION['cart'])) {
        $_SESSION['cart'] = [];
    }

    if (isset($_SESSION['cart'][$key])) {
        $_SESSION['cart'][$key]['quantity'] += $qty;
        $_SESSION['cart'][$key]['subtotal']  = $_SESSION['cart'][$key]['quantity'] * $unit_price;
    } else {
        $_SESSION['cart'][$key] = [
            'product_id'   => $product['id'],
            'product_name' => $product['name'],
            'image_url'    => $product['image_url'],
            'size'         => $size,
            'sugar_level'  => $sugar,
            'ice_level'    => $ice,
            'quantity'     => $qty,
            'unit_price'   => $unit_price,
            'subtotal'     => $unit_price * $qty,
        ];
    }
}

/**
 * Removes one line from the cart using its cart key (does nothing if the key does not exist).
 *
 * @param string $key Cart key
 */
function remove_from_cart($key) {
    if (isset($_SESSION['cart'][$key])) {
        unset($_SESSION['cart'][$key]);
    }
}

/**
 * Changes the quantity of a cart line and recalculates its subtotal.
 * A quantity of 0 or less removes the line from the cart.
 *
 * @param string $key Cart key
 * @param int    $qty New quantity
 */
function update_cart_qty($key, $qty) {
    if (isset($_SESSION['cart'][$key])) {
        if ($qty <= 0) {
            remove_from_cart($key);
        } else {
            $_SESSION['cart'][$key]['quantity'] = $qty;
            $_SESSION['cart'][$key]['subtotal']  = $_SESSION['cart'][$key]['unit_price'] * $qty;
        }
    }
}

/**
 * Empties the whole cart (used after an order is placed).
 */
function clear_cart() {
    $_SESSION['cart'] = [];
}

/**
 * Formats a number as Philippine peso text, e.g. 120 becomes "&#8369;120.00".
 * Returns an HTML entity for the peso sign, so print it without escaping.
 *
 * @param float|int $amount
 * @return string
 */
function format_price($amount) {
    return '&#8369;' . number_format($amount, 2);
}

/**
 * Checks whether an admin is currently signed in (admin_id exists in the session).
 *
 * @return bool
 */
function is_admin_logged_in() {
    return isset($_SESSION['admin_id']);
}

/**
 * Guard for admin pages: if no admin is signed in, redirects to the admin login page and stops.
 */
function require_admin() {
    if (!is_admin_logged_in()) {
        header('Location: ' . app_url('admin/login.php'));
        exit;
    }
}

/**
 * Escapes a value for safe output in HTML (prevents XSS) after trimming whitespace.
 *
 * @param string $str Raw text
 * @return string HTML-safe text
 */
function sanitize($str) {
    return htmlspecialchars(trim($str), ENT_QUOTES, 'UTF-8');
}

/**
 * Redirects the browser to a page inside the app and stops the script.
 *
 * @param string $url Path relative to the app root, e.g. "index.php"
 */
function redirect($url) {
    header('Location: ' . app_url($url));
    exit;
}

/**
 * Checks whether a customer is currently signed in (user_id exists in the session).
 *
 * @return bool
 */
function is_user_logged_in() {
    return isset($_SESSION['user_id']);
}

/**
 * Creates (or reuses) a random CSRF token for a named form and stores it in the session.
 * The token is placed in a hidden input to prove the form was submitted from our own site.
 *
 * @param string $form Form name, e.g. "login"
 * @return string 64-character hex token
 */
function create_form_token($form) {
    if (empty($_SESSION['form_tokens'][$form])) {
        $_SESSION['form_tokens'][$form] = bin2hex(random_bytes(32));
    }
    return $_SESSION['form_tokens'][$form];
}

/**
 * Checks a submitted CSRF token against the one stored in the session.
 * The token is single-use: it is deleted whether or not it matches.
 *
 * @param string $form  Form name used when the token was created
 * @param mixed  $token Token received from the form
 * @return bool True when valid
 */
function verify_form_token($form, $token) {
    $stored = $_SESSION['form_tokens'][$form] ?? '';
    // Single-use: remove it whether or not it matches
    unset($_SESSION['form_tokens'][$form]);

    return $stored !== '' && is_string($token) && hash_equals($stored, $token);
}