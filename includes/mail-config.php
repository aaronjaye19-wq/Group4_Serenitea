<?php
/**
 * Email settings for password-reset codes.
 *
 * GMAIL SETUP (easiest):
 *   1. Turn on 2-Step Verification for the Gmail account.
 *   2. Create an "App password": https://myaccount.google.com/apppasswords
 *   3. Put the Gmail address in 'username' and 'from_email', and the 16-character
 *      app password (no spaces) in 'password'.
 *
 * Leave 'username' empty to skip SMTP. On localhost, the reset code is then shown
 * on screen so you can still test the flow without an email server.
 */
// Returns the email settings array (read by mailer.php through mail_config()).
return [
    'host'       => 'smtp.gmail.com',
    'port'       => 587,          // 587 = STARTTLS ('tls'), 465 = SSL ('ssl')
    'encryption' => 'tls',
    'username'   => 'aaronjaye19@gmail.com',           // e.g. yourshop@gmail.com
    'password'   => 'tvrt qvzo trmc ghac',           // Gmail app password
    'from_email' => '',           // defaults to username
    'from_name'  => 'Serenitea',

    // Seconds to wait after "Out for Delivery" before the customer gets the
    // "Order Received" email (and the order is set to Completed). Try 30 or 60.
    'received_email_delay' => 60,

    // Public address of this site, used for the button link inside emails,
    // e.g. 'http://192.168.1.10/Group4_Serenitea_Finals' or an ngrok URL.
    // Leave empty to detect it automatically from the admin's browser.
    'base_url' => '',

    // Show the code on screen when the email could not be sent.
    // null = automatic (ON for localhost only), true = always, false = never.
    'dev_show_code' => null,
];
