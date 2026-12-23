<?php
/**
 * Sign In Page
 * Modern Institutional Portal Login with direct form processing.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

if (is_logged_in()) {
    redirect('dashboard.php');
}

$error = $_GET['error'] ?? null;
$msg = $_GET['msg'] ?? null;
$dbIssue = null;

$db = getDb();
if (!$db) {
    $dbIssue = get_db_error();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = trim($_POST['password'] ?? '');

    if (empty($email) || empty($password)) {
        $error = 'Please provide both email address and password.';
    } elseif (!$db) {
        $error = 'Database is currently unreachable. ' . ($dbIssue ?: 'Please verify config/db_config.php.');
    } else {
        try {
            $stmt = $db->prepare("SELECT * FROM users WHERE LOWER(email) = LOWER(:email) LIMIT 1");
            $stmt->execute([':email' => $email]);
            $user = $stmt->fetch();

            if ($user && verify_user_password($password, $user)) {
                $blockReason = get_user_login_block_reason($user);
                if ($blockReason !== null) {
                    $error = $blockReason;
                } else {
                    login_user($user);
                    redirect('dashboard.php');
                }
            } else {
                $error = 'Invalid email address or password. Default test accounts use password: admin123';
            }
        } catch (Throwable $e) {
            $error = 'Login Query Error: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In - <?= APP_NAME ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= base_url('assets/css/style.css') ?>?v=<?= @filemtime(BASE_PATH . '/assets/css/style.css') ?: APP_VERSION ?>">
</head>
<body class="arms-auth-bg d-flex align-items-center py-5" style="min-height: 100vh;">

<div class="container">
    <div class="row justify-content-center">
        <div class="col-md-9 col-lg-6 col-xl-5">
            <div class="card border-0 shadow-lg rounded-4 overflow-hidden">
                <div class="p-4 p-md-5 text-white text-center" style="background: linear-gradient(135deg, #0f172a 0%, #1e293b 55%, #1e3a8a 100%);">
                    <div class="arms-brand-logo mx-auto mb-3" style="width: 48px; height: 48px; border-radius: 14px;">
                        <i class="bi bi-layers-fill fs-4"></i>
                    </div>
                    <h4 class="fw-bold mb-1"><?= APP_NAME ?></h4>
                    <p class="text-white-50 small mb-0">Institutional Reporting &amp; Dynamic Module Portal</p>
                </div>

                <div class="card-body p-4 p-md-5 bg-white">
                    <?php if ($error): ?>
                        <div class="alert alert-danger d-flex align-items-start mb-4" role="alert">
                            <i class="bi bi-exclamation-triangle-fill flex-shrink-0 me-2 mt-1"></i>
                            <div>
                                <div class="fw-semibold">Sign In Notice</div>
                                <div class="small mt-1"><?= nl2br(htmlspecialchars($error)) ?></div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if ($msg): ?>
                        <div class="alert alert-info d-flex align-items-center mb-4" role="alert">
                            <i class="bi bi-info-circle-fill flex-shrink-0 me-2"></i>
                            <div><?= htmlspecialchars($msg) ?></div>
                        </div>
                    <?php endif; ?>

                    <?php if ($dbIssue): ?>
                        <div class="alert alert-warning border-warning p-3 mb-4 rounded-3 small">
                            <div class="d-flex align-items-center fw-bold text-dark mb-1">
                                <i class="bi bi-database-exclamation text-warning me-2 fs-5"></i>
                                Live Hosting Database Configuration Notice
                            </div>
                            <p class="mb-2 text-secondary">
                                Configure your MySQL database credentials inside <code>config/db_config.php</code> and refresh this page.
                            </p>
                            <details class="text-muted">
                                <summary class="cursor-pointer small fw-semibold text-primary">View Diagnostic Details</summary>
                                <pre class="bg-light p-2 mt-2 rounded border small mb-0" style="white-space: pre-wrap; font-size: 11px;"><?= htmlspecialchars($dbIssue) ?></pre>
                            </details>
                        </div>
                    <?php endif; ?>

                    <form id="login-form" action="<?= base_url('login.php') ?>" method="POST">
                        <div class="mb-3">
                            <label for="login-email" class="form-label fw-semibold small text-secondary text-uppercase">Email Address</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0 text-muted"><i class="bi bi-envelope"></i></span>
                                <input type="email" class="form-control border-start-0 ps-0" id="login-email" name="email" placeholder="e.g. admin@iast.ac.in" required>
                            </div>
                        </div>

                        <div class="mb-4">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label for="login-password" class="form-label fw-semibold small text-secondary text-uppercase mb-0">Password</label>
                                <span class="text-muted fs-9">Default: <code>admin123</code></span>
                            </div>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0 text-muted"><i class="bi bi-lock"></i></span>
                                <input type="password" class="form-control border-start-0 ps-0" id="login-password" name="password" placeholder="Enter your password" required>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold shadow-sm mb-3">
                            <i class="bi bi-box-arrow-in-right me-1"></i> Sign In to Portal
                        </button>
                    </form>

                    <div class="text-center mb-3">
                        <span class="text-muted small">Don't have an account?</span>
                        <a href="<?= base_url('register.php') ?>" class="small fw-semibold text-primary text-decoration-none ms-1">
                            Register New Account &rarr;
                        </a>
                    </div>

                    <div class="text-center my-4 position-relative">
                        <hr class="text-muted opacity-25">
                        <span class="position-absolute top-50 start-50 translate-middle bg-white px-3 text-muted fs-9 fw-bold text-uppercase tracking-wide">
                            Quick Access Accounts
                        </span>
                    </div>

                    <div class="d-grid gap-2">
                        <button type="button" class="btn btn-light border text-start btn-quick-login d-flex align-items-center justify-content-between p-2 px-3 rounded-3" data-email="admin@iast.ac.in">
                            <div class="d-flex align-items-center gap-2">
                                <span class="badge bg-danger-subtle text-danger border border-danger border-opacity-25">ADMIN</span>
                                <span class="fw-semibold text-dark small">System Administrator</span>
                            </div>
                            <span class="fs-9 text-primary fw-semibold">Full Access &rarr;</span>
                        </button>

                        <button type="button" class="btn btn-light border text-start btn-quick-login d-flex align-items-center justify-content-between p-2 px-3 rounded-3" data-email="jdr@iast.ac.in">
                            <div class="d-flex align-items-center gap-2">
                                <span class="badge arms-badge-jdr">JDR</span>
                                <span class="fw-semibold text-dark small">Prof. Arvind Deshmukh</span>
                            </div>
                            <span class="fs-9 text-primary fw-semibold">JDR Incharge &rarr;</span>
                        </button>

                        <button type="button" class="btn btn-light border text-start btn-quick-login d-flex align-items-center justify-content-between p-2 px-3 rounded-3" data-email="hod.cse@iast.ac.in">
                            <div class="d-flex align-items-center gap-2">
                                <span class="badge arms-badge-hod">HOD</span>
                                <span class="fw-semibold text-dark small">Dr. Sunita Verma</span>
                            </div>
                            <span class="fs-9 text-primary fw-semibold">HOD / Incharge (CSE) &rarr;</span>
                        </button>

                        <button type="button" class="btn btn-light border text-start btn-quick-login d-flex align-items-center justify-content-between p-2 px-3 rounded-3" data-email="ananya@iast.ac.in">
                            <div class="d-flex align-items-center gap-2">
                                <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25">NODAL</span>
                                <span class="fw-semibold text-dark small">Dr. Ananya Sharma</span>
                            </div>
                            <span class="fs-9 text-secondary fw-semibold">CSE Dept &rarr;</span>
                        </button>

                        <button type="button" class="btn btn-light border text-start btn-quick-login d-flex align-items-center justify-content-between p-2 px-3 rounded-3" data-email="nodal.jdr@iast.ac.in">
                            <div class="d-flex align-items-center gap-2">
                                <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25">NODAL</span>
                                <span class="fw-semibold text-dark small">Dr. Kavita Mehta</span>
                            </div>
                            <span class="fs-9 text-secondary fw-semibold">JDR Dept (Direct) &rarr;</span>
                        </button>
                    </div>
                </div>

                <div class="card-footer bg-light py-3 text-center border-top">
                    <span class="text-muted fs-9">
                        &copy; <?= date('Y') ?> <?= APP_NAME ?> &bull; Dynamic Reporting Portal
                    </span>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= base_url('assets/js/main.js') ?>?v=<?= @filemtime(BASE_PATH . '/assets/js/main.js') ?: APP_VERSION ?>"></script>
</body>
</html>
