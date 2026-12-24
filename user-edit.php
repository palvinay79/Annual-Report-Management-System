<?php
/**
 * Admin Edit User Profile Page (JDR Admin Only)
 * Allows JDR Administrator to update the profile of himself and any user in the portal.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_admin();
$db = getDb();
$currentUser = get_current_user_data();

$targetId = isset($_GET['id']) ? (int)$_GET['id'] : (int)$currentUser['id'];
if ($targetId <= 0) {
    redirect('users.php?error=' . urlencode('Invalid user selected.'));
}

$stmtTarget = $db->prepare("SELECT * FROM users WHERE id = :id LIMIT 1");
$stmtTarget->execute([':id' => $targetId]);
$targetUser = $stmtTarget->fetch();

if (!$targetUser) {
    redirect('users.php?error=' . urlencode('User account not found.'));
}

$isEditingSelf = ((int)$targetUser['id'] === (int)$currentUser['id']);
$msg = $_GET['msg'] ?? null;
$error = $_GET['error'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = 'Security validation failed. Please refresh the page and try again.';
    } else {
        $fullName       = trim($_POST['full_name'] ?? '');
        $email          = trim($_POST['email'] ?? '');
        $designation    = trim($_POST['designation'] ?? '');
        $departmentId   = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
        $phone          = trim($_POST['phone'] ?? '');
        $role           = trim($_POST['role'] ?? $targetUser['role']);
        $approvalStatus = trim($_POST['approval_status'] ?? ($targetUser['approval_status'] ?? 'approved'));
        $isActive       = isset($_POST['is_active']) ? 1 : 0;
        $newPassword    = $_POST['new_password'] ?? '';
        $confirmPass    = $_POST['confirm_password'] ?? '';

        $selectedDept = $departmentId ? get_department_by_id($departmentId) : null;
        $departmentName = $selectedDept ? $selectedDept['name'] : null;

        // Prevent admin from locking themselves out of admin privileges
        if ($isEditingSelf) {
            $role           = ROLE_ADMIN;
            $approvalStatus = 'approved';
            $isActive       = 1;
        } else {
            $role = strtoupper($role);
            if ($role === ROLE_USER) {
                $role = ROLE_NODAL;
            }
            if (!in_array($role, [ROLE_ADMIN, ROLE_DIRECTOR, ROLE_JDR, ROLE_HOD, ROLE_NODAL], true)) {
                $role = ROLE_NODAL;
            }
            if ($role === ROLE_DIRECTOR) {
                $existingDir = get_director_user();
                if ($existingDir && (int)$existingDir['id'] !== $targetId) {
                    $error = 'Only one Director account is allowed in the portal (' . $existingDir['full_name'] . ' already holds this role).';
                }
            }
            if (!in_array($approvalStatus, ['pending', 'approved', 'rejected'], true)) {
                $approvalStatus = 'approved';
            }
            // Keep is_active aligned if rejected/pending
            if ($approvalStatus !== 'approved') {
                $isActive = 0;
            }
        }

        if (!empty($error)) {
            // Preserve validation error from single-director check
        } elseif ($fullName === '' || $email === '') {
            $error = 'Full Name and Email Address are required.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } elseif (in_array($role, [ROLE_HOD, ROLE_NODAL], true) && !$selectedDept) {
            $error = 'Please select a Department for Nodal Officers and HOD / Incharge accounts.';
        } elseif ($newPassword !== '' && strlen($newPassword) < 6) {
            $error = 'New password must be at least 6 characters long.';
        } elseif ($newPassword !== '' && $newPassword !== $confirmPass) {
            $error = 'New password and Confirm Password do not match.';
        } else {
            try {
                $chk = $db->prepare("SELECT id FROM users WHERE LOWER(email) = LOWER(:email) AND id != :uid LIMIT 1");
                $chk->execute([':email' => $email, ':uid' => $targetId]);
                if ($chk->fetch()) {
                    $error = 'Another user is already registered with that email address.';
                } else {
                    $now = date('Y-m-d H:i:s');
                    $approvedBy = $targetUser['approved_by'] ?? null;
                    $approvedAt = $targetUser['approved_at'] ?? null;
                    if ($approvalStatus === 'approved' && ($targetUser['approval_status'] ?? 'approved') !== 'approved') {
                        $approvedBy = $currentUser['id'];
                        $approvedAt = $now;
                    }

                    $sql = "
                        UPDATE users
                        SET full_name = :name,
                            email = :email,
                            designation = :desig,
                            department_id = :dept_id,
                            department = :dept,
                            phone = :phone,
                            role = :role,
                            approval_status = :app_status,
                            is_active = :active,
                            approved_by = :app_by,
                            approved_at = :app_at,
                            updated_at = :uat
                    ";
                    $params = [
                        ':name'       => $fullName,
                        ':email'      => strtolower($email),
                        ':desig'      => $designation !== '' ? $designation : null,
                        ':dept_id'    => $selectedDept ? (int)$selectedDept['id'] : null,
                        ':dept'       => $departmentName,
                        ':phone'      => $phone !== '' ? $phone : null,
                        ':role'       => $role,
                        ':app_status' => $approvalStatus,
                        ':active'     => $isActive,
                        ':app_by'     => $approvedBy,
                        ':app_at'     => $approvedAt,
                        ':uat'        => $now,
                        ':uid'        => $targetId,
                    ];

                    if ($newPassword !== '') {
                        $sql .= ", password_hash = :pass";
                        $params[':pass'] = password_hash($newPassword, PASSWORD_DEFAULT);
                    }

                    $sql .= " WHERE id = :uid";
                    $stmt = $db->prepare($sql);
                    $stmt->execute($params);

                    if ($isEditingSelf) {
                        get_current_user_data(true);
                    }

                    redirect("user-edit.php?id={$targetId}&msg=" . urlencode('User profile updated successfully.'));
                }
            } catch (Throwable $e) {
                $error = 'Error updating user profile: ' . $e->getMessage();
            }
        }
    }
}

// Re-fetch user & stats
$stmtTarget->execute([':id' => $targetId]);
$targetUser = $stmtTarget->fetch();
$targetDept = !empty($targetUser['department_id']) ? get_department_by_id((int)$targetUser['department_id']) : null;
$allDepts = get_all_departments(false);

$assignedCount = 0;
if (!empty($targetUser['department_id'])) {
    $stmtAssigned = $db->prepare("SELECT COUNT(*) FROM department_module_assignments WHERE department_id = :did");
    $stmtAssigned->execute([':did' => (int)$targetUser['department_id']]);
    $assignedCount = (int)$stmtAssigned->fetchColumn();
}

$stmtSubs = $db->prepare("SELECT COUNT(*) FROM form_submissions WHERE user_id = :uid");
$stmtSubs->execute([':uid' => $targetId]);
$subCount = (int)$stmtSubs->fetchColumn();

$csrfToken = get_csrf_token();
include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom">
        <div>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-1 small">
                    <li class="breadcrumb-item"><a href="<?= base_url('users.php') ?>">Users Management</a></li>
                    <li class="breadcrumb-item active"><?= htmlspecialchars($targetUser['full_name']) ?></li>
                </ol>
            </nav>
            <h2 class="fw-bold mb-0">
                <?= $isEditingSelf ? 'Edit My Admin Profile' : 'Edit User Profile' ?>
            </h2>
        </div>
        <div class="d-flex gap-2">
            <?php if (!empty($targetUser['department_id'])): ?>
                <a href="<?= base_url('assignments.php?department_id=' . (int)$targetUser['department_id']) ?>" class="btn btn-outline-primary btn-sm">
                    <i class="bi bi-building-check me-1"></i> Dept Modules (<?= $assignedCount ?>)
                </a>
            <?php endif; ?>
            <a href="<?= base_url('users.php') ?>" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-arrow-left me-1"></i> Back to Users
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
        <div class="col-lg-8">
            <div class="card border-0 shadow-sm rounded-3">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-person-gear text-primary me-2"></i>Profile, Role &amp; Approval Settings
                    </h6>
                    <?php if ($isEditingSelf): ?>
                        <span class="badge bg-info-subtle text-info-emphasis border border-info border-opacity-25">Editing Own Account</span>
                    <?php endif; ?>
                </div>
                <div class="card-body p-4">
                    <form action="<?= base_url('user-edit.php?id=' . $targetId) ?>" method="POST">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Full Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="full_name"
                                       value="<?= htmlspecialchars($_POST['full_name'] ?? $targetUser['full_name']) ?>" required>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Email Address <span class="text-danger">*</span></label>
                                <input type="email" class="form-control" name="email"
                                       value="<?= htmlspecialchars($_POST['email'] ?? $targetUser['email']) ?>" required>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Designation / Title</label>
                                <input type="text" class="form-control" name="designation"
                                       value="<?= htmlspecialchars($_POST['designation'] ?? ($targetUser['designation'] ?? '')) ?>"
                                       placeholder="e.g. Associate Professor">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Department <span class="text-danger" id="edit-user-dept-req" style="display:<?= (!$isEditingSelf && in_array(strtoupper($_POST['role'] ?? ($targetUser['role'] ?? ROLE_NODAL)), [ROLE_HOD, ROLE_NODAL, ROLE_USER], true)) ? 'inline' : 'none' ?>;">*</span></label>
                                <?php
                                    $curDeptId = isset($_POST['department_id']) ? (int)$_POST['department_id'] : (int)($targetUser['department_id'] ?? 0);
                                    $needDeptInitial = !$isEditingSelf && in_array(strtoupper($_POST['role'] ?? ($targetUser['role'] ?? ROLE_NODAL)), [ROLE_HOD, ROLE_NODAL, ROLE_USER], true);
                                ?>
                                <select class="form-select" name="department_id" id="edit-user-dept" <?= $needDeptInitial ? 'required' : '' ?>>
                                    <option value="">-- Select Department --</option>
                                    <?php foreach ($allDepts as $d): ?>
                                        <option value="<?= (int)$d['id'] ?>" <?= ($curDeptId === (int)$d['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($d['name']) ?><?= ((int)$d['is_active'] !== 1) ? ' [Inactive]' : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text">Required for Nodal Officers and HOD / Incharge. Optional for Admin and JDR Incharge.</div>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Phone Number</label>
                                <input type="text" class="form-control" name="phone"
                                       value="<?= htmlspecialchars($_POST['phone'] ?? ($targetUser['phone'] ?? '')) ?>"
                                       placeholder="e.g. +91 98765 43210">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Account Role</label>
                                <?php if ($isEditingSelf): ?>
                                    <input type="text" class="form-control bg-light" value="Admin (Administrator)" disabled>
                                    <input type="hidden" name="role" value="ADMIN">
                                    <div class="form-text">You cannot demote your own active Admin account.</div>
                                <?php else: ?>
                                    <?php
                                        $selectedRole = strtoupper($_POST['role'] ?? ($targetUser['role'] ?? ROLE_NODAL));
                                        if ($selectedRole === ROLE_USER) {
                                            $selectedRole = ROLE_NODAL;
                                        }
                                    ?>
                                    <?php
                                        $existingDirOpt = get_director_user();
                                        $dirTakenByOther = ($existingDirOpt && (int)$existingDirOpt['id'] !== $targetId);
                                    ?>
                                    <select class="form-select" name="role" id="edit-user-role">
                                        <option value="NODAL_OFFICER" <?= ($selectedRole === ROLE_NODAL) ? 'selected' : '' ?>>Nodal Officer (Fills &amp; Submits Dept Modules)</option>
                                        <option value="HOD" <?= ($selectedRole === ROLE_HOD) ? 'selected' : '' ?>>HOD / Incharge (Reviews &amp; Forwards to JDR)</option>
                                        <option value="JDR" <?= ($selectedRole === ROLE_JDR) ? 'selected' : '' ?>>JDR Incharge (Final Approver for All Depts)</option>
                                        <option value="DIRECTOR" <?= ($selectedRole === ROLE_DIRECTOR) ? 'selected' : '' ?> <?= $dirTakenByOther ? 'disabled' : '' ?>>
                                            Director (Read-Only Oversight + Late Approvals)<?= $dirTakenByOther ? ' — Already Created' : '' ?>
                                        </option>
                                        <option value="ADMIN" <?= ($selectedRole === ROLE_ADMIN) ? 'selected' : '' ?>>Admin (Full System Access)</option>
                                    </select>
                                <?php endif; ?>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Registration Approval Status</label>
                                <?php if ($isEditingSelf): ?>
                                    <input type="text" class="form-control bg-light" value="Approved" disabled>
                                    <input type="hidden" name="approval_status" value="approved">
                                <?php else: ?>
                                    <?php $curApp = $_POST['approval_status'] ?? ($targetUser['approval_status'] ?? 'approved'); ?>
                                    <select class="form-select" name="approval_status">
                                        <option value="approved" <?= $curApp === 'approved' ? 'selected' : '' ?>>Approved (Allow Sign In)</option>
                                        <option value="pending" <?= $curApp === 'pending' ? 'selected' : '' ?>>Pending Admin Approval</option>
                                        <option value="rejected" <?= $curApp === 'rejected' ? 'selected' : '' ?>>Rejected / Declined</option>
                                    </select>
                                <?php endif; ?>
                            </div>

                            <div class="col-md-6 d-flex align-items-end">
                                <div class="form-check form-switch mb-2">
                                    <?php $isActChecked = isset($_POST['full_name']) ? isset($_POST['is_active']) : ((int)($targetUser['is_active'] ?? 1) === 1); ?>
                                    <input class="form-check-input" type="checkbox" role="switch" id="edit-user-active" name="is_active" value="1"
                                           <?= ($isEditingSelf || $isActChecked) ? 'checked' : '' ?> <?= $isEditingSelf ? 'disabled' : '' ?>>
                                    <label class="form-check-label fw-semibold" for="edit-user-active">Account Active (Can Sign In)</label>
                                </div>
                            </div>

                            <div class="col-12 mt-4 pt-3 border-top">
                                <h6 class="fw-bold text-dark mb-1">Reset Password (Optional)</h6>
                                <p class="text-muted small mb-3">Leave both password fields blank to keep the existing password unchanged.</p>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold">New Password</label>
                                <input type="password" class="form-control" name="new_password" minlength="6" placeholder="Leave blank to keep current password">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Confirm New Password</label>
                                <input type="password" class="form-control" name="confirm_password" minlength="6" placeholder="Re-enter new password">
                            </div>
                        </div>

                        <div class="mt-4 pt-3 border-top d-flex justify-content-between align-items-center">
                            <a href="<?= base_url('users.php') ?>" class="btn btn-light border">Cancel</a>
                            <button type="submit" class="btn btn-primary fw-semibold px-4 shadow-sm">
                                <i class="bi bi-check-lg me-1"></i> Save User Profile
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card border-0 shadow-sm rounded-3">
                <div class="card-header bg-white py-3">
                    <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-info-circle text-primary me-2"></i>Account Summary</h6>
                </div>
                <div class="card-body p-4 small">
                    <div class="d-flex justify-content-between py-2 border-bottom">
                        <span class="text-muted">User ID</span>
                        <span class="fw-semibold font-monospace">#<?= (int)$targetUser['id'] ?></span>
                    </div>
                    <div class="d-flex justify-content-between py-2 border-bottom">
                        <span class="text-muted">Registered On</span>
                        <span class="fw-semibold"><?= format_datetime($targetUser['created_at'] ?? null) ?></span>
                    </div>
                    <div class="d-flex justify-content-between py-2 border-bottom">
                        <span class="text-muted">Approved On</span>
                        <span class="fw-semibold"><?= format_datetime($targetUser['approved_at'] ?? null) ?></span>
                    </div>
                    <div class="d-flex justify-content-between py-2 border-bottom">
                        <span class="text-muted">Last Updated</span>
                        <span class="fw-semibold"><?= format_datetime($targetUser['updated_at'] ?? null) ?></span>
                    </div>
                    <div class="d-flex justify-content-between py-2 border-bottom">
                        <span class="text-muted">Department</span>
                        <span class="fw-semibold"><?= htmlspecialchars($targetDept['name'] ?? ($targetUser['department'] ?: 'Unassigned')) ?></span>
                    </div>
                    <div class="d-flex justify-content-between py-2 border-bottom">
                        <span class="text-muted">Department Modules</span>
                        <span class="badge bg-primary"><?= $assignedCount ?></span>
                    </div>
                    <div class="d-flex justify-content-between pt-2">
                        <span class="text-muted">Total Submissions</span>
                        <span class="badge bg-secondary"><?= $subCount ?></span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const roleSel = document.getElementById('edit-user-role');
    const deptSel = document.getElementById('edit-user-dept');
    const deptReq = document.getElementById('edit-user-dept-req');
    if (roleSel && deptSel && deptReq) {
        const syncDeptReq = () => {
            const needDept = roleSel.value === 'NODAL_OFFICER' || roleSel.value === 'HOD';
            deptSel.required = needDept;
            deptReq.style.display = needDept ? 'inline' : 'none';
        };
        roleSel.addEventListener('change', syncDeptReq);
        syncDeptReq();
    }
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
