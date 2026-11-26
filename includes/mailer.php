<?php
/**
 * Minimal SMTP mailer (no external libraries needed).
 * send_mail() uses SMTP when includes/mail-config.php has credentials,
 * otherwise falls back to PHP's mail(). Returns true on success; $error gets a reason.
 */
/**
 * Loads the email settings from mail-config.php once and caches them for later calls.
 *
 * @return array Settings (host, port, username, password, ...)
 */
function mail_config(): array {
    static $cfg = null;
    if ($cfg === null) {
        $file = __DIR__ . '/mail-config.php';
        $cfg = is_file($file) ? (array) include $file : [];
    }
    return $cfg;
}

/**
 * Decides whether to show the code on screen when the email cannot be sent.
 * Uses the "dev_show_code" setting if set; otherwise it is only ON when running on localhost.
 *
 * @return bool
 */
function mail_dev_show_code(): bool {
    $cfg = mail_config();
    if (array_key_exists('dev_show_code', $cfg) && $cfg['dev_show_code'] !== null) {
        return (bool) $cfg['dev_show_code'];
    }
    $host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? '')));
    return in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
}

/**
 * Reads the SMTP server's reply (possibly several lines) and checks that its 3-digit
 * status code is one of the expected codes.
 *
 * @param resource    $fp    Open socket to the SMTP server
 * @param array       $ok    Accepted reply codes, e.g. [250]
 * @param string|null $reply Receives the full reply text (by reference)
 * @return bool True if the reply code is accepted
 */
function smtp_expect($fp, array $ok, ?string &$reply = null): bool {
    $reply = '';
    while (($line = fgets($fp, 515)) !== false) {
        $reply .= $line;
        if (strlen($line) < 4 || $line[3] === ' ') break;
    }
    return $reply !== '' && in_array((int) substr($reply, 0, 3), $ok, true);
}

/**
 * Sends one SMTP command and verifies the server's reply.
 * On failure it fills $error with a readable message (credentials are hidden from the message).
 *
 * @param resource    $fp    Open socket
 * @param string      $cmd   Command to send, e.g. "EHLO localhost"
 * @param array       $ok    Accepted reply codes
 * @param string|null $error Receives the error text (by reference)
 * @return bool
 */
function smtp_cmd($fp, string $cmd, array $ok, ?string &$error): bool {
    fwrite($fp, $cmd . "\r\n");
    if (!smtp_expect($fp, $ok, $reply)) {
        $error = 'SMTP error after "' . preg_replace('/^(AUTH|[A-Za-z0-9+\/=]{20,}).*/', '$1', $cmd) . '": ' . trim($reply);
        return false;
    }
    return true;
}

/**
 * Sends an email using SMTP (e.g. Gmail) without external libraries.
 * If no SMTP username is configured, it falls back to PHP's built-in mail().
 *
 * Steps: build the message headers/body -> connect -> STARTTLS -> log in -> send -> QUIT.
 *
 * @param string      $to    Recipient email
 * @param string      $subject
 * @param string      $text  Plain-text body
 * @param string|null $html  Optional HTML body (sent as multipart/alternative)
 * @param string|null $error Receives a reason when sending fails (by reference)
 * @return bool True on success
 */
function send_mail(string $to, string $subject, string $text, ?string $html = null, ?string &$error = null): bool {
    $cfg = mail_config();
    $user = trim((string) ($cfg['username'] ?? ''));
    $from = trim((string) ($cfg['from_email'] ?? '')) ?: $user;
    $from_name = (string) ($cfg['from_name'] ?? 'Serenitea');

    // Build message
    $boundary = 'b' . bin2hex(random_bytes(8));
    $domain = substr(strrchr($from ?: 'localhost@localhost', '@'), 1) ?: 'localhost';
    $headers = [
        'Date: ' . date('r'),
        'From: =?UTF-8?B?' . base64_encode($from_name) . '?= <' . ($from ?: 'no-reply@' . $domain) . '>',
        'To: <' . $to . '>',
        'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
        'Message-ID: <' . bin2hex(random_bytes(8)) . '@' . $domain . '>',
        'MIME-Version: 1.0',
    ];
    if ($html !== null) {
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
        $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text))
            . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($html))
            . "--$boundary--\r\n";
    } else {
        $headers[] = 'Content-Type: text/plain; charset=UTF-8';
        $headers[] = 'Content-Transfer-Encoding: base64';
        $body = chunk_split(base64_encode($text));
    }

    // No SMTP credentials: try PHP mail()
    if ($user === '') {
        $mail_headers = array_values(array_filter($headers, static fn($h) => !preg_match('/^(To|Subject):/i', $h)));
        $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, implode("\r\n", $mail_headers));
        if (!$ok) $error = 'Email is not configured (set SMTP details in includes/mail-config.php).';
        return $ok;
    }

    $host = (string) ($cfg['host'] ?? 'smtp.gmail.com');
    $port = (int) ($cfg['port'] ?? 587);
    $enc = strtolower((string) ($cfg['encryption'] ?? 'tls'));
    $pass = (string) ($cfg['password'] ?? '');

    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
    $fp = @stream_socket_client(($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) { $error = "Could not connect to $host:$port ($errstr)"; return false; }
    stream_set_timeout($fp, 15);

    try {
        if (!smtp_expect($fp, [220], $reply)) { $error = 'SMTP greeting failed: ' . trim($reply); return false; }
        $helo = $_SERVER['SERVER_NAME'] ?? 'localhost';
        if (!smtp_cmd($fp, 'EHLO ' . $helo, [250], $error)) return false;
        if ($enc === 'tls') {
            if (!smtp_cmd($fp, 'STARTTLS', [220], $error)) return false;
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) { $error = 'STARTTLS negotiation failed.'; return false; }
            if (!smtp_cmd($fp, 'EHLO ' . $helo, [250], $error)) return false;
        }
        if (!smtp_cmd($fp, 'AUTH LOGIN', [334], $error)) return false;
        if (!smtp_cmd($fp, base64_encode($user), [334], $error)) return false;
        if (!smtp_cmd($fp, base64_encode($pass), [235], $error)) {
            $error = 'SMTP login failed. For Gmail use an App Password. (' . $error . ')';
            return false;
        }
        if (!smtp_cmd($fp, 'MAIL FROM:<' . $from . '>', [250], $error)) return false;
        if (!smtp_cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251], $error)) return false;
        if (!smtp_cmd($fp, 'DATA', [354], $error)) return false;
        $data = implode("\r\n", $headers) . "\r\n\r\n" . $body;
        $data = preg_replace('/(?<!\r)\n/', "\r\n", $data);
        $data = preg_replace('/^\./m', '..', $data);
        fwrite($fp, $data . "\r\n.\r\n");
        if (!smtp_expect($fp, [250], $reply)) { $error = 'Message rejected: ' . trim($reply); return false; }
        @fwrite($fp, "QUIT\r\n");
        return true;
    } finally {
        if (is_resource($fp)) fclose($fp);
    }
}
