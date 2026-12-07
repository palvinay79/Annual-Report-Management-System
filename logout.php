<?php
/**
 * Logout script
 */
require_once __DIR__ . '/includes/auth.php';
logout_user();
redirect('login.php?msg=You+have+been+signed+out');
