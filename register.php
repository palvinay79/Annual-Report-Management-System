<?php
/**
 * User Self-Registration Page
 * Users register under an institutional Department; accounts remain in 'pending' status until approved by JDR Admin.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

if (is_logged_in()) {
    redirect('dashboard.php');
}

$db = getDb();
$dbIssue = $db ? null : get_db_error();
$errors = [];
$success = false;

$activeDepts = $db ? get_all_departments(true) : [];
$hasDepartments = !empty($activeDepts);
$currentYear = $db ? get_current_annual_year() : null;
$currentYearLabel = $currentYear['year_label'] ?? date('Y');

$formData = [
    'full_name'     => '',
    'email'         => '',
    'role'          => ROLE_NODAL,
    'designation'   => '',
    'department_id' => 0,
    'department'    => '',
    'phone'         => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Security validation failed. Please refresh the page and try again.';
    } elseif (!$db) {
        $errors[] = 'Database is currently unreachable. ' . ($dbIssue ?: 'Please verify config/db_config.php.');
    } else {
        $formData['full_name']     = trim($_POST['full_name'] ?? '');
        $formData['email']         = trim($_POST['email'] ?? '');
        $formData['role']          = trim($_POST['role'] ?? '');
        $formData['designation']   = trim($_POST['designation'] ?? '');
        $formData['department_id'] = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : 0;
        $formData['phone']         = trim($_POST['phone'] ?? '');
        $password                  = $_POST['password'] ?? '';
        $confirmPassword           = $_POST['confirm_password'] ?? '';

        if ($formData['full_name'] === '') {
            $errors[] = 'Full Name is required.';
        }
        if ($formData['email'] === '' || !filter_var($formData['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'A valid Email Address is required.';
        }
        if (!in_array($formData['role'], [ROLE_NODAL, ROLE_HOD], true)) {
            $errors[] = 'Please choose whether you are registering as a Nodal Officer or Head of Department (HOD).';
        }

        $selectedDept = null;
        if ($hasDepartments) {
            if ($formData['department_id'] <= 0) {
                $errors[] = 'Please select your Department.';
            } else {
                $selectedDept = get_department_by_id($formData['department_id']);
                if (!$selectedDept || (int)$selectedDept['is_active'] !== 1) {
                    $errors[] = 'Please select a valid active Department.';
                } else {
                    $formData['department'] = $selectedDept['name'];
                }
            }
        }

        if (strlen($password) < 6) {
            $errors[] = 'Password must be at least 6 characters long.';
        }
        if ($password !== $confirmPassword) {
            $errors[] = 'Password and Confirm Password do not match.';
        }

        if (empty($errors)) {
            try {
                $chk = $db->prepare("SELECT id, approval_status FROM users WHERE LOWER(email) = LOWER(:email) LIMIT 1");
                $chk->execute([':email' => $formData['email']]);
                $existing = $chk->fetch();

                if ($existing) {
                    if (($existing['approval_status'] ?? 'approved') === 'pending') {
                        $errors[] = 'An account with this email is already registered and awaiting JDR Administrator approval.';
                    } else {
                        $errors[] = 'An account with this email address already exists. Please sign in instead.';
                    }
                } else {
                    $now = date('Y-m-d H:i:s');
                    $stmt = $db->prepare("
                        INSERT INTO users (role, full_name, email, password_hash, designation, department_id, department, phone, is_active, approval_status, created_at, updated_at)
                        VALUES (:role, :name, :email, :pass, :desig, :dept_id, :dept, :phone, 0, 'pending', :cat, :uat)
                    ");
                    $stmt->execute([
                        ':role'    => $formData['role'],
                        ':name'    => $formData['full_name'],
                        ':email'   => strtolower($formData['email']),
                        ':pass'    => password_hash($password, PASSWORD_DEFAULT),
                        ':desig'   => $formData['designation'] !== '' ? $formData['designation'] : null,
                        ':dept_id' => $selectedDept ? (int)$selectedDept['id'] : null,
                        ':dept'    => $selectedDept ? $selectedDept['name'] : null,
                        ':phone'   => $formData['phone'] !== '' ? $formData['phone'] : null,
                        ':cat'     => $now,
                        ':uat'     => $now,
                    ]);
                    $success = true;
                }
            } catch (Throwable $e) {
                $errors[] = 'Registration Error: ' . $e->getMessage();
            }
        }
    }
}

$csrfToken = get_csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Registration - <?= APP_NAME ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Source+Serif+4:wght@600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= base_url('assets/css/style.css') ?>?v=<?= @filemtime(BASE_PATH . '/assets/css/style.css') ?: APP_VERSION ?>">
</head>
<body class="arms-reg-body">

<header class="arms-reg-topbar">
    <div class="container">
        <div class="d-flex align-items-center justify-content-between gap-3">
            <a href="<?= base_url('login.php') ?>" class="arms-reg-topbar-brand">
                <span class="arms-reg-topbar-mark" aria-hidden="true">
                    <i class="bi bi-journal-text"></i>
                </span>
                <span class="arms-reg-topbar-title"><?= htmlspecialchars(APP_NAME) ?></span>
            </a>
            <a href="<?= base_url('login.php') ?>" class="arms-reg-topbar-link">
                <i class="bi bi-box-arrow-in-right"></i>
                <span>Sign In</span>
            </a>
        </div>
    </div>
</header>

<main class="arms-reg-main">
    <div class="container">
        <div class="arms-reg-card">
            <div class="row g-0 align-items-stretch">
                <!-- Left Institutional Panel -->
                <div class="col-lg-5 col-xl-4">
                    <aside class="arms-reg-aside">
                        <div>
                            <div class="arms-reg-crest" aria-hidden="true">
                                <svg width="28" height="28" viewBox="0 0 28 28" fill="none" xmlns="http://www.w3.org/2000/svg">
                                    <path d="M14 3L24 7.5V14C24 19.6 19.7 23.8 14 25.5C8.3 23.8 4 19.6 4 14V7.5L14 3Z" stroke="#dfc996" stroke-width="1.6" stroke-linejoin="round"/>
                                    <path d="M9.5 14.5C11.2 14.5 12.8 15.3 14 16.5C15.2 15.3 16.8 14.5 18.5 14.5" stroke="#dfc996" stroke-width="1.5" stroke-linecap="round"/>
                                    <path d="M14 9V19.5" stroke="#dfc996" stroke-width="1.5" stroke-linecap="round"/>
                                    <path d="M10.5 11.2L14 8.8L17.5 11.2" stroke="#dfc996" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                                </svg>
                            </div>

                            <h1 class="arms-reg-aside-title">Official Staff Registration</h1>
                            <div class="arms-reg-aside-meta">
                                Report Year <?= htmlspecialchars((string)$currentYearLabel) ?> &middot; Annual Reporting Cycle
                            </div>
                            <p class="arms-reg-aside-desc">
                                Request portal access to submit annual departmental reports, coordinate reporting modules, or review submissions prior to final compilation.
                            </p>

                            <hr class="arms-reg-divider-light">

                            <div class="arms-reg-aside-heading">Approval &amp; Access Workflow</div>
                            <ol class="arms-reg-steps">
                                <li class="arms-reg-step">
                                    <span class="arms-reg-step-num">01</span>
                                    <div>
                                        <div class="arms-reg-step-title">Submit Registration</div>
                                        <div class="arms-reg-step-text">Register as a Nodal Officer or HOD and select your department.</div>
                                    </div>
                                </li>
                                <li class="arms-reg-step">
                                    <span class="arms-reg-step-num">02</span>
                                    <div>
                                        <div class="arms-reg-step-title">JDR Verification</div>
                                        <div class="arms-reg-step-text">The JDR Administrator reviews your details and activates your account.</div>
                                    </div>
                                </li>
                                <li class="arms-reg-step">
                                    <span class="arms-reg-step-num">03</span>
                                    <div>
                                        <div class="arms-reg-step-title">Department Reporting</div>
                                        <div class="arms-reg-step-text">Sign in to complete assigned modules or review departmental submissions.</div>
                                    </div>
                                </li>
                            </ol>
                        </div>

                        <div>
                            <hr class="arms-reg-divider-light">
                            <div class="arms-reg-aside-heading">Role Summary</div>
                            <dl class="arms-reg-role-summary mb-0">
                                <div>
                                    <dt>Nodal Officer</dt>
                                    <dd>Prepares and submits annual report entries for assigned department modules.</dd>
                                </div>
                                <div>
                                    <dt>Head of Department (HOD)</dt>
                                    <dd>Reviews department submissions, adds revision remarks, or forwards to JDR.</dd>
                                </div>
                            </dl>
                        </div>
                    </aside>
                </div>

                <!-- Right Form / Confirmation Panel -->
                <div class="col-lg-7 col-xl-8">
                    <div class="arms-reg-form-panel">
                        <?php if ($success): ?>
                            <?php $registeredRoleLabel = get_role_label($formData['role']); ?>
                            <div class="text-center pt-2 pb-1">
                                <div class="arms-reg-success-icon" aria-hidden="true">
                                    <i class="bi bi-check-lg"></i>
                                </div>
                                <h2 class="arms-reg-form-title">Registration Request Submitted</h2>
                                <p class="arms-reg-form-subtitle mx-auto" style="max-width: 520px;">
                                    Thank you, <strong><?= htmlspecialchars($formData['full_name']) ?></strong>. Your account request has been recorded and forwarded to the JDR Administrator for verification.
                                </p>
                            </div>

                            <div class="arms-reg-tracker" aria-label="Approval status tracker">
                                <div class="arms-reg-tracker-step is-done">
                                    <div class="small fw-bold" style="color: #14532d;"><i class="bi bi-check-circle-fill me-1"></i>Submitted</div>
                                    <div class="text-muted" style="font-size: 0.78rem;">Request recorded</div>
                                </div>
                                <div class="arms-reg-tracker-step is-pending">
                                    <div class="small fw-bold" style="color: #854d0e;"><i class="bi bi-hourglass-split me-1"></i>JDR Approval</div>
                                    <div class="text-muted" style="font-size: 0.78rem;">Awaiting review</div>
                                </div>
                                <div class="arms-reg-tracker-step">
                                    <div class="small fw-semibold text-secondary"><i class="bi bi-lock me-1"></i>Portal Access</div>
                                    <div class="text-muted" style="font-size: 0.78rem;">Enabled on approval</div>
                                </div>
                            </div>

                            <dl class="arms-reg-summary-list">
                                <div class="arms-reg-summary-row">
                                    <dt>Applicant Name</dt>
                                    <dd><?= htmlspecialchars($formData['full_name']) ?></dd>
                                </div>
                                <div class="arms-reg-summary-row">
                                    <dt>Requested Role</dt>
                                    <dd><?= htmlspecialchars($registeredRoleLabel) ?></dd>
                                </div>
                                <div class="arms-reg-summary-row">
                                    <dt>Department</dt>
                                    <dd><?= htmlspecialchars($formData['department'] ?: 'Not specified') ?></dd>
                                </div>
                                <div class="arms-reg-summary-row">
                                    <dt>Email Address</dt>
                                    <dd><?= htmlspecialchars($formData['email']) ?></dd>
                                </div>
                                <div class="arms-reg-summary-row">
                                    <dt>Account Status</dt>
                                    <dd style="color: #854d0e;">Pending JDR Approval</dd>
                                </div>
                            </dl>

                            <div class="arms-reg-notice mt-0">
                                <i class="bi bi-info-circle flex-shrink-0 mt-1" style="color: #14532d;"></i>
                                <div>
                                    Once approved by the JDR Administrator, you can sign in using <strong><?= htmlspecialchars($formData['email']) ?></strong>
                                    <?php if ($formData['role'] === ROLE_HOD): ?>
                                        to review, return for revision, or approve &amp; forward submissions from Nodal Officers in your department.
                                    <?php else: ?>
                                        to fill out and submit the annual reporting modules assigned to your department for your HOD's review.
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="d-grid d-sm-flex justify-content-sm-center gap-2 pt-1">
                                <a href="<?= base_url('login.php') ?>" class="arms-reg-submit px-4" style="width: auto; min-width: 220px; text-decoration: none;">
                                    <i class="bi bi-arrow-left"></i>
                                    <span>Return to Sign In</span>
                                </a>
                            </div>
                        <?php else: ?>
                            <div class="mb-2">
                                <h2 class="arms-reg-form-title">Create Account</h2>
                                <p class="arms-reg-form-subtitle">Complete your institutional details below to request access for your department.</p>
                            </div>

                            <?php if (!empty($errors)): ?>
                                <div class="arms-reg-error-box d-flex align-items-start gap-2 mt-3" role="alert">
                                    <i class="bi bi-exclamation-triangle-fill flex-shrink-0 mt-1"></i>
                                    <div>
                                        <div class="fw-semibold">Please correct the following details:</div>
                                        <ul class="mb-0 ps-3 mt-1">
                                            <?php foreach ($errors as $err): ?>
                                                <li><?= htmlspecialchars($err) ?></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <form id="register-form" action="<?= base_url('register.php') ?>" method="POST" novalidate>
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

                                <!-- Section 1: Account Role -->
                                <div class="arms-reg-section-title">
                                    <span class="arms-reg-section-num">01</span>
                                    <span>Account Role</span>
                                </div>
                                <div class="row g-3" role="radiogroup" aria-label="Select account role">
                                    <div class="col-sm-6">
                                        <input type="radio" class="arms-role-input" name="role" id="role-nodal" value="NODAL_OFFICER" <?= ($formData['role'] === ROLE_NODAL) ? 'checked' : '' ?> required>
                                        <label class="arms-role-card" for="role-nodal">
                                            <span class="arms-role-icon" aria-hidden="true">
                                                <i class="bi bi-person-workspace"></i>
                                            </span>
                                            <span class="arms-role-content">
                                                <span class="arms-role-title d-block">Nodal Officer</span>
                                                <span class="arms-role-desc d-block">Fill &amp; submit department modules for HOD review</span>
                                            </span>
                                            <span class="arms-role-check" aria-hidden="true">
                                                <i class="bi bi-check"></i>
                                            </span>
                                        </label>
                                    </div>
                                    <div class="col-sm-6">
                                        <input type="radio" class="arms-role-input" name="role" id="role-hod" value="HOD" <?= ($formData['role'] === ROLE_HOD) ? 'checked' : '' ?> required>
                                        <label class="arms-role-card" for="role-hod">
                                            <span class="arms-role-icon" aria-hidden="true">
                                                <i class="bi bi-person-badge"></i>
                                            </span>
                                            <span class="arms-role-content">
                                                <span class="arms-role-title d-block">HOD (Dept Head)</span>
                                                <span class="arms-role-desc d-block">Review, return with remarks, or forward to JDR</span>
                                            </span>
                                            <span class="arms-role-check" aria-hidden="true">
                                                <i class="bi bi-check"></i>
                                            </span>
                                        </label>
                                    </div>
                                </div>

                                <!-- Section 2: Personal & Department Details -->
                                <div class="arms-reg-section-title">
                                    <span class="arms-reg-section-num">02</span>
                                    <span>Personal &amp; Department Details</span>
                                </div>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label for="reg-name" class="form-label arms-reg-label">Full Name <span class="text-danger">*</span></label>
                                        <div class="arms-reg-input-wrap">
                                            <i class="bi bi-person arms-reg-input-icon" aria-hidden="true"></i>
                                            <input type="text" class="form-control" id="reg-name" name="full_name" value="<?= htmlspecialchars($formData['full_name']) ?>" placeholder="e.g. Dr. Meera Nair" autocomplete="name" required>
                                        </div>
                                    </div>

                                    <div class="col-md-6">
                                        <label for="reg-email" class="form-label arms-reg-label">Official Email Address <span class="text-danger">*</span></label>
                                        <div class="arms-reg-input-wrap">
                                            <i class="bi bi-envelope arms-reg-input-icon" aria-hidden="true"></i>
                                            <input type="email" class="form-control" id="reg-email" name="email" value="<?= htmlspecialchars($formData['email']) ?>" placeholder="e.g. meera@iast.ac.in" autocomplete="email" required>
                                        </div>
                                    </div>

                                    <div class="col-12">
                                        <label for="reg-department" class="form-label arms-reg-label">Department <span class="text-danger">*</span></label>
                                        <div class="arms-reg-input-wrap">
                                            <i class="bi bi-building arms-reg-input-icon" aria-hidden="true"></i>
                                            <select class="form-select" id="reg-department" name="department_id" required>
                                                <option value="">Select your department</option>
                                                <?php foreach ($activeDepts as $dept): ?>
                                                    <option value="<?= (int)$dept['id'] ?>" <?= ((int)$formData['department_id'] === (int)$dept['id']) ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($dept['name']) ?> (<?= htmlspecialchars($dept['code']) ?>)
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="form-text text-muted mt-1" style="font-size: 0.78rem;">
                                            Your account will be mapped to this department's reporting modules and HOD review workflow.
                                        </div>
                                    </div>

                                    <div class="col-md-6">
                                        <label for="reg-designation" class="form-label arms-reg-label">Designation / Title</label>
                                        <div class="arms-reg-input-wrap">
                                            <i class="bi bi-briefcase arms-reg-input-icon" aria-hidden="true"></i>
                                            <input type="text" class="form-control" id="reg-designation" name="designation" value="<?= htmlspecialchars($formData['designation']) ?>" placeholder="e.g. Principal Scientist" autocomplete="organization-title">
                                        </div>
                                    </div>

                                    <div class="col-md-6">
                                        <label for="reg-phone" class="form-label arms-reg-label">Phone Number</label>
                                        <div class="arms-reg-input-wrap">
                                            <i class="bi bi-telephone arms-reg-input-icon" aria-hidden="true"></i>
                                            <input type="tel" class="form-control" id="reg-phone" name="phone" value="<?= htmlspecialchars($formData['phone']) ?>" placeholder="e.g. +91 98765 43210" autocomplete="tel">
                                        </div>
                                    </div>
                                </div>

                                <!-- Section 3: Account Security -->
                                <div class="arms-reg-section-title">
                                    <span class="arms-reg-section-num">03</span>
                                    <span>Account Security</span>
                                </div>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label for="reg-password" class="form-label arms-reg-label">Password <span class="text-danger">*</span></label>
                                        <div class="arms-reg-input-wrap has-toggle">
                                            <i class="bi bi-lock arms-reg-input-icon" aria-hidden="true"></i>
                                            <input type="password" class="form-control" id="reg-password" name="password" placeholder="Minimum 6 characters" minlength="6" autocomplete="new-password" required>
                                            <button type="button" class="arms-reg-pw-toggle" data-toggle-target="reg-password" aria-label="Show password">
                                                <i class="bi bi-eye"></i>
                                            </button>
                                        </div>
                                        <div class="arms-pw-meter" id="pw-meter" data-level="0" aria-hidden="true">
                                            <span class="arms-pw-bar"></span>
                                            <span class="arms-pw-bar"></span>
                                            <span class="arms-pw-bar"></span>
                                            <span class="arms-pw-bar"></span>
                                        </div>
                                        <div class="form-text mt-1" id="pw-strength-text" style="font-size: 0.78rem; color: #526159;">
                                            Minimum 6 characters recommended with numbers or symbols.
                                        </div>
                                    </div>

                                    <div class="col-md-6">
                                        <label for="reg-confirm" class="form-label arms-reg-label">Confirm Password <span class="text-danger">*</span></label>
                                        <div class="arms-reg-input-wrap has-toggle">
                                            <i class="bi bi-shield-lock arms-reg-input-icon" aria-hidden="true"></i>
                                            <input type="password" class="form-control" id="reg-confirm" name="confirm_password" placeholder="Re-enter password" minlength="6" autocomplete="new-password" required>
                                            <button type="button" class="arms-reg-pw-toggle" data-toggle-target="reg-confirm" aria-label="Show confirm password">
                                                <i class="bi bi-eye"></i>
                                            </button>
                                        </div>
                                        <div class="form-text mt-2" id="pw-match-text" style="font-size: 0.78rem; color: #526159;" aria-live="polite">
                                            Re-type your password to confirm.
                                        </div>
                                    </div>
                                </div>

                                <div class="arms-reg-notice">
                                    <i class="bi bi-shield-check flex-shrink-0 mt-1" style="color: #14532d; font-size: 1rem;"></i>
                                    <div>
                                        All <strong>Nodal Officer</strong> and <strong>HOD</strong> registrations require approval by the <strong>JDR Administrator</strong> before sign-in access is activated.
                                    </div>
                                </div>

                                <button type="submit" class="arms-reg-submit">
                                    <i class="bi bi-check2-circle"></i>
                                    <span>Submit Registration Request</span>
                                </button>
                            </form>

                            <div class="text-center mt-3 pt-1">
                                <span class="text-muted small">Already have an approved account?</span>
                                <a href="<?= base_url('login.php') ?>" class="small fw-semibold text-decoration-none ms-1" style="color: #14532d;">
                                    Sign In
                                </a>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>

<footer class="arms-reg-footer">
    <div class="container">
        &copy; <?= date('Y') ?> <?= htmlspecialchars(APP_NAME) ?> &middot; Institutional Reporting Portal
    </div>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function () {
    'use strict';

    // Password visibility toggle buttons
    document.querySelectorAll('.arms-reg-pw-toggle').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var targetId = btn.getAttribute('data-toggle-target');
            var input = document.getElementById(targetId);
            if (!input) return;
            var isPassword = input.type === 'password';
            input.type = isPassword ? 'text' : 'password';
            btn.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
            var icon = btn.querySelector('i');
            if (icon) {
                icon.className = isPassword ? 'bi bi-eye-slash' : 'bi bi-eye';
            }
        });
    });

    // Live password strength & confirmation match feedback
    var pwInput = document.getElementById('reg-password');
    var confirmInput = document.getElementById('reg-confirm');
    var meter = document.getElementById('pw-meter');
    var strengthText = document.getElementById('pw-strength-text');
    var matchText = document.getElementById('pw-match-text');

    function updateStrength() {
        if (!pwInput || !meter || !strengthText) return;
        var val = pwInput.value || '';
        if (!val) {
            meter.setAttribute('data-level', '0');
            strengthText.textContent = 'Minimum 6 characters recommended with numbers or symbols.';
            strengthText.style.color = '#526159';
            return;
        }
        var score = 0;
        if (val.length >= 6) score++;
        if (val.length >= 10) score++;
        if (/[A-Z]/.test(val) && /[a-z]/.test(val)) score++;
        if (/\d/.test(val) || /[^A-Za-z0-9]/.test(val)) score++;
        if (score === 0) score = 1;

        var labels = ['', 'Weak — use at least 6 characters', 'Fair — add mixed case or numbers', 'Good password strength', 'Strong password'];
        var colors = ['', '#b91c1c', '#b45309', '#1d4ed8', '#15803d'];
        meter.setAttribute('data-level', String(score));
        strengthText.textContent = labels[score];
        strengthText.style.color = colors[score];
    }

    function updateMatch() {
        if (!pwInput || !confirmInput || !matchText) return;
        var pw = pwInput.value || '';
        var cf = confirmInput.value || '';
        if (!cf) {
            matchText.textContent = 'Re-type your password to confirm.';
            matchText.style.color = '#526159';
            confirmInput.classList.remove('is-valid', 'is-invalid');
            return;
        }
        if (pw === cf) {
            matchText.textContent = 'Passwords match.';
            matchText.style.color = '#15803d';
            confirmInput.classList.add('is-valid');
            confirmInput.classList.remove('is-invalid');
        } else {
            matchText.textContent = 'Passwords do not match.';
            matchText.style.color = '#b91c1c';
            confirmInput.classList.add('is-invalid');
            confirmInput.classList.remove('is-valid');
        }
    }

    if (pwInput) {
        pwInput.addEventListener('input', function () {
            updateStrength();
            updateMatch();
        });
    }
    if (confirmInput) {
        confirmInput.addEventListener('input', updateMatch);
    }

    // Subtle client-side validation highlight before submit
    var form = document.getElementById('register-form');
    if (form) {
        form.addEventListener('submit', function (e) {
            var firstInvalid = null;
            var requiredFields = form.querySelectorAll('input[required]:not([type="radio"]), select[required]');
            requiredFields.forEach(function (field) {
                var empty = !field.value || !field.value.trim();
                var badEmail = field.type === 'email' && !empty && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(field.value.trim());
                var shortPw = field.type === 'password' && !empty && field.value.length < 6;
                if (empty || badEmail || shortPw) {
                    field.classList.add('is-invalid');
                    if (!firstInvalid) firstInvalid = field;
                } else if (field.id !== 'reg-confirm') {
                    field.classList.remove('is-invalid');
                }
            });

            if (pwInput && confirmInput && pwInput.value !== confirmInput.value) {
                confirmInput.classList.add('is-invalid');
                if (!firstInvalid) firstInvalid = confirmInput;
            }

            if (firstInvalid) {
                e.preventDefault();
                firstInvalid.focus();
            }
        });

        form.querySelectorAll('input, select').forEach(function (el) {
            el.addEventListener('input', function () {
                if (el.id !== 'reg-confirm') {
                    el.classList.remove('is-invalid');
                }
            });
            el.addEventListener('change', function () {
                el.classList.remove('is-invalid');
            });
        });
    }
})();
</script>
</body>
</html>
