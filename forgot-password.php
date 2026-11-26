<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/mailer.php';
require_once __DIR__ . '/includes/password-reset.php';
$page_title = 'Forgot Password';
// Page state: $error holds a message; $email is prefilled from the URL when available.
$error = '';
$email = trim($_GET['email'] ?? '');

// Form submitted: check the CSRF token, validate the email and enforce a 30-second cooldown between requests.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    if (!verify_form_token('forgot', $_POST['form_token'] ?? '')) {
        $error = 'Unable to submit this form. Please try again.';
    } elseif ($email === '') {
        $error = 'This field is required.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email.';
    } elseif (isset($_SESSION['reset_last_sent']) && time() - $_SESSION['reset_last_sent'] < 30) {
        $error = 'Please wait a few seconds before requesting another code.';
    } else {
        try {
            // Make sure the reset table exists, then look up the customer.
            // Note: the same result page is shown whether or not the email exists (so accounts cannot be guessed).
            ensure_reset_schema($pdo);
            $stmt = $pdo->prepare('SELECT id, full_name FROM customers WHERE email = ? LIMIT 1');
            $stmt->execute([$email]);
            $user = $stmt->fetch();
            $dev_code = null;
            $send_failed = false;

            // Account found: create a 6-digit code plus a long random token for the email link.
            // Only hashes are stored in the database, and older requests are deleted.
            if ($user) {
                $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                $raw_token = bin2hex(random_bytes(32));
                // Only the newest code stays valid
                $pdo->prepare('DELETE FROM password_resets WHERE customer_id = ?')->execute([$user['id']]);
                $pdo->prepare(
                    'INSERT INTO password_resets (customer_id, token_hash, code_hash, expires_at) VALUES (?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . RESET_TTL_MINUTES . ' MINUTE))'
                )->execute([$user['id'], hash('sha256', $raw_token), reset_code_hash((int) $user['id'], $code)]);

                // Build the full reset link that will be put in the email.
                $scheme = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
                $host = preg_replace('/[^A-Za-z0-9.:-]/', '', $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost'));
                $link = $scheme . '://' . $host . app_url('reset-password.php?token=' . $raw_token);
                $name = trim(explode(' ', $user['full_name'] ?? '')[0]) ?: 'there';
                $mins = RESET_TTL_MINUTES;

                // Plain-text and HTML versions of the reset email.
                $text = "Hi $name,\n\nYour Serenitea password reset code is:\n\n    $code\n\nIt expires in $mins minutes. You can also reset directly with this link:\n$link\n\nIf you didn't request this, you can safely ignore this email.";
                $html = '<div style="font-family:Arial,sans-serif;max-width:480px;margin:auto;padding:28px;background:#fffaf2;border-radius:18px;color:#291710">'
                    . '<h2 style="margin:0 0 8px;color:#6b3f29">Reset your password</h2>'
                    . '<p>Hi ' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . ', use this code to choose a new password:</p>'
                    . '<p style="font-size:34px;letter-spacing:10px;font-weight:700;text-align:center;background:#f8ead5;border-radius:14px;padding:16px;margin:18px 0;color:#6b3f29">' . $code . '</p>'
                    . '<p style="font-size:13px;color:#806556">This code expires in ' . $mins . ' minutes.</p>'
                    . '<p style="text-align:center;margin:22px 0"><a href="' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '" style="background:#6b3f29;color:#fff;text-decoration:none;padding:12px 26px;border-radius:999px;font-weight:600">Reset password</a></p>'
                    . '<p style="font-size:12px;color:#806556">If you didn\'t request this, you can ignore this email.</p></div>';

                // Send the email. If it fails: on localhost show the code on screen, otherwise cancel the request.
                $mail_error = null;
                if (!send_mail($email, 'Your Serenitea password reset code', $text, $html, $mail_error)) {
                    error_log('[Serenitea] Reset email failed: ' . $mail_error);
                    if (mail_dev_show_code()) {
                        $dev_code = $code; // local testing only
                    } else {
                        $pdo->prepare('DELETE FROM password_resets WHERE customer_id = ?')->execute([$user['id']]);
                        $send_failed = true;
                    }
                }
            }

            if ($send_failed) {
                $error = 'We could not send the email right now. Please try again later or contact the shop.';
            } else {
                $_SESSION['reset_last_sent'] = time();
                $_SESSION['reset_email'] = $email;
                $_SESSION['reset_dev_code'] = $dev_code;
                redirect('reset-password.php?sent=1');
            }
        } catch (Throwable $e) {
            error_log('[Serenitea] Forgot password error: ' . $e->getMessage());
            $error = 'Something went wrong. Please try again.';
        }
    }
}
// Create a CSRF token for the form, then print the page top (header).
$form_token = create_form_token('forgot');
require __DIR__ . '/includes/auth-page-top.php';
?>
<section class="auth-card" aria-labelledby="auth-title">
    <p class="auth-eyebrow">No worries</p><h1 id="auth-title">Reset your password</h1><p class="auth-intro">Enter your account email and we&apos;ll send you a 6-digit code.</p>
    <?php if ($error): ?><div class="alert alert-error" role="alert"><?= sanitize($error) ?></div><?php endif; ?>
    <form method="post" data-single-submit><input type="hidden" name="form_token" value="<?= sanitize($form_token) ?>"><div class="form-group"><label class="form-label" for="email">Email address</label><input class="form-control" id="email" name="email" type="email" autocomplete="email" value="<?= sanitize($email) ?>" required></div><button class="btn btn-primary btn-lg btn-block auth-submit" type="submit">Send code</button></form>
    <p class="auth-switch">Already have a code? <a href="<?= app_url('reset-password.php') ?>">Enter it here</a></p>
    <p class="auth-switch"><a href="<?= app_url('login.php') ?>">Return to sign in</a></p>
</section>
<?php require __DIR__ . '/includes/auth-page-bottom.php'; ?>
