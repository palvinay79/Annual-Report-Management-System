<?php
/**
 * My Profile Page (All Authenticated Users & JDR Admin)
 * Allows users and admins to update their personal profile details and change password.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_login();
$db = getDb();
$currentUser = get_current_user_data();
$isAdmin = is_admin();

$msg = $_GET['msg'] ?? null;
$error = $_GET['error'] ?? null;

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = 'Security validation failed. Please refresh the page and try again.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'update_profile') {
            $fullName     = trim($_POST['full_name'] ?? '');
            $email        = trim($_POST['email'] ?? '');
            $designation  = trim($_POST['designation'] ?? '');
            $departmentId = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
            $phone        = trim($_POST['phone'] ?? '');

            $selectedDept = ($isAdmin && $departmentId) ? get_department_by_id($departmentId) : null;

            if ($fullName === '' || $email === '') {
                $error = 'Full Name and Email Address are required.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Please enter a valid email address.';
            } else {
                try {
                    // Check email uniqueness excluding current user
                    $chk = $db->prepare("SELECT id FROM users WHERE LOWER(email) = LOWER(:email) AND id != :uid LIMIT 1");
                    $chk->execute([':email' => $email, ':uid' => $currentUser['id']]);
                    if ($chk->fetch()) {
                        $error = 'Another account is already using that email address.';
                    } else {
                        $now = date('Y-m-d H:i:s');
                        if ($isAdmin) {
                            $stmt = $db->prepare("
                                UPDATE users
                                SET full_name = :name,
                                    email = :email,
                                    designation = :desig,
                                    department_id = :dept_id,
                                    department = :dept,
                                    phone = :phone,
                                    updated_at = :uat
                                WHERE id = :uid
                            ");
                            $stmt->execute([
                                ':name'    => $fullName,
                                ':email'   => strtolower($email),
                                ':desig'   => $designation !== '' ? $designation : null,
                                ':dept_id' => $selectedDept ? (int)$selectedDept['id'] : null,
                                ':dept'    => $selectedDept ? $selectedDept['name'] : null,
                                ':phone'   => $phone !== '' ? $phone : null,
                                ':uat'     => $now,
                                ':uid'     => $currentUser['id'],
                            ]);
                        } else {
                            // Standard users cannot reassign their own department to bypass module access control
                            $stmt = $db->prepare("
                                UPDATE users
                                SET full_name = :name,
                                    email = :email,
                                    designation = :desig,
                                    phone = :phone,
                                    updated_at = :uat
                                WHERE id = :uid
                            ");
                            $stmt->execute([
                                ':name'  => $fullName,
                                ':email' => strtolower($email),
                                ':desig' => $designation !== '' ? $designation : null,
                                ':phone' => $phone !== '' ? $phone : null,
                                ':uat'   => $now,
                                ':uid'   => $currentUser['id'],
                            ]);
                        }

                        $currentUser = get_current_user_data(true);
                        redirect('profile.php?msg=' . urlencode('Your profile has been updated successfully.'));
                    }
                } catch (Throwable $e) {
                    $error = 'Failed to update profile: ' . $e->getMessage();
                }
            }
        } elseif ($action === 'change_password') {
            $currentPassword = $_POST['current_password'] ?? '';
            $newPassword     = $_POST['new_password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';

            if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
                $error = 'All password fields are required.';
            } elseif (strlen($newPassword) < 6) {
                $error = 'New password must be at least 6 characters long.';
            } elseif ($newPassword !== $confirmPassword) {
                $error = 'New password and confirmation do not match.';
            } else {
                $stmtU = $db->prepare("SELECT * FROM users WHERE id = :uid LIMIT 1");
                $stmtU->execute([':uid' => $currentUser['id']]);
                $userRow = $stmtU->fetch();

                if (!$userRow || !verify_user_password($currentPassword, $userRow)) {
                    $error = 'Current password is incorrect.';
                } else {
                    $now = date('Y-m-d H:i:s');
                    $upd = $db->prepare("UPDATE users SET password_hash = :hash, updated_at = :uat WHERE id = :uid");
                    $upd->execute([
                        ':hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                        ':uat'  => $now,
                        ':uid'  => $currentUser['id'],
                    ]);
                    redirect('profile.php?msg=' . urlencode('Your password has been changed successfully.'));
                }
            }
        }
    }
}

// Fetch fresh record and stats for profile card
$stmtFresh = $db->prepare("SELECT * FROM users WHERE id = :uid LIMIT 1");
$stmtFresh->execute([':uid' => $currentUser['id']]);
$profile = $stmtFresh->fetch();
$profileDept = !empty($profile['department_id']) ? get_department_by_id((int)$profile['department_id']) : null;
$activeDepts = get_all_departments(true);

$assignedCount = 0;
$subCount = 0;
if ($profile) {
    if (!empty($profile['department_id'])) {
        $stmtAc = $db->prepare("SELECT COUNT(*) FROM department_module_assignments WHERE department_id = :did");
        $stmtAc->execute([':did' => (int)$profile['department_id']]);
        $assignedCount = (int)$stmtAc->fetchColumn();
    }

    $stmtSc = $db->prepare("SELECT COUNT(*) FROM form_submissions WHERE user_id = :uid");
    $stmtSc->execute([':uid' => $profile['id']]);
    $subCount = (int)$stmtSc->fetchColumn();
}

$initials = 'U';
if (!empty($profile['full_name'])) {
    $parts = preg_split('/\s+/', trim($profile['full_name']));
    $initials = strtoupper(substr($parts[0], 0, 1) . (isset($parts[1]) ? substr($parts[1], 0, 1) : ''));
}

$csrfToken = get_csrf_token();
include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom">
        <div>
            <h2 class="fw-bold mb-1">My Profile</h2>
            <p class="text-muted mb-0">Manage your personal account details, contact information, and password.</p>
        </div>
        <div class="d-flex gap-2">
            <?php if ($isAdmin): ?>
                <a href="<?= base_url('users.php') ?>" class="btn btn-outline-primary btn-sm">
                    <i class="bi bi-people-fill me-1"></i> Manage All Users
                </a>
            <?php endif; ?>
            <a href="<?= base_url('dashboard.php') ?>" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-arrow-left me-1"></i> Back to Dashboard
            </a>
        </div>
    </div>

    <?php if ($msg): ?>
        <div class="alert alert-success alert-dismissible fade show shadow-sm" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($msg) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-danger alert-dismissible fade show shadow-sm" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($error) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- Profile Overview Card -->
        <div class="col-lg-4">
            <div class="card border-0 shadow-sm rounded-3 overflow-hidden">
                <div class="p-4 text-center text-white" style="background: linear-gradient(135deg, #0f172a 0%, #1e3a8a 100%);">
                    <div class="mx-auto mb-3 d-flex align-items-center justify-content-center rounded-circle fw-bold fs-2 text-white shadow"
                         style="width: 78px; height: 78px; background: rgba(255,255,255,0.16); border: 2px solid rgba(255,255,255,0.3);">
                        <?= htmlspecialchars($initials) ?>
                    </div>
                    <h5 class="fw-bold mb-1"><?= htmlspecialchars($profile['full_name'] ?? '') ?></h5>
                    <p class="text-white-50 small mb-2"><?= htmlspecialchars($profile['designation'] ?: get_role_label($profile['role'] ?? ROLE_NODAL)) ?></p>
                    <?php if ($isAdmin): ?>
                        <span class="badge bg-danger bg-opacity-75 text-white"><i class="bi bi-shield-fill me-1"></i>Administrator</span>
                    <?php elseif (($profile['role'] ?? '') === ROLE_JDR): ?>
                        <span class="badge bg-warning text-dark"><i class="bi bi-patch-check-fill me-1"></i>JDR Incharge</span>
                    <?php elseif (($profile['role'] ?? '') === ROLE_HOD): ?>
                        <span class="badge bg-info bg-opacity-75 text-white"><i class="bi bi-person-badge-fill me-1"></i>HOD / Incharge</span>
                    <?php else: ?>
                        <span class="badge bg-primary bg-opacity-75 text-white"><i class="bi bi-person-workspace me-1"></i>Nodal Officer</span>
                    <?php endif; ?>
                </div>

                <div class="card-body p-4">
                    <ul class="list-unstyled mb-0 small">
                        <li class="d-flex justify-content-between py-2 border-bottom">
                            <span class="text-muted"><i class="bi bi-envelope me-2"></i>Email</span>
                            <span class="fw-semibold text-dark text-break ms-2"><?= htmlspecialchars($profile['email'] ?? '') ?></span>
                        </li>
                        <li class="d-flex justify-content-between py-2 border-bottom">
                            <span class="text-muted"><i class="bi bi-building me-2"></i>Department</span>
                            <span class="fw-semibold text-dark"><?= htmlspecialchars($profileDept['name'] ?? ($profile['department'] ?: '—')) ?></span>
                        </li>
                        <li class="d-flex justify-content-between py-2 border-bottom">
                            <span class="text-muted"><i class="bi bi-telephone me-2"></i>Phone</span>
                            <span class="fw-semibold text-dark"><?= htmlspecialchars($profile['phone'] ?: '—') ?></span>
                        </li>
                        <li class="d-flex justify-content-between py-2 border-bottom">
                            <span class="text-muted"><i class="bi bi-check2-circle me-2"></i>Account Status</span>
                            <span class="badge bg-success-subtle text-success border border-success border-opacity-25">Approved &amp; Active</span>
                        </li>
                        <li class="d-flex justify-content-between py-2 border-bottom">
                            <span class="text-muted"><i class="bi bi-boxes me-2"></i>Department Modules</span>
                            <span class="fw-semibold text-primary"><?= $assignedCount ?></span>
                        </li>
                        <li class="d-flex justify-content-between py-2 border-bottom">
                            <span class="text-muted"><i class="bi bi-inbox me-2"></i>Form Submissions</span>
                            <span class="fw-semibold text-dark"><?= $subCount ?></span>
                        </li>
                        <li class="d-flex justify-content-between pt-2">
                            <span class="text-muted"><i class="bi bi-calendar3 me-2"></i>Member Since</span>
                            <span class="text-dark"><?= format_date($profile['created_at'] ?? null) ?></span>
                        </li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Edit Details & Change Password -->
        <div class="col-lg-8">
            <div class="card border-0 shadow-sm rounded-3 mb-4">
                <div class="card-header bg-white py-3">
                    <h6 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-person-lines-fill text-primary me-2"></i>Update Profile Information
                    </h6>
                </div>
                <div class="card-body p-4">
                    <form action="<?= base_url('profile.php') ?>" method="POST">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="update_profile">

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="prof-name" class="form-label fw-semibold">Full Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="prof-name" name="full_name"
                                       value="<?= htmlspecialchars($_POST['full_name'] ?? $profile['full_name'] ?? '') ?>" required>
                            </div>

                            <div class="col-md-6">
                                <label for="prof-email" class="form-label fw-semibold">Email Address <span class="text-danger">*</span></label>
                                <input type="email" class="form-control" id="prof-email" name="email"
                                       value="<?= htmlspecialchars($_POST['email'] ?? $profile['email'] ?? '') ?>" required>
                            </div>

                            <div class="col-md-6">
                                <label for="prof-designation" class="form-label fw-semibold">Designation / Role Title</label>
                                <input type="text" class="form-control" id="prof-designation" name="designation"
                                       value="<?= htmlspecialchars($_POST['designation'] ?? $profile['designation'] ?? '') ?>"
                                       placeholder="e.g. Associate Professor">
                            </div>

                            <div class="col-md-6">
                                <label for="prof-department" class="form-label fw-semibold">Department</label>
                                <?php if ($isAdmin): ?>
                                    <?php $curProfDept = isset($_POST['department_id']) ? (int)$_POST['department_id'] : (int)($profile['department_id'] ?? 0); ?>
                                    <select class="form-select" id="prof-department" name="department_id">
                                        <option value="">-- Select Department --</option>
                                        <?php foreach ($activeDepts as $d): ?>
                                            <option value="<?= (int)$d['id'] ?>" <?= ($curProfDept === (int)$d['id']) ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($d['name']) ?> (<?= htmlspecialchars($d['code']) ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php else: ?>
                                    <?php
                                        $deptReadOnly = $profileDept
                                            ? $profileDept['name']
                                            : ($profile['department'] ?: 'Unassigned');
                                    ?>
                                    <input type="text" class="form-control bg-light" id="prof-department" value="<?= htmlspecialchars($deptReadOnly) ?>" disabled>
                                    <div class="form-text">Department membership determines your accessible modules. Contact Admin to update.</div>
                                <?php endif; ?>
                            </div>

                            <div class="col-md-6">
                                <label for="prof-phone" class="form-label fw-semibold">Phone Number</label>
                                <input type="text" class="form-control" id="prof-phone" name="phone"
                                       value="<?= htmlspecialchars($_POST['phone'] ?? $profile['phone'] ?? '') ?>"
                                       placeholder="e.g. +91 98765 43210">
                            </div>
                        </div>

                        <div class="mt-4 d-flex justify-content-end">
                            <button type="submit" class="btn btn-primary fw-semibold px-4">
                                <i class="bi bi-save-fill me-1"></i> Save Profile Changes
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card border-0 shadow-sm rounded-3">
                <div class="card-header bg-white py-3">
                    <h6 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-shield-lock-fill text-warning me-2"></i>Change Password
                    </h6>
                </div>
                <div class="card-body p-4">
                    <form action="<?= base_url('profile.php') ?>" method="POST">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="change_password">

                        <div class="row g-3">
                            <div class="col-12">
                                <label for="cur-pass" class="form-label fw-semibold">Current Password <span class="text-danger">*</span></label>
                                <input type="password" class="form-control" id="cur-pass" name="current_password" required>
                            </div>
                            <div class="col-md-6">
                                <label for="new-pass" class="form-label fw-semibold">New Password <span class="text-danger">*</span></label>
                                <input type="password" class="form-control" id="new-pass" name="new_password" minlength="6" placeholder="Minimum 6 characters" required>
                            </div>
                            <div class="col-md-6">
                                <label for="conf-pass" class="form-label fw-semibold">Confirm New Password <span class="text-danger">*</span></label>
                                <input type="password" class="form-control" id="conf-pass" name="confirm_password" minlength="6" required>
                            </div>
                        </div>

                        <div class="mt-4 d-flex justify-content-end">
                            <button type="submit" class="btn btn-outline-dark fw-semibold px-4">
                                <i class="bi bi-key-fill me-1"></i> Update Password
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
