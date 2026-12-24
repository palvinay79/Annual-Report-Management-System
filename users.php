<?php
/**
 * Users Management & Registration Approval (JDR Admin Only)
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_admin_or_director();
$db = getDb();
$currentUser = get_current_user_data();
$isAdmin = is_admin();
$isDirector = is_director();
$existingDirector = get_director_user();

$filter = $_GET['filter'] ?? 'all';
if (!in_array($filter, ['all', 'pending', 'approved', 'inactive'], true)) {
    $filter = 'all';
}
$roleFilter = strtoupper(trim($_GET['role'] ?? ''));
if (!in_array($roleFilter, ['', ROLE_ADMIN, ROLE_DIRECTOR, ROLE_JDR, ROLE_HOD, ROLE_NODAL], true)) {
    $roleFilter = '';
}
$search = trim($_GET['q'] ?? '');

// Handle POST Actions (CSRF-Protected, Admin Only)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$isAdmin) {
        redirect('users.php?error=' . urlencode('Director account has view-only access and cannot modify users.'));
    }
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        redirect('users.php?error=' . urlencode('Security validation failed. Please refresh and try again.'));
    }

    $action = $_POST['action'] ?? '';
    $now = date('Y-m-d H:i:s');

    if ($action === 'approve_user') {
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($uid > 0) {
            $stmt = $db->prepare("
                UPDATE users
                SET approval_status = 'approved', is_active = 1, approved_by = :admin_id, approved_at = :now, updated_at = :now2
                WHERE id = :id
            ");
            $stmt->execute([
                ':admin_id' => $currentUser['id'],
                ':now'      => $now,
                ':now2'     => $now,
                ':id'       => $uid,
            ]);
            redirect("users.php?filter={$filter}&msg=" . urlencode('User registration approved! The user can now sign in and be assigned modules.'));
        }
    } elseif ($action === 'reject_user') {
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($uid > 0 && $uid !== (int)$currentUser['id']) {
            $stmt = $db->prepare("
                UPDATE users
                SET approval_status = 'rejected', is_active = 0, updated_at = :now
                WHERE id = :id
            ");
            $stmt->execute([':now' => $now, ':id' => $uid]);
            redirect("users.php?filter={$filter}&msg=" . urlencode('User registration request has been declined.'));
        }
    } elseif ($action === 'toggle_active') {
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($uid === (int)$currentUser['id']) {
            redirect('users.php?error=' . urlencode('Cannot deactivate your own Admin account.'));
        }
        $stmtU = $db->prepare("SELECT is_active FROM users WHERE id = :id LIMIT 1");
        $stmtU->execute([':id' => $uid]);
        $row = $stmtU->fetch();
        if ($row) {
            $newActive = ((int)$row['is_active'] === 1) ? 0 : 1;
            $upd = $db->prepare("
                UPDATE users
                SET is_active = :act,
                    approval_status = CASE WHEN :act2 = 1 AND approval_status != 'approved' THEN 'approved' ELSE approval_status END,
                    updated_at = :now
                WHERE id = :id
            ");
            $upd->execute([':act' => $newActive, ':act2' => $newActive, ':now' => $now, ':id' => $uid]);
            $label = $newActive === 1 ? 'User account activated.' : 'User account deactivated.';
            redirect("users.php?filter={$filter}&msg=" . urlencode($label));
        }
    } elseif ($action === 'delete_user') {
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($uid === (int)$currentUser['id']) {
            redirect('users.php?error=' . urlencode('Cannot delete your own Admin account.'));
        }
        if ($uid > 0) {
            $stmt = $db->prepare("DELETE FROM users WHERE id = :id");
            $stmt->execute([':id' => $uid]);
            redirect("users.php?filter={$filter}&msg=" . urlencode('User account removed successfully.'));
        }
    } elseif ($action === 'add_user') {
        $fullName     = trim($_POST['full_name'] ?? '');
        $email        = trim($_POST['email'] ?? '');
        $password     = trim($_POST['password'] ?? '');
        $designation  = trim($_POST['designation'] ?? '');
        $departmentId = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
        $phone        = trim($_POST['phone'] ?? '');
        $role         = strtoupper(trim($_POST['role'] ?? ROLE_NODAL));
        if (!in_array($role, [ROLE_ADMIN, ROLE_DIRECTOR, ROLE_JDR, ROLE_HOD, ROLE_NODAL], true)) {
            $role = ROLE_NODAL;
        }
        if ($role === ROLE_DIRECTOR && $existingDirector) {
            redirect('users.php?error=' . urlencode('Only one Director account is allowed in the portal. Edit the existing Director account instead.'));
        }

        if ($fullName === '' || $email === '' || $password === '') {
            redirect('users.php?error=' . urlencode('Full name, email, and password are required.'));
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            redirect('users.php?error=' . urlencode('Please enter a valid email address.'));
        }

        $deptObj = $departmentId ? get_department_by_id($departmentId) : null;
        if (in_array($role, [ROLE_HOD, ROLE_NODAL], true) && !$deptObj) {
            redirect('users.php?error=' . urlencode('Please select a Department for Nodal Officers and HOD / Incharge accounts.'));
        }

        try {
            $chk = $db->prepare("SELECT id FROM users WHERE LOWER(email) = LOWER(:email) LIMIT 1");
            $chk->execute([':email' => $email]);
            if ($chk->fetch()) {
                redirect('users.php?error=' . urlencode('An account with that email address already exists.'));
            }

            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $db->prepare("
                INSERT INTO users (full_name, email, password_hash, designation, department_id, department, phone, role, is_active, approval_status, approved_by, approved_at, created_at, updated_at)
                VALUES (:name, :email, :pass, :desig, :dept_id, :dept, :phone, :role, 1, 'approved', :admin_id, :now, :now2, :now3)
            ");
            $stmt->execute([
                ':name'     => $fullName,
                ':email'    => strtolower($email),
                ':pass'     => $hash,
                ':desig'    => $designation !== '' ? $designation : null,
                ':dept_id'  => $deptObj ? (int)$deptObj['id'] : null,
                ':dept'     => $deptObj ? $deptObj['name'] : null,
                ':phone'    => $phone !== '' ? $phone : null,
                ':role'     => $role,
                ':admin_id' => $currentUser['id'],
                ':now'      => $now,
                ':now2'     => $now,
                ':now3'     => $now,
            ]);
            redirect('users.php?msg=' . urlencode('User account created and approved successfully.'));
        } catch (Throwable $e) {
            $error = 'Error creating user: ' . $e->getMessage();
        }
    }
}

// Fetch filter tab counts
$countAll      = (int)$db->query("SELECT COUNT(*) FROM users")->fetchColumn();
$countPending  = (int)$db->query("SELECT COUNT(*) FROM users WHERE approval_status = 'pending'")->fetchColumn();
$countApproved = (int)$db->query("SELECT COUNT(*) FROM users WHERE approval_status = 'approved' AND is_active = 1")->fetchColumn();
$countInactive = (int)$db->query("SELECT COUNT(*) FROM users WHERE approval_status = 'rejected' OR (approval_status = 'approved' AND is_active = 0)")->fetchColumn();

// Build filtered query
$where = [];
$params = [];

if ($filter === 'pending') {
    $where[] = "u.approval_status = 'pending'";
} elseif ($filter === 'approved') {
    $where[] = "u.approval_status = 'approved' AND u.is_active = 1";
} elseif ($filter === 'inactive') {
    $where[] = "(u.approval_status = 'rejected' OR (u.approval_status = 'approved' AND u.is_active = 0))";
}

if ($roleFilter !== '') {
    if ($roleFilter === ROLE_NODAL) {
        $where[] = "(u.role = 'NODAL_OFFICER' OR u.role = 'USER')";
    } else {
        $where[] = "u.role = :rfilter";
        $params[':rfilter'] = $roleFilter;
    }
}

if ($search !== '') {
    $where[] = "(LOWER(u.full_name) LIKE LOWER(:q1) OR LOWER(u.email) LIKE LOWER(:q2) OR LOWER(COALESCE(u.designation,'')) LIKE LOWER(:q3) OR LOWER(COALESCE(d.name, u.department, '')) LIKE LOWER(:q4))";
    $like = '%' . $search . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
    $params[':q4'] = $like;
}

$whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

$sql = "
    SELECT u.*,
           d.name AS dept_name,
           d.code AS dept_code,
           (SELECT COUNT(*) FROM department_module_assignments dma WHERE dma.department_id = u.department_id) AS dept_module_count
    FROM users u
    LEFT JOIN departments d ON d.id = u.department_id
    {$whereSql}
    ORDER BY
        CASE WHEN u.approval_status = 'pending' THEN 0 ELSE 1 END ASC,
        u.role DESC,
        u.full_name ASC
";
$stmtUsers = $db->prepare($sql);
$stmtUsers->execute($params);
$users = $stmtUsers->fetchAll();

$activeDepts = get_all_departments(true);

$csrfToken = get_csrf_token();
include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom gap-2">
        <div>
            <h2 class="fw-bold mb-1">Users Management &amp; Approvals</h2>
            <p class="text-muted mb-0">Approve newly registered accounts, manage credentials, and edit any user's profile.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($isAdmin): ?>
                <a href="<?= base_url('user-edit.php?id=' . $currentUser['id']) ?>" class="btn btn-outline-secondary">
                    <i class="bi bi-person-gear me-1"></i> Edit My Profile
                </a>
                <?php if (!$existingDirector): ?>
                    <button type="button" class="btn btn-dark shadow-sm" id="btnCreateDirector">
                        <i class="bi bi-award-fill me-1"></i> Create Director Account
                    </button>
                <?php endif; ?>
                <button type="button" class="btn btn-primary shadow-sm" data-bs-toggle="modal" data-bs-target="#addUserModal">
                    <i class="bi bi-person-plus-fill me-1"></i> Add New User
                </button>
            <?php else: ?>
                <span class="badge bg-info-subtle text-info-emphasis border border-info border-opacity-25 px-3 py-2">
                    <i class="bi bi-eye me-1"></i>View-Only Mode
                </span>
            <?php endif; ?>
        </div>
    </div>

    <?php if (isset($_GET['msg'])): ?>
        <div class="alert alert-success alert-dismissible fade show shadow-sm" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($_GET['msg']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['error']) || isset($error)): ?>
        <div class="alert alert-danger alert-dismissible fade show shadow-sm" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($_GET['error'] ?? $error) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($countPending > 0 && $filter !== 'pending'): ?>
        <div class="alert alert-warning border-warning d-flex flex-wrap justify-content-between align-items-center gap-2 shadow-sm mb-4">
            <div class="d-flex align-items-center">
                <i class="bi bi-person-exclamation fs-4 text-warning-emphasis me-3"></i>
                <div>
                    <div class="fw-bold text-dark">Pending User Approvals (<?= $countPending ?>)</div>
                    <div class="small text-secondary">New user registrations require your approval before they can sign in to the portal.</div>
                </div>
            </div>
            <a href="<?= base_url('users.php?filter=pending') ?>" class="btn btn-warning btn-sm fw-semibold">
                <i class="bi bi-check2-square me-1"></i> Review Pending Registrations
            </a>
        </div>
    <?php endif; ?>

    <div class="card border-0 shadow-sm rounded-3">
        <div class="card-header bg-white py-3">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <!-- Filter Pills -->
                <div class="d-flex flex-wrap gap-2">
                    <a href="<?= base_url('users.php?filter=all') ?>" class="btn btn-sm <?= $filter === 'all' ? 'btn-dark' : 'btn-light border' ?>">
                        All Users <span class="badge bg-secondary ms-1"><?= $countAll ?></span>
                    </a>
                    <a href="<?= base_url('users.php?filter=pending') ?>" class="btn btn-sm <?= $filter === 'pending' ? 'btn-warning' : 'btn-light border' ?>">
                        Pending Approval
                        <span class="badge <?= $countPending > 0 ? 'bg-danger text-white' : 'bg-secondary' ?> ms-1"><?= $countPending ?></span>
                    </a>
                    <a href="<?= base_url('users.php?filter=approved') ?>" class="btn btn-sm <?= $filter === 'approved' ? 'btn-success' : 'btn-light border' ?>">
                        Approved &amp; Active <span class="badge bg-secondary ms-1"><?= $countApproved ?></span>
                    </a>
                    <a href="<?= base_url('users.php?filter=inactive') ?>" class="btn btn-sm <?= $filter === 'inactive' ? 'btn-secondary' : 'btn-light border' ?>">
                        Inactive / Rejected <span class="badge bg-secondary ms-1"><?= $countInactive ?></span>
                    </a>
                </div>

                <!-- Search & Role Filter Box -->
                <form action="<?= base_url('users.php') ?>" method="GET" class="d-flex flex-wrap gap-2">
                    <input type="hidden" name="filter" value="<?= htmlspecialchars($filter) ?>">
                    <select class="form-select form-select-sm" name="role" style="width: auto;" onchange="this.form.submit()">
                        <option value="" <?= $roleFilter === '' ? 'selected' : '' ?>>All Roles</option>
                        <option value="NODAL_OFFICER" <?= $roleFilter === ROLE_NODAL ? 'selected' : '' ?>>Nodal Officers</option>
                        <option value="HOD" <?= $roleFilter === ROLE_HOD ? 'selected' : '' ?>>HOD / Incharge</option>
                        <option value="JDR" <?= $roleFilter === ROLE_JDR ? 'selected' : '' ?>>JDR Incharge</option>
                        <option value="DIRECTOR" <?= $roleFilter === ROLE_DIRECTOR ? 'selected' : '' ?>>Director</option>
                        <option value="ADMIN" <?= $roleFilter === ROLE_ADMIN ? 'selected' : '' ?>>Admins</option>
                    </select>
                    <div class="input-group input-group-sm" style="min-width: 220px; width: auto;">
                        <span class="input-group-text bg-light border-end-0"><i class="bi bi-search text-muted"></i></span>
                        <input type="text" class="form-control border-start-0" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search name, email, dept...">
                        <?php if ($search !== '' || $roleFilter !== ''): ?>
                            <a href="<?= base_url('users.php?filter=' . urlencode($filter)) ?>" class="btn btn-outline-secondary" title="Clear"><i class="bi bi-x"></i></a>
                        <?php endif; ?>
                    </div>
                    <button type="submit" class="btn btn-sm btn-outline-primary">Search</button>
                </form>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table table-arms align-middle mb-0">
                <thead>
                    <tr>
                        <th>User Name &amp; Role</th>
                        <th>Email &amp; Phone</th>
                        <th>Department &amp; Designation</th>
                        <th>Dept Modules</th>
                        <th>Status</th>
                        <?php if ($isAdmin): ?>
                            <th class="text-end">Actions</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($users)): ?>
                        <tr>
                            <td colspan="<?= $isAdmin ? 6 : 5 ?>" class="text-center py-5 text-muted">
                                <i class="bi bi-people fs-2 d-block mb-2 opacity-50"></i>
                                No user accounts match the selected filter.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($users as $u): ?>
                            <?php
                                $appStatus = $u['approval_status'] ?? 'approved';
                                $isAct = ((int)($u['is_active'] ?? 1) === 1);
                                $isSelf = ((int)$u['id'] === (int)$currentUser['id']);
                            ?>
                            <tr class="<?= $appStatus === 'pending' ? 'table-warning bg-opacity-25' : '' ?>">
                                <td>
                                    <div class="fw-bold text-dark">
                                        <?= htmlspecialchars($u['full_name']) ?>
                                        <?php if ($isSelf): ?>
                                            <span class="badge bg-info-subtle text-info-emphasis border border-info border-opacity-25 ms-1 fs-9">You</span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($u['role'] === ROLE_ADMIN): ?>
                                        <span class="badge bg-danger"><i class="bi bi-shield-fill me-1"></i>Admin</span>
                                    <?php elseif ($u['role'] === ROLE_DIRECTOR): ?>
                                        <span class="badge bg-dark text-white"><i class="bi bi-award-fill me-1"></i>Director</span>
                                    <?php elseif ($u['role'] === ROLE_JDR): ?>
                                        <span class="badge arms-badge-jdr"><i class="bi bi-patch-check-fill me-1"></i>JDR Incharge</span>
                                    <?php elseif ($u['role'] === ROLE_HOD): ?>
                                        <span class="badge arms-badge-hod"><i class="bi bi-person-badge-fill me-1"></i>HOD / Incharge</span>
                                    <?php else: ?>
                                        <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25"><i class="bi bi-person-workspace me-1"></i>Nodal Officer</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div><code><?= htmlspecialchars($u['email']) ?></code></div>
                                    <?php if (!empty($u['phone'])): ?>
                                        <div class="text-muted fs-9 mt-1"><i class="bi bi-telephone me-1"></i><?= htmlspecialchars($u['phone']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="text-dark small fw-semibold"><?= htmlspecialchars($u['dept_name'] ?: ($u['department'] ?: '—')) ?></div>
                                    <?php if (!empty($u['designation'])): ?>
                                        <div class="text-muted fs-9"><?= htmlspecialchars($u['designation']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($u['department_id'])): ?>
                                        <a href="<?= base_url('assignments.php?department_id=' . (int)$u['department_id']) ?>" class="badge bg-primary text-decoration-none" title="Modules assigned to this user's Department">
                                            <i class="bi bi-boxes me-1"></i><?= (int)$u['dept_module_count'] ?> Dept Modules
                                        </a>
                                    <?php else: ?>
                                        <span class="badge bg-light text-secondary border">No Department</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($appStatus === 'pending'): ?>
                                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning border-opacity-50">
                                            <i class="bi bi-hourglass-split me-1"></i>Pending Approval
                                        </span>
                                    <?php elseif ($appStatus === 'rejected'): ?>
                                        <span class="badge bg-danger-subtle text-danger border border-danger border-opacity-25">
                                            <i class="bi bi-x-circle me-1"></i>Rejected
                                        </span>
                                    <?php elseif ($isAct): ?>
                                        <span class="badge bg-success-subtle text-success border border-success border-opacity-25">
                                            <i class="bi bi-check-circle me-1"></i>Active
                                        </span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary-subtle text-secondary border border-secondary border-opacity-25">
                                            <i class="bi bi-pause-circle me-1"></i>Inactive
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <?php if ($isAdmin): ?>
                                <td class="text-end">
                                    <div class="d-inline-flex flex-wrap justify-content-end gap-1">
                                        <?php if ($appStatus === 'pending'): ?>
                                            <form action="<?= base_url('users.php?filter=' . urlencode($filter)) ?>" method="POST" class="d-inline">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                                <input type="hidden" name="action" value="approve_user">
                                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-success fw-semibold" title="Approve Registration">
                                                    <i class="bi bi-check-lg me-1"></i>Approve
                                                </button>
                                            </form>
                                            <form action="<?= base_url('users.php?filter=' . urlencode($filter)) ?>" method="POST" class="d-inline" onsubmit="return confirm('Decline this user registration request?');">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                                <input type="hidden" name="action" value="reject_user">
                                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Reject Registration">
                                                    <i class="bi bi-x-lg"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>

                                        <a href="<?= base_url('user-edit.php?id=' . (int)$u['id']) ?>" class="btn btn-sm btn-outline-dark" title="Edit Profile & Department">
                                            <i class="bi bi-pencil-square me-1"></i>Edit Profile
                                        </a>

                                        <?php if (!empty($u['department_id'])): ?>
                                            <a href="<?= base_url('assignments.php?department_id=' . (int)$u['department_id']) ?>" class="btn btn-sm btn-outline-primary" title="Manage Department Modules">
                                                <i class="bi bi-building-check"></i>
                                            </a>
                                        <?php endif; ?>

                                        <?php if (!$isSelf): ?>
                                            <?php if ($appStatus !== 'pending'): ?>
                                                <form action="<?= base_url('users.php?filter=' . urlencode($filter)) ?>" method="POST" class="d-inline">
                                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                                    <input type="hidden" name="action" value="toggle_active">
                                                    <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                    <button type="submit" class="btn btn-sm <?= $isAct ? 'btn-outline-warning' : 'btn-outline-success' ?>"
                                                            title="<?= $isAct ? 'Deactivate User' : 'Activate & Approve User' ?>">
                                                        <i class="bi <?= $isAct ? 'bi-pause-circle' : 'bi-play-circle' ?>"></i>
                                                    </button>
                                                </form>
                                            <?php endif; ?>

                                            <form action="<?= base_url('users.php?filter=' . urlencode($filter)) ?>" method="POST" class="d-inline" onsubmit="return confirm('Are you sure you want to permanently remove this user?');">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                                <input type="hidden" name="action" value="delete_user">
                                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Remove User">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if ($isAdmin): ?>
<!-- Modal Add User -->
<div class="modal fade" id="addUserModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <form action="<?= base_url('users.php') ?>" method="POST" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="add_user">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-person-plus-fill me-2"></i>Add New System User</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Full Name <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="full_name" placeholder="e.g. Dr. Rajesh Kumar" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Email Address <span class="text-danger">*</span></label>
                        <input type="email" class="form-control" name="email" placeholder="e.g. rajesh@iast.ac.in" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Designation / Title</label>
                        <input type="text" class="form-control" name="designation" placeholder="e.g. Assistant Professor">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Department <span class="text-danger" id="add-user-dept-req">*</span></label>
                        <select class="form-select" name="department_id" id="add-user-dept" required>
                            <option value="">-- Select Department --</option>
                            <?php foreach ($activeDepts as $d): ?>
                                <option value="<?= (int)$d['id'] ?>">
                                    <?= htmlspecialchars($d['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Phone Number</label>
                        <input type="text" class="form-control" name="phone" placeholder="e.g. +91 98765 43210">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Account Role</label>
                        <select class="form-select" name="role" id="add-user-role">
                            <option value="NODAL_OFFICER" selected>Nodal Officer (Fills &amp; Submits Dept Modules)</option>
                            <option value="HOD">HOD / Incharge (Reviews &amp; Forwards to JDR)</option>
                            <option value="JDR">JDR Incharge (Final Approver for All Depts)</option>
                            <option value="DIRECTOR" <?= $existingDirector ? 'disabled' : '' ?>>
                                Director (Read-Only Oversight + Late Approvals)<?= $existingDirector ? ' — Already Created' : '' ?>
                            </option>
                            <option value="ADMIN">Admin (Full System Access)</option>
                        </select>
                        <?php if ($existingDirector): ?>
                            <div class="form-text text-muted">Only one Director account is allowed (already assigned to <?= htmlspecialchars($existingDirector['full_name']) ?>).</div>
                        <?php else: ?>
                            <div class="form-text text-muted">Only System Admin can create the single Director account.</div>
                        <?php endif; ?>
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-semibold">Password <span class="text-danger">*</span></label>
                        <input type="password" class="form-control" name="password" placeholder="Account login password (min 6 characters)" minlength="6" required>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-semibold"><i class="bi bi-check-lg me-1"></i>Create Approved User</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const roleSel = document.getElementById('add-user-role');
    const deptSel = document.getElementById('add-user-dept');
    const deptReq = document.getElementById('add-user-dept-req');
    const syncDeptReq = () => {
        if (!roleSel || !deptSel || !deptReq) return;
        const needDept = roleSel.value === 'NODAL_OFFICER' || roleSel.value === 'HOD';
        deptSel.required = needDept;
        deptReq.style.display = needDept ? 'inline' : 'none';
    };
    if (roleSel && deptSel && deptReq) {
        roleSel.addEventListener('change', syncDeptReq);
        syncDeptReq();
    }

    const btnDir = document.getElementById('btnCreateDirector');
    const modalEl = document.getElementById('addUserModal');
    if (btnDir && modalEl && roleSel) {
        const modal = new bootstrap.Modal(modalEl);
        btnDir.addEventListener('click', function () {
            roleSel.value = 'DIRECTOR';
            syncDeptReq();
            modal.show();
        });
    }
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
