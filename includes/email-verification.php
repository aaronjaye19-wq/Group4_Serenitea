<?php
/** Email verification for new registrations (6-digit code). */
require_once __DIR__ . '/mailer.php';

// Settings: how long a code stays valid, how many wrong guesses are allowed,
// and how many seconds a user must wait before requesting a new code.
const VERIFY_TTL_MINUTES = 15;
const VERIFY_MAX_ATTEMPTS = 5;
const VERIFY_RESEND_SECONDS = 30;

/**
 * Creates the pending_registrations table if it does not exist yet.
 * Sign-ups wait in this table until the email code is confirmed.
 *
 * @param PDO $pdo
 */
function ensure_verification_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `pending_registrations` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `email` VARCHAR(254) NOT NULL UNIQUE,
        `full_name` VARCHAR(200) NOT NULL,
        `password_hash` VARCHAR(255) NOT NULL,
        `code_hash` CHAR(64) NOT NULL,
        `attempts` INT NOT NULL DEFAULT 0,
        `expires_at` DATETIME NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/**
 * Hashes a verification code together with the email (SHA-256) so the plain code is never stored.
 *
 * @param string $email
 * @param string $code 6-digit code
 * @return string 64-character hash
 */
function verification_code_hash(string $email, string $code): string {
    return hash('sha256', 'verify:' . strtolower($email) . ':' . $code);
}

/**
 * Generates a random 6-digit code (zero-padded, e.g. "004821") using a secure random generator.
 *
 * @return string
 */
function generate_verification_code(): string {
    return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

/** Emails the code. Returns [sent(bool), dev_code(?string)] — dev_code only on localhost when email fails. */
function send_verification_code(string $email, string $name, string $code): array {
    // Use the first name for the greeting; fall back to "there" if the name is empty.
    $first = trim(explode(' ', $name)[0] ?? '') ?: 'there';
    $mins = VERIFY_TTL_MINUTES;
    // Plain-text version of the email (for mail apps that do not show HTML).
    $text = "Hi $first,\n\nWelcome to Serenitea! Your email verification code is:\n\n    $code\n\nIt expires in $mins minutes. If you didn't create an account, you can ignore this email.";
    // HTML version of the email with simple inline styling.
    $html = '<div style="font-family:Arial,sans-serif;max-width:480px;margin:auto;padding:28px;background:#fffaf2;border-radius:18px;color:#291710">'
        . '<h2 style="margin:0 0 8px;color:#6b3f29">Verify your email</h2>'
        . '<p>Hi ' . htmlspecialchars($first, ENT_QUOTES, 'UTF-8') . ', welcome to Serenitea! Enter this code to finish creating your account:</p>'
        . '<p style="font-size:34px;letter-spacing:10px;font-weight:700;text-align:center;background:#f8ead5;border-radius:14px;padding:16px;margin:18px 0;color:#6b3f29">' . $code . '</p>'
        . '<p style="font-size:13px;color:#806556">This code expires in ' . $mins . ' minutes.</p>'
        . '<p style="font-size:12px;color:#806556">If you didn\'t create an account, you can ignore this email.</p></div>';
    // Try to send the email. On success return [true, null].
    // On failure, log the error and (on localhost only) return the code so it can be shown on screen for testing.
    $err = null;
    if (send_mail($email, 'Your Serenitea verification code', $text, $html, $err)) {
        return [true, null];
    }
    error_log('[Serenitea] Verification email failed: ' . $err);
    return [false, mail_dev_show_code() ? $code : null];
}
