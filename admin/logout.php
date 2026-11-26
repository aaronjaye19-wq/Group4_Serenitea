<?php
require_once __DIR__ . '/../includes/functions.php';
// Admin logout: destroy the whole session and go back to the admin login page.
session_destroy();
redirect('admin/login.php');
