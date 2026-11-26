<?php
require_once __DIR__ . '/includes/functions.php';
// Logging out must be a POST request with a valid CSRF token; anything else is rejected.
if (
    $_SERVER['REQUEST_METHOD'] !== 'POST' ||
    !verify_form_token('logout', $_POST['form_token'] ?? '')
) {
    http_response_code(400);
    exit('Invalid request.');
}
// Remove the login data from the session, get a new session id, and go to the home page.
unset($_SESSION['user_id'], $_SESSION['user_name']);
session_regenerate_id(true);
redirect('index.php');
