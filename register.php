<?php
/**
 * User Self-Registration Page
 * Users register under an institutional Department (including JDR); accounts remain in 'pending' status until approved by Admin.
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
            $errors[] = 'Please choose whether you are registering as a Nodal Officer or HOD / Incharge.';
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
                    $selectedDeptIsJdr = is_jdr_department(
                        (int)$selectedDept['id'],
                        $selectedDept['code'] ?? null,
                        $selectedDept['name'] ?? null,
                        $selectedDept['reports_to'] ?? null
                    );
                    if ($formData['role'] === ROLE_NODAL && $selectedDeptIsJdr) {
                        $errors[] = 'The selected department reports directly to JDR. Please register as HOD / Incharge for this department.';
                    }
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
                        $errors[] = 'An account with this email is already registered and awaiting Administrator approval.';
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
    <title>Register Account - <?= APP_NAME ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= base_url('assets/css/style.css') ?>?v=<?= @filemtime(BASE_PATH . '/assets/css/style.css') ?: APP_VERSION ?>">
</head>
<body class="arms-auth-bg d-flex align-items-center py-5" style="min-height: 100vh;">

<div class="container">
    <div class="row justify-content-center">
        <div class="col-md-10 col-lg-7 col-xl-6">
            <div class="card border-0 shadow-lg rounded-4 overflow-hidden">
                <div class="p-4 p-md-5 text-white text-center" style="background: linear-gradient(135deg, #0f172a 0%, #1e293b 55%, #1e3a8a 100%);">
                    <div class="arms-brand-logo mx-auto mb-3" style="width: 48px; height: 48px; border-radius: 14px;">
                        <i class="bi bi-person-plus-fill fs-4"></i>
                    </div>
                    <h4 class="fw-bold mb-1">Create Staff Account</h4>
                    <p class="text-white-50 small mb-0"><?= APP_NAME ?> &bull; Registration requires Administrator Approval</p>
                </div>

                <div class="card-body p-4 p-md-5 bg-white">
                    <?php if ($success): ?>
                        <?php
                            $registeredRoleLabel = get_role_label($formData['role']);
                            $isJdrDeptReg = is_jdr_department(
                                (int)$formData['department_id'],
                                $selectedDept['code'] ?? null,
                                $selectedDept['name'] ?? null,
                                $selectedDept['reports_to'] ?? null
                            );
                        ?>
                        <div class="text-center py-3">
                            <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-success-subtle text-success mb-3" style="width: 64px; height: 64px;">
                                <i class="bi bi-check-circle-fill fs-2"></i>
                            </div>
                            <h4 class="fw-bold text-dark mb-2">Registration Submitted!</h4>
                            <p class="text-secondary mb-3">
                                Thank you, <strong><?= htmlspecialchars($formData['full_name']) ?></strong>. Your
                                <strong><?= htmlspecialchars($registeredRoleLabel) ?></strong> account under
                                <strong><?= htmlspecialchars($formData['department'] ?: 'your selected department') ?></strong> is currently
                                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning border-opacity-25">Pending Admin Approval</span>.
                            </p>
                            <div class="alert alert-info text-start small mb-4">
                                <i class="bi bi-info-circle-fill me-2"></i>
                                Once approved by the Administrator, you can sign in using <strong><?= htmlspecialchars($formData['email']) ?></strong>
                                <?php if ($formData['role'] === ROLE_HOD && $isJdrDeptReg): ?>
                                    and fill out &amp; submit your department modules directly to the JDR Incharge for final approval.
                                <?php elseif ($formData['role'] === ROLE_HOD): ?>
                                    and review, return for revision, or approve &amp; forward submissions from Nodal Officers in your department to the JDR Incharge.
                                <?php else: ?>
                                    and fill out &amp; submit the annual reporting modules assigned to your department for your HOD / Incharge's review.
                                <?php endif; ?>
                            </div>
                            <a href="<?= base_url('login.php') ?>" class="btn btn-primary px-4 py-2 fw-semibold">
                                <i class="bi bi-arrow-left me-1"></i> Return to Sign In
                            </a>
                        </div>
                    <?php else: ?>
                        <?php if (!empty($errors)): ?>
                            <div class="alert alert-danger d-flex align-items-start mb-4" role="alert">
                                <i class="bi bi-exclamation-triangle-fill flex-shrink-0 me-2 mt-1"></i>
                                <div>
                                    <div class="fw-semibold">Please correct the following:</div>
                                    <ul class="mb-0 ps-3 small mt-1">
                                        <?php foreach ($errors as $err): ?>
                                            <li><?= htmlspecialchars($err) ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            </div>
                        <?php endif; ?>

                        <form action="<?= base_url('register.php') ?>" method="POST" novalidate>
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

                            <div class="mb-3">
                                <label class="form-label fw-semibold small text-secondary text-uppercase d-block">Register As <span class="text-danger">*</span></label>
                                <div class="row g-2">
                                    <div class="col-sm-6">
                                        <input type="radio" class="btn-check" name="role" id="role-nodal" value="NODAL_OFFICER" <?= ($formData['role'] === ROLE_NODAL) ? 'checked' : '' ?> required>
                                        <label class="arms-role-option" for="role-nodal">
                                            <div class="d-flex align-items-center gap-2 fw-bold mb-1">
                                                <i class="bi bi-person-workspace fs-5 arms-role-icon"></i>
                                                <span>Nodal Officer</span>
                                            </div>
                                            <div class="small fw-normal arms-role-desc">Fill &amp; submit department modules to your HOD / Incharge</div>
                                        </label>
                                    </div>
                                    <div class="col-sm-6">
                                        <input type="radio" class="btn-check" name="role" id="role-hod" value="HOD" <?= ($formData['role'] === ROLE_HOD) ? 'checked' : '' ?> required>
                                        <label class="arms-role-option" for="role-hod">
                                            <div class="d-flex align-items-center gap-2 fw-bold mb-1">
                                                <i class="bi bi-person-badge-fill fs-5 arms-role-icon"></i>
                                                <span>HOD / Incharge</span>
                                            </div>
                                            <div class="small fw-normal arms-role-desc">Review dept. submissions or submit directly to JDR Incharge</div>
                                        </label>
                                    </div>
                                </div>
                            </div>

                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label for="reg-name" class="form-label fw-semibold small text-secondary text-uppercase">Full Name <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="reg-name" name="full_name" value="<?= htmlspecialchars($formData['full_name']) ?>" placeholder="e.g. Dr. Meera Nair" required>
                                </div>

                                <div class="col-md-6">
                                    <label for="reg-email" class="form-label fw-semibold small text-secondary text-uppercase">Email Address <span class="text-danger">*</span></label>
                                    <input type="email" class="form-control" id="reg-email" name="email" value="<?= htmlspecialchars($formData['email']) ?>" placeholder="e.g. meera@iast.ac.in" required>
                                </div>

                                <div class="col-md-6">
                                    <label for="reg-department" class="form-label fw-semibold small text-secondary text-uppercase">Department <span class="text-danger">*</span></label>
                                    <?php
                                        $deptOptionsJs = [];
                                        foreach ($activeDepts as $dept) {
                                            $isJdrOpt = is_jdr_department(
                                                (int)$dept['id'],
                                                $dept['code'] ?? null,
                                                $dept['name'] ?? null,
                                                $dept['reports_to'] ?? null
                                            );
                                            $deptOptionsJs[] = [
                                                'id'         => (int)$dept['id'],
                                                'name'       => (string)$dept['name'],
                                                'reports_to' => $isJdrOpt ? 'jdr' : 'incharge',
                                            ];
                                        }
                                    ?>
                                    <select class="form-select" id="reg-department" name="department_id" required>
                                        <option value="">-- Select Your Department --</option>
                                        <?php foreach ($deptOptionsJs as $opt): ?>
                                            <?php
                                                if ($formData['role'] === ROLE_NODAL && $opt['reports_to'] === 'jdr') {
                                                    continue;
                                                }
                                            ?>
                                            <option value="<?= $opt['id'] ?>" data-reports-to="<?= $opt['reports_to'] ?>" <?= ((int)$formData['department_id'] === $opt['id']) ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($opt['name']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="form-text fs-9" id="reg-dept-help">
                                        <?php if ($formData['role'] === ROLE_HOD): ?>
                                            All active departments are shown. Departments reporting directly to <strong>JDR</strong> submit straight to JDR Incharge.
                                        <?php else: ?>
                                            Showing departments that have a Nodal Officer reporting to a HOD / Incharge.
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <div class="col-md-6">
                                    <label for="reg-designation" class="form-label fw-semibold small text-secondary text-uppercase">Designation / Title</label>
                                    <input type="text" class="form-control" id="reg-designation" name="designation" value="<?= htmlspecialchars($formData['designation']) ?>" placeholder="e.g. Assistant Professor">
                                </div>

                                <div class="col-12">
                                    <label for="reg-phone" class="form-label fw-semibold small text-secondary text-uppercase">Phone Number</label>
                                    <input type="text" class="form-control" id="reg-phone" name="phone" value="<?= htmlspecialchars($formData['phone']) ?>" placeholder="e.g. +91 98765 43210">
                                </div>

                                <div class="col-md-6">
                                    <label for="reg-password" class="form-label fw-semibold small text-secondary text-uppercase">Password <span class="text-danger">*</span></label>
                                    <input type="password" class="form-control" id="reg-password" name="password" placeholder="Minimum 6 characters" minlength="6" required>
                                </div>

                                <div class="col-md-6">
                                    <label for="reg-confirm" class="form-label fw-semibold small text-secondary text-uppercase">Confirm Password <span class="text-danger">*</span></label>
                                    <input type="password" class="form-control" id="reg-confirm" name="confirm_password" placeholder="Re-enter password" minlength="6" required>
                                </div>
                            </div>

                            <div class="alert alert-light border small text-muted mt-3 mb-4">
                                <i class="bi bi-shield-check text-primary me-1"></i>
                                All <strong>Nodal Officer</strong> and <strong>HOD / Incharge</strong> registrations are routed to the <strong>Administrator</strong> for approval before sign-in is enabled.
                            </div>

                            <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold shadow-sm mb-3">
                                <i class="bi bi-person-check-fill me-1"></i> Submit Registration Request
                            </button>
                        </form>

                        <div class="text-center">
                            <span class="text-muted small">Already have an approved account?</span>
                            <a href="<?= base_url('login.php') ?>" class="small fw-semibold text-primary text-decoration-none ms-1">
                                Sign In &rarr;
                            </a>
                        </div>
                    <?php endif; ?>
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
<?php if (!$success): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const allDepartments = <?= json_encode($deptOptionsJs ?? [], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const roleNodal = document.getElementById('role-nodal');
    const roleHod = document.getElementById('role-hod');
    const deptSelect = document.getElementById('reg-department');
    const deptHelp = document.getElementById('reg-dept-help');

    if (!roleNodal || !roleHod || !deptSelect) return;

    function filterDepartmentsByRole() {
        const isHod = roleHod.checked;
        const previousValue = deptSelect.value;

        deptSelect.innerHTML = '';
        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = '-- Select Your Department --';
        deptSelect.appendChild(placeholder);

        let restoredSelection = false;
        allDepartments.forEach(function (dept) {
            if (!isHod && dept.reports_to === 'jdr') {
                return;
            }
            const opt = document.createElement('option');
            opt.value = String(dept.id);
            opt.textContent = dept.name;
            opt.dataset.reportsTo = dept.reports_to;
            if (String(dept.id) === previousValue) {
                opt.selected = true;
                restoredSelection = true;
            }
            deptSelect.appendChild(opt);
        });

        if (!restoredSelection) {
            deptSelect.value = '';
        }

        if (deptHelp) {
            if (isHod) {
                deptHelp.innerHTML = 'All active departments are shown. Departments reporting directly to <strong>JDR</strong> submit straight to JDR Incharge.';
            } else {
                deptHelp.innerHTML = 'Showing departments that have a Nodal Officer reporting to a HOD / Incharge.';
            }
        }
    }

    roleNodal.addEventListener('change', filterDepartmentsByRole);
    roleHod.addEventListener('change', filterDepartmentsByRole);
});
</script>
<?php endif; ?>
</body>
</html>
