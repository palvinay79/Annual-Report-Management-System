<?php
/**
 * Institutional Annual Report Management System Portal Entry Point
 * Redirects directly to login.php as the initial access page.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

if (is_logged_in()) {
    redirect('dashboard.php');
} else {
    redirect('login.php');
}
