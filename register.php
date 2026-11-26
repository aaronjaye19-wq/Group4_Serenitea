<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/email-verification.php';

// Signed-in users do not need to register.
if (is_user_logged_in()) {
    redirect('index.php');
}
$page_title = 'Create Account';
$errors = [];
$full_name = '';
$email = '';

// Registration form submitted: read the inputs, then validate them one by one.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $full_name = trim($_POST['full_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if (!verify_form_token('register', $_POST['form_token'] ?? '')) {
        $errors[] = 'Unable to submit this form. Please try again.';
    } else {
        // Validation rules: name = letters/spaces only, valid email, password >= 8 chars with
        // upper + lower + number, passwords must match, and terms must be accepted.
        if ($full_name === '') {
            $errors[] = 'This field is required.';
        } elseif (!preg_match("/^[\p{L} ]+$/u", $full_name)) {
            $errors[] = 'Full name must contain letters and spaces only.';
        }
        if ($email === '') {
            $errors[] = 'This field is required.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Please enter a valid email.';
        }
        if ($password === '' || $confirm_password === '') {
            $errors[] = 'This field is required.';
        } elseif (
            strlen($password) < 8 ||
            !preg_match('/[A-Z]/', $password) ||
            !preg_match('/[a-z]/', $password) ||
            !preg_match('/[0-9]/', $password)
        ) {
            $errors[] = 'Password does not meet requirements.';
        }
        if ($password !== $confirm_password) {
            $errors[] = 'Passwords do not match.';
        }
        if (empty($_POST['terms'])) {
            $errors[] = 'You must accept the Terms & Conditions.';
        }

        // No errors: make sure the email is new, then store the sign-up as "pending" and email a 6-digit code.
        if (!$errors) {
            try {
                $check = $pdo->prepare(
                    'SELECT id FROM customers WHERE email = ? LIMIT 1',
                );
                $check->execute([$email]);
                if ($check->fetch()) {
                    $errors[] = 'Email is already registered.';
                } else {
                    // Hold the sign-up until the email is verified
                    ensure_verification_schema($pdo);
                    $code = generate_verification_code();
                    $pdo->prepare('DELETE FROM pending_registrations WHERE email = ?')->execute([$email]);
                    $pdo->prepare(
                        'INSERT INTO pending_registrations (email, full_name, password_hash, code_hash, expires_at) VALUES (?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . VERIFY_TTL_MINUTES . ' MINUTE))',
                    )->execute([
                        $email,
                        $full_name,
                        password_hash($password, PASSWORD_DEFAULT),
                        verification_code_hash($email, $code),
                    ]);
                    [$sent, $dev_code] = send_verification_code($email, $full_name, $code);
                    if (!$sent && $dev_code === null) {
                        $pdo->prepare('DELETE FROM pending_registrations WHERE email = ?')->execute([$email]);
                        $errors[] = 'We could not send the verification email right now. Please try again later.';
                    } else {
                        // Email sent (or code available for local testing): remember the email and go to the verification page.
                        $_SESSION['verify_email'] = $email;
                        $_SESSION['verify_dev_code'] = $dev_code;
                        $_SESSION['verify_last_sent'] = time();
                        redirect('verify-email.php?sent=1');
                    }
                }
            } catch (PDOException $e) {
                $errors[] =
                    $e->getCode() === '23000'
                        ? 'Email is already registered.'
                        : 'Unable to connect. Please try again.';
            }
        }
    }
}
// Create a CSRF token for the form, then print the page top (header).
$form_token = create_form_token('register');
require __DIR__ . '/includes/auth-page-top.php';
?>
<section class="auth-card register-card" aria-labelledby="auth-title">
    <p class="auth-eyebrow">A little more lovely</p>
    <h1 id="auth-title">Create your account</h1>
    <p class="auth-intro">Join Serenitea for a smoother, sweeter checkout.</p>
    <?php if (
        $errors
    ): ?><div class="alert alert-error" role="alert"><ul><?php foreach (
    array_unique($errors)
    as $error
): ?><li><?= sanitize(
    $error,
) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <form method="post" data-single-submit>
        <input type="hidden" name="form_token" value="<?= sanitize(
            $form_token,
        ) ?>">
        <div class="form-group"><label class="form-label" for="full_name">Full name</label><input class="form-control" id="full_name" name="full_name" autocomplete="name" value="<?= sanitize(
            $full_name,
        ) ?>" required></div>
        <div class="form-group"><label class="form-label" for="email">Email address</label><input class="form-control" id="email" name="email" type="email" autocomplete="email" value="<?= sanitize(
            $email,
        ) ?>" required></div>
        <div class="form-group"><label class="form-label" for="password">Password</label><input class="form-control" id="password" name="password" type="password" autocomplete="new-password" minlength="8" placeholder="Create a password" data-password-input required><small class="auth-hint">At least 8 characters with uppercase, lowercase, and a number.</small></div>
        <div class="form-group"><label class="form-label" for="confirm_password">Confirm password</label><input class="form-control" id="confirm_password" name="confirm_password" type="password" autocomplete="new-password" placeholder="Re-enter your password" data-password-input required></div>
        <label class="auth-check show-password"><input type="checkbox" data-show-password><span>Show password</span></label>
        <label class="auth-check"><input type="checkbox" name="terms" value="1" required <?= isset(
            $_POST['terms'],
        )
            ? 'checked'
            : '' ?>><span>I accept the Terms &amp; Conditions.</span></label>
        <button class="btn btn-primary btn-lg btn-block auth-submit" type="submit">Create account</button>
    </form>
    <p class="auth-switch">Already have an account? <a href="<?= app_url(
        'login.php',
    ) ?>">Sign in</a></p>
</section>
<?php require __DIR__ . '/includes/auth-page-bottom.php'; ?>
