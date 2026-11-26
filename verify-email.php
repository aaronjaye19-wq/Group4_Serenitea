<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/email-verification.php';

// Signed-in users do not need to verify. Without a pending email in the session, go back to register.
if (is_user_logged_in()) {
    redirect('index.php');
}
$page_title = 'Verify Your Email';
$email = $_SESSION['verify_email'] ?? '';
if ($email === '') {
    redirect('register.php');
}
// Page state: $dev_code is only set on localhost when the email could not be sent.
$dev_code = $_SESSION['verify_dev_code'] ?? null;
$error = '';
$notice = '';
$just_sent = isset($_GET['sent']) && $_SERVER['REQUEST_METHOD'] !== 'POST';
$action = $_POST['action'] ?? '';

/**
 * Hides part of an email for display, e.g. "jo•••••@gmail.com".
 *
 * @param string $email
 * @return string
 */
function masked_email(string $email): string {
    [$user, $domain] = array_pad(explode('@', $email, 2), 2, '');
    return substr($user, 0, 2) . str_repeat('•', max(1, strlen($user) - 2)) . '@' . $domain;
}

// Main logic: handle either "resend code" or "verify code".
try {
    ensure_verification_schema($pdo);

    // RESEND: after the cooldown, create a new code, reset attempts, extend expiry and email it.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'resend') {
        if (!verify_form_token('verify_resend', $_POST['form_token'] ?? '')) {
            $error = 'Unable to submit this form. Please try again.';
        } elseif (time() - (int) ($_SESSION['verify_last_sent'] ?? 0) < VERIFY_RESEND_SECONDS) {
            $error = 'Please wait a few seconds before requesting another code.';
        } else {
            $stmt = $pdo->prepare('SELECT full_name FROM pending_registrations WHERE email = ? LIMIT 1');
            $stmt->execute([$email]);
            $pending = $stmt->fetch();
            if (!$pending) {
                $error = 'Your sign-up expired. Please register again.';
            } else {
                $code = generate_verification_code();
                $pdo->prepare('UPDATE pending_registrations SET code_hash = ?, attempts = 0, expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . VERIFY_TTL_MINUTES . ' MINUTE) WHERE email = ?')
                    ->execute([verification_code_hash($email, $code), $email]);
                [$sent, $dev] = send_verification_code($email, $pending['full_name'], $code);
                if (!$sent && $dev === null) {
                    $error = 'We could not send the email right now. Please try again later.';
                } else {
                    $_SESSION['verify_last_sent'] = time();
                    $_SESSION['verify_dev_code'] = $dev_code = $dev;
                    $notice = 'A new code has been sent.';
                }
            }
        }
    // VERIFY: compare the entered 6-digit code with the saved hash.
    // Wrong codes count as attempts (limited by VERIFY_MAX_ATTEMPTS).
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $code = preg_replace('/\D/', '', $_POST['code'] ?? '');
        if (!verify_form_token('verify', $_POST['form_token'] ?? '')) {
            $error = 'Unable to submit this form. Please try again.';
        } elseif (strlen($code) !== 6) {
            $error = 'Enter the 6-digit code from your email.';
        } else {
            $stmt = $pdo->prepare('SELECT * FROM pending_registrations WHERE email = ? AND expires_at > UTC_TIMESTAMP() LIMIT 1');
            $stmt->execute([$email]);
            $pending = $stmt->fetch();
            if (!$pending) {
                $error = 'This code has expired. Request a new one below.';
            } elseif ((int) $pending['attempts'] >= VERIFY_MAX_ATTEMPTS) {
                $error = 'Too many incorrect attempts. Request a new code below.';
            } elseif (!hash_equals($pending['code_hash'], verification_code_hash($email, $code))) {
                $pdo->prepare('UPDATE pending_registrations SET attempts = attempts + 1 WHERE id = ?')->execute([$pending['id']]);
                $left = VERIFY_MAX_ATTEMPTS - (int) $pending['attempts'] - 1;
                $error = $left > 0 ? "That code isn't correct. $left attempt" . ($left === 1 ? '' : 's') . ' left.' : 'Too many incorrect attempts. Request a new code below.';
            } else {
                // Verified: create the account now
                try {
                    $pdo->beginTransaction();
                    $exists = $pdo->prepare('SELECT id FROM customers WHERE email = ? LIMIT 1');
                    $exists->execute([$email]);
                    if ($exists->fetch()) {
                        $pdo->rollBack();
                        $pdo->prepare('DELETE FROM pending_registrations WHERE id = ?')->execute([$pending['id']]);
                        unset($_SESSION['verify_email'], $_SESSION['verify_dev_code']);
                        redirect('login.php');
                    }
                    $pdo->prepare('INSERT INTO customers (full_name, email, password) VALUES (?, ?, ?)')
                        ->execute([$pending['full_name'], $email, $pending['password_hash']]);
                    $new_id = (int) $pdo->lastInsertId();
                    $pdo->prepare('DELETE FROM pending_registrations WHERE id = ?')->execute([$pending['id']]);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                unset($_SESSION['verify_email'], $_SESSION['verify_dev_code'], $_SESSION['verify_last_sent']);
                session_regenerate_id(true);
                $_SESSION['user_id'] = $new_id;
                $_SESSION['user_name'] = $pending['full_name'];
                redirect('index.php');
            }
        }
    }
} catch (Throwable $e) {
    error_log('[Serenitea] Email verification error: ' . $e->getMessage());
    $error = 'Something went wrong. Please try again.';
}
// Create CSRF tokens for the verify form and the resend form, then print the page top.
$form_token = create_form_token('verify');
$resend_token = create_form_token('verify_resend');
require __DIR__ . '/includes/auth-page-top.php';
?>
<section class="auth-card auth-fit verify-card" aria-labelledby="auth-title">
    <p class="auth-eyebrow">One last step</p><h1 id="auth-title">Verify your email</h1>
    <p class="auth-intro">We sent a 6-digit code to <strong><?= sanitize(masked_email($email)) ?></strong>. Enter it below to activate your account. It expires in <?= VERIFY_TTL_MINUTES ?> minutes.</p>
    <?php if ($just_sent && !$dev_code): ?><div class="alert alert-success" role="status">Verification code sent. Check your inbox (and spam folder).</div><?php endif; ?>
    <?php if ($notice && !$dev_code): ?><div class="alert alert-success" role="status"><?= sanitize($notice) ?></div><?php endif; ?>
    <?php if ($dev_code): ?><div class="alert alert-success dev-code-note" role="status"><strong>Local testing mode:</strong> email isn&apos;t configured, so your code is <span class="dev-code"><?= sanitize($dev_code) ?></span><small>Set up SMTP in includes/mail-config.php to send real emails.</small></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-error" role="alert"><?= sanitize($error) ?></div><?php endif; ?>
    <form method="post" data-single-submit>
        <input type="hidden" name="form_token" value="<?= sanitize($form_token) ?>">
        <div class="form-group"><label class="form-label" for="code">Verification code</label><input class="form-control code-input" id="code" name="code" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" placeholder="000000" required autofocus></div>
        <button class="btn btn-primary btn-lg btn-block auth-submit" type="submit">Verify &amp; create account</button>
    </form>
    <form method="post" class="resend-form">
        <input type="hidden" name="form_token" value="<?= sanitize($resend_token) ?>"><input type="hidden" name="action" value="resend">
        <p class="auth-switch">Didn&apos;t get it? <button type="submit" class="link-button">Resend code</button></p>
    </form>
    <p class="auth-switch"><a href="<?= app_url('register.php') ?>">Use a different email</a></p>
</section>
<?php require __DIR__ . '/includes/auth-page-bottom.php'; ?>
