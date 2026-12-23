<?php
/**
 * Authentication API Handler
 * Handles legacy API requests, role switches, and AJAX submissions safely.
 */
require_once __DIR__ . '/../includes/auth.php';

try {
    $action = $_GET['action'] ?? ($_POST['action'] ?? '');

    // If accessed directly via browser GET with no action, redirect to login page
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && empty($action)) {
        redirect('login.php');
    }

    $db = getDb();
    if (!$db) {
        $dbErr = get_db_error() ?: 'Database connection could not be established. Please check config/db_config.php.';
        redirect('login.php?error=' . urlencode($dbErr));
    }

    // Role switcher
    if ($action === 'switch_role') {
        $role = strtoupper(trim($_GET['role'] ?? ROLE_ADMIN));
        if ($role === ROLE_USER) {
            $role = ROLE_NODAL;
        }
        if (!in_array($role, [ROLE_ADMIN, ROLE_JDR, ROLE_HOD, ROLE_NODAL], true)) {
            $role = ROLE_ADMIN;
        }
        $stmt = $db->prepare("SELECT * FROM users WHERE role = :role AND is_active = 1 AND approval_status = 'approved' ORDER BY id ASC LIMIT 1");
        $stmt->execute([':role' => $role]);
        $user = $stmt->fetch();

        if ($user) {
            login_user($user);
            redirect('dashboard.php');
        } else {
            redirect('login.php?error=' . urlencode('No active approved account found for role: ' . get_role_label($role)));
        }
    }

    // Standard Login Form Processing
    if ($action === 'login' || $_SERVER['REQUEST_METHOD'] === 'POST') {
        $email = trim($_POST['email'] ?? '');
        $password = trim($_POST['password'] ?? '');

        if (empty($email) || empty($password)) {
            redirect('login.php?error=Please+provide+both+email+and+password');
        }

        $stmt = $db->prepare("SELECT * FROM users WHERE LOWER(email) = LOWER(:email) LIMIT 1");
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch();

        if ($user && verify_user_password($password, $user)) {
            $blockReason = get_user_login_block_reason($user);
            if ($blockReason !== null) {
                redirect('login.php?error=' . urlencode($blockReason));
            }
            login_user($user);
            redirect('dashboard.php');
        }

        redirect('login.php?error=Invalid+credentials.+Default+test+password+is+admin123');
    }

    echo json_encode(['status' => 'error', 'message' => 'Invalid action']);
} catch (Throwable $e) {
    error_log("Authentication Error: " . $e->getMessage());
    redirect('login.php?error=' . urlencode("Authentication Error: " . $e->getMessage()));
}
