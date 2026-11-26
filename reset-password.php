<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/password-reset.php';
$page_title = 'Choose a New Password';
// Read inputs: "token" comes from the email link; "email" + "code" are used when typing the 6-digit code instead.
$token = trim($_POST['token'] ?? ($_GET['token'] ?? ''));
$email = trim($_POST['email'] ?? ($_GET['email'] ?? ($_SESSION['reset_email'] ?? '')));
$code = preg_replace('/\D/', '', $_POST['code'] ?? '');
$error = '';
$complete = false;
$link_mode = $token !== '';
$link_valid = false;
$dev_code = $_SESSION['reset_dev_code'] ?? null;
$just_sent = isset($_GET['sent']) && $_SERVER['REQUEST_METHOD'] !== 'POST';

// Make sure the table exists; if opened from an email link, check the token is still valid.
try {
    ensure_reset_schema($pdo);
    if ($link_mode) {
        $link_valid = (bool) find_reset_by_token($pdo, $token);
    }
} catch (Throwable $e) {
    error_log('[Serenitea] Reset schema error: ' . $e->getMessage());
    $error = 'Something went wrong. Please try again.';
}

// Form submitted: validate the CSRF token, link/email/code, and the new password rules.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$error) {
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';
    if (!verify_form_token('reset', $_POST['form_token'] ?? '')) {
        $error = 'Unable to submit this form. Please try again.';
    } elseif ($link_mode && !$link_valid) {
        $error = 'This password reset link is invalid or has expired.';
    } elseif (!$link_mode && ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
        $error = 'Please enter the email you used to request the code.';
    } elseif (!$link_mode && strlen($code) !== 6) {
        $error = 'Enter the 6-digit code from your email.';
    } elseif ($password === '' || $confirm_password === '') {
        $error = 'This field is required.';
    } elseif (strlen($password) < 8 || !preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password)) {
        $error = 'Password does not meet requirements.';
    } elseif ($password !== $confirm_password) {
        $error = 'Passwords do not match.';
    } else {
        try {
            // Find the matching reset request (by link token or by email + code).
            $reset = $link_mode ? find_reset_by_token($pdo, $token) : find_reset_by_code($pdo, $email, $code);
            if (!$reset) {
                $error = $link_mode
                    ? 'This password reset link is invalid or has expired.'
                    : 'That code is incorrect or has expired. Request a new one if needed.';
            } else {
                // Lock the request row, save the new password hash, and delete all reset requests for this customer.
                $pdo->beginTransaction();
                $lock = $pdo->prepare('SELECT customer_id FROM password_resets WHERE id = ? AND expires_at > UTC_TIMESTAMP() FOR UPDATE');
                $lock->execute([$reset['id']]);
                $row = $lock->fetch();
                if (!$row) throw new RuntimeException('expired');
                $pdo->prepare('UPDATE customers SET password = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $row['customer_id']]);
                $pdo->prepare('DELETE FROM password_resets WHERE customer_id = ?')->execute([$row['customer_id']]);
                $pdo->commit();
                $complete = true;
                unset($_SESSION['reset_email'], $_SESSION['reset_dev_code']);
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $e instanceof RuntimeException
                ? 'That code is incorrect or has expired. Request a new one if needed.'
                : 'Something went wrong. Please try again.';
        }
    }
}
// Create a CSRF token for the form, then print the page top (header).
$form_token = create_form_token('reset');
require __DIR__ . '/includes/auth-page-top.php';
?>
<section class="auth-card auth-fit reset-card<?= $link_mode ? ' reset-link-mode' : '' ?>" aria-labelledby="auth-title"><p class="auth-eyebrow">A fresh start</p><h1 id="auth-title">Choose a new password</h1>
    <?php if ($complete): ?>
        <div class="alert alert-success" role="status">Your password has been updated. <a href="<?= app_url('login.php') ?>">Sign in</a></div>
    <?php elseif ($link_mode && !$link_valid && !$error): ?>
        <div class="alert alert-error" role="alert">This password reset link is invalid or has expired.</div>
        <p class="auth-switch"><a href="<?= app_url('forgot-password.php') ?>">Request a new code</a></p>
    <?php else: ?>
        <?php if ($just_sent && !$dev_code): ?><div class="alert alert-success" role="status">If an account exists for that email, a 6-digit code has been sent. It expires in <?= RESET_TTL_MINUTES ?> minutes.</div><?php endif; ?>
        <?php if ($dev_code && !$link_mode): ?><div class="alert alert-success dev-code-note" role="status"><strong>Local testing mode:</strong> email isn&apos;t configured, so your code is <span class="dev-code"><?= sanitize($dev_code) ?></span><small>Set up SMTP in includes/mail-config.php to send real emails.</small></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error" role="alert"><?= sanitize($error) ?></div><?php endif; ?>
        <p class="auth-intro"><?= $link_mode ? '' : 'Enter the code we emailed you, then choose a new password. ' ?>Use at least 8 characters with uppercase, lowercase, and a number.</p>
        <form method="post" data-single-submit><input type="hidden" name="form_token" value="<?= sanitize($form_token) ?>"><input type="hidden" name="token" value="<?= sanitize($token) ?>">
            <?php if (!$link_mode): ?>
            <div class="form-group"><label class="form-label" for="email">Email address</label><input class="form-control" id="email" name="email" type="email" autocomplete="email" value="<?= sanitize($email) ?>" required></div>
            <div class="form-group"><label class="form-label" for="code">6-digit code</label><input class="form-control code-input" id="code" name="code" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" placeholder="000000" required></div>
            <?php endif; ?>
            <div class="form-group"><label class="form-label" for="password">New password</label><input class="form-control" id="password" name="password" type="password" autocomplete="new-password" placeholder="Create a new password" data-password-input required></div>
            <div class="form-group"><label class="form-label" for="confirm_password">Confirm new password</label><input class="form-control" id="confirm_password" name="confirm_password" type="password" autocomplete="new-password" placeholder="Re-enter your new password" data-password-input required></div>
            <label class="auth-check show-password"><input type="checkbox" data-show-password><span>Show password</span></label>
            <button class="btn btn-primary btn-lg btn-block auth-submit" type="submit">Update password</button></form>
        <?php if (!$link_mode): ?><p class="auth-switch">Didn&apos;t get a code? <a href="<?= app_url('forgot-password.php?email=' . rawurlencode($email)) ?>">Send a new one</a></p><?php endif; ?>
    <?php endif; ?>
    <p class="auth-switch"><a href="<?= app_url('login.php') ?>">Return to sign in</a></p>
</section>
<?php require __DIR__ . '/includes/auth-page-bottom.php'; ?>
