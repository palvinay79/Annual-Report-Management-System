<?php
/**
 * Role-Based Dashboard
 * JDR Administrator: Overview of users, modules, Manage Form, View Submissions, and assignments.
 * Standard Users: View assigned modules and submission statuses.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/form_helpers.php';

require_login();

$user = get_current_user_data();
$isAdmin = is_admin();
$db = getDb();

$currentYear   = get_current_annual_year();
$currentYearId = $currentYear ? (int)$currentYear['id'] : 0;
$previousReports = [];

if ($isAdmin) {
    $stats = get_admin_stats();

    $recentUsers = $db->query("
        SELECT u.*,
               d.name AS dept_name,
               (SELECT COUNT(*) FROM department_module_assignments dma WHERE dma.department_id = u.department_id) AS assigned_count
        FROM users u
        LEFT JOIN departments d ON d.id = u.department_id
        ORDER BY u.created_at DESC
        LIMIT 6
    ")->fetchAll();

    $stmtMods = $db->prepare("
        SELECT m.*,
               f.id AS form_id,
               f.status AS form_status,
               (SELECT COUNT(*) FROM form_fields ff WHERE ff.form_id = f.id AND ff.is_active = 1) AS fields_count,
               (SELECT COUNT(*) FROM department_module_assignments dma WHERE dma.module_id = m.id) AS dept_count,
               (SELECT COUNT(DISTINCT u.id)
                FROM users u
                JOIN departments d ON d.id = u.department_id AND d.is_active = 1
                JOIN department_module_assignments dma ON dma.department_id = d.id AND dma.module_id = m.id
               ) AS user_count,
               (SELECT COUNT(*) FROM form_submissions fs WHERE fs.module_id = m.id) AS sub_count,
               (SELECT COUNT(*) FROM form_submissions fs WHERE fs.module_id = m.id AND fs.annual_year_id = :cur_yid) AS current_sub_count
        FROM modules m
        LEFT JOIN forms f ON f.module_id = m.id
        ORDER BY m.name ASC
    ");
    $stmtMods->execute([':cur_yid' => $currentYearId]);
    $allModules = $stmtMods->fetchAll();
} else {
    $stmtMyMods = $db->prepare("
        SELECT m.*,
               dma.assigned_at,
               d.name AS department_name,
               f.id AS form_id,
               f.status AS form_status,
               (SELECT COUNT(*) FROM form_fields ff WHERE ff.form_id = f.id AND ff.is_active = 1) AS fields_count,
               fs.id AS submission_id,
               fs.status AS submission_status,
               fs.is_editable AS submission_editable,
               fs.submitted_at AS submitted_at,
               fs.updated_at AS last_updated_at,
               (SELECT COUNT(*)
                FROM form_submissions pfs
                JOIN annual_years pay ON pay.id = pfs.annual_year_id
                WHERE pfs.module_id = m.id AND pfs.user_id = :uid3 AND pay.is_current = 0
               ) AS prev_sub_count
        FROM users u
        JOIN departments d ON d.id = u.department_id AND d.is_active = 1
        JOIN department_module_assignments dma ON dma.department_id = d.id
        JOIN modules m ON m.id = dma.module_id AND m.is_active = 1
        LEFT JOIN forms f ON f.module_id = m.id
        LEFT JOIN form_submissions fs ON fs.module_id = m.id AND fs.user_id = :uid AND fs.annual_year_id = :cur_yid
        WHERE u.id = :uid2
        ORDER BY m.name ASC
    ");
    $stmtMyMods->execute([
        ':uid'     => $user['id'],
        ':uid2'    => $user['id'],
        ':uid3'    => $user['id'],
        ':cur_yid' => $currentYearId,
    ]);
    $myModules = $stmtMyMods->fetchAll();

    // Fetch user's Previous Annual Year reports (strictly read-only archive)
    $stmtPrev = $db->prepare("
        SELECT s.id AS submission_id,
               s.module_id,
               s.annual_year_id,
               s.status,
               s.submitted_at,
               s.updated_at,
               m.name AS module_name,
               m.code AS module_code,
               m.icon AS module_icon,
               ay.year_label AS annual_year_label
        FROM form_submissions s
        JOIN annual_years ay ON ay.id = s.annual_year_id
        JOIN modules m ON m.id = s.module_id
        WHERE s.user_id = :uid AND ay.is_current = 0
        ORDER BY ay.year_label DESC, m.name ASC
    ");
    $stmtPrev->execute([':uid' => $user['id']]);
    $previousReports = $stmtPrev->fetchAll();
}

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <!-- Modern Hero Welcome Banner -->
    <div class="arms-hero-banner d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div class="position-relative" style="z-index: 1;">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                <?php if ($isAdmin): ?>
                    <span class="badge bg-danger bg-opacity-75 text-white text-uppercase"><i class="bi bi-shield-fill me-1"></i>JDR Administrator</span>
                <?php else: ?>
                    <span class="badge bg-primary bg-opacity-75 text-white text-uppercase"><i class="bi bi-person-fill me-1"></i>Staff Member</span>
                <?php endif; ?>
                <?php if ($currentYear): ?>
                    <span class="badge bg-success text-white">
                        <i class="bi bi-calendar2-check-fill me-1"></i>Active Annual Year: <?= htmlspecialchars($currentYear['year_label']) ?>
                    </span>
                <?php endif; ?>
                <span class="text-white-50 fs-8"><?= date('l, F j, Y') ?></span>
            </div>
            <h2 class="fw-bold mb-1 text-white">
                Welcome back, <?= htmlspecialchars($user['full_name']) ?>
            </h2>
            <p class="text-white-50 mb-0 small">
                <?php if ($isAdmin): ?>
                    Manage users, departments, annual reporting years, dynamic module forms, submissions, and DOCX reports.
                <?php else: ?>
                    <?= htmlspecialchars($user['designation'] ?: 'Institutional Staff') ?>
                    <?php if (!empty($user['department'])): ?>
                        &bull; <span class="text-white fw-semibold"><?= htmlspecialchars($user['department']) ?></span>
                    <?php endif; ?>
                <?php endif; ?>
            </p>
        </div>

        <?php if ($isAdmin): ?>
            <div class="d-flex flex-wrap gap-2 position-relative" style="z-index: 1;">
                <a href="<?= base_url('annual-years.php') ?>" class="btn btn-outline-light btn-sm fw-semibold">
                    <i class="bi bi-calendar-range-fill me-1"></i> Annual Years
                </a>
                <a href="<?= base_url('departments.php') ?>" class="btn btn-outline-light btn-sm fw-semibold">
                    <i class="bi bi-buildings-fill me-1"></i> Departments
                </a>
                <a href="<?= base_url('modules.php') ?>" class="btn btn-light btn-sm fw-semibold">
                    <i class="bi bi-boxes me-1 text-primary"></i> Manage Modules
                </a>
                <a href="<?= base_url('assignments.php') ?>" class="btn btn-primary btn-sm fw-semibold shadow-sm">
                    <i class="bi bi-building-check me-1"></i> Assign to Depts
                </a>
            </div>
        <?php else: ?>
            <div class="d-flex flex-wrap gap-2 position-relative" style="z-index: 1;">
                <?php if (!empty($previousReports)): ?>
                    <a href="#previous-annual-reports" class="btn btn-outline-light btn-sm fw-semibold">
                        <i class="bi bi-archive-fill me-1"></i> Previous Reports (<?= count($previousReports) ?>)
                    </a>
                <?php endif; ?>
                <a href="<?= base_url('profile.php') ?>" class="btn btn-light btn-sm fw-semibold">
                    <i class="bi bi-person-circle me-1 text-primary"></i> Update My Profile
                </a>
            </div>
        <?php endif; ?>
    </div>

    <?php if (isset($_GET['error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show shadow-sm" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($_GET['error']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($isAdmin): ?>
        <!-- ================= JDR ADMIN VIEW ================= -->
        <?php if (($stats['pending_users'] ?? 0) > 0): ?>
            <div class="alert alert-warning border-warning d-flex flex-wrap justify-content-between align-items-center gap-2 shadow-sm mb-4">
                <div class="d-flex align-items-center">
                    <i class="bi bi-person-exclamation fs-4 text-warning-emphasis me-3"></i>
                    <div>
                        <div class="fw-bold text-dark"><?= (int)$stats['pending_users'] ?> Pending User Registration<?= ((int)$stats['pending_users'] > 1) ? 's' : '' ?></div>
                        <div class="small text-secondary">New users have registered and are waiting for your approval before they can sign in.</div>
                    </div>
                </div>
                <a href="<?= base_url('users.php?filter=pending') ?>" class="btn btn-warning btn-sm fw-semibold">
                    <i class="bi bi-check2-square me-1"></i> Review &amp; Approve
                </a>
            </div>
        <?php endif; ?>

        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fs-8 fw-semibold text-uppercase">Total Users</div>
                            <div class="fs-3 fw-bold text-dark mt-1"><?= $stats['total_users'] ?></div>
                            <div class="text-muted fs-8 mt-1">
                                <i class="bi bi-people-fill text-primary me-1"></i><?= $stats['active_users'] ?> active
                                <?php if (($stats['pending_users'] ?? 0) > 0): ?>
                                    &bull; <span class="text-warning-emphasis fw-semibold"><?= (int)$stats['pending_users'] ?> pending</span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="stat-icon bg-primary bg-opacity-10 text-primary">
                            <i class="bi bi-people-fill"></i>
                        </div>
                    </div>
                    <div class="mt-3 pt-2 border-top">
                        <a href="<?= base_url('users.php') ?>" class="text-decoration-none small text-primary fw-semibold">
                            Manage Users &rarr;
                        </a>
                    </div>
                </div>
            </div>

            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fs-8 fw-semibold text-uppercase">Modules & Forms</div>
                            <div class="fs-3 fw-bold text-dark mt-1"><?= $stats['total_modules'] ?></div>
                            <div class="text-muted fs-8 mt-1"><i class="bi bi-broadcast text-success me-1"></i><?= $stats['published_forms'] ?> published</div>
                        </div>
                        <div class="stat-icon bg-success bg-opacity-10 text-success">
                            <i class="bi bi-boxes"></i>
                        </div>
                    </div>
                    <div class="mt-3 pt-2 border-top">
                        <a href="<?= base_url('modules.php') ?>" class="text-decoration-none small text-success fw-semibold">
                            Manage Modules & Forms &rarr;
                        </a>
                    </div>
                </div>
            </div>

            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fs-8 fw-semibold text-uppercase">Departments</div>
                            <div class="fs-3 fw-bold text-dark mt-1"><?= $stats['total_departments'] ?></div>
                            <div class="text-muted fs-8 mt-1"><i class="bi bi-building-check text-warning me-1"></i><?= $stats['total_assignments'] ?> module links</div>
                        </div>
                        <div class="stat-icon bg-warning bg-opacity-10 text-warning">
                            <i class="bi bi-buildings-fill"></i>
                        </div>
                    </div>
                    <div class="mt-3 pt-2 border-top d-flex justify-content-between">
                        <a href="<?= base_url('departments.php') ?>" class="text-decoration-none small text-dark fw-semibold">
                            Manage Depts &rarr;
                        </a>
                        <a href="<?= base_url('assignments.php') ?>" class="text-decoration-none small text-primary fw-semibold">
                            Assign &rarr;
                        </a>
                    </div>
                </div>
            </div>

            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fs-8 fw-semibold text-uppercase">Form Submissions</div>
                            <div class="fs-3 fw-bold text-dark mt-1"><?= (int)($stats['current_year_submissions'] ?? $stats['total_submissions']) ?></div>
                            <div class="text-muted fs-8 mt-1">
                                <i class="bi bi-calendar2-check text-info me-1"></i><?= $currentYear ? htmlspecialchars($currentYear['year_label']) : 'Current Year' ?>
                                &bull; <?= (int)$stats['total_submissions'] ?> all-time
                            </div>
                        </div>
                        <div class="stat-icon bg-info bg-opacity-10 text-info">
                            <i class="bi bi-inbox-fill"></i>
                        </div>
                    </div>
                    <div class="mt-3 pt-2 border-top d-flex justify-content-between">
                        <a href="<?= base_url('module-submissions.php') ?>" class="text-decoration-none small text-info-emphasis fw-semibold">
                            View Submissions &rarr;
                        </a>
                        <a href="<?= base_url('annual-years.php') ?>" class="text-decoration-none small text-secondary fw-semibold">
                            Years &rarr;
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <!-- Modules & Dynamic Form Builder Summary -->
            <div class="col-lg-8">
                <div class="card border-0 shadow-sm rounded-3 h-100">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0 text-dark">
                            <i class="bi bi-boxes text-primary me-2"></i>Modules & Dynamic Forms
                        </h6>
                        <a href="<?= base_url('modules.php') ?>" class="btn btn-sm btn-outline-primary">All Modules</a>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-arms align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Module</th>
                                    <th>Form Status</th>
                                    <th>Active Fields</th>
                                    <th>Submissions</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($allModules as $mod): ?>
                                    <tr>
                                        <td>
                                            <div class="d-flex align-items-center">
                                                <i class="bi <?= htmlspecialchars($mod['icon'] ?: 'bi-box-seam') ?> text-primary me-2 fs-5"></i>
                                                <div>
                                                    <div class="fw-bold text-dark"><?= htmlspecialchars($mod['name']) ?></div>
                                                    <span class="badge bg-light text-secondary border font-monospace fs-9"><?= htmlspecialchars($mod['code']) ?></span>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <?php if (($mod['form_status'] ?? '') === 'published'): ?>
                                                <span class="badge bg-success-subtle text-success border border-success border-opacity-25">Published</span>
                                            <?php else: ?>
                                                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning border-opacity-25">Draft</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25">
                                                <?= (int)$mod['fields_count'] ?> Fields
                                            </span>
                                        </td>
                                        <td>
                                            <span class="text-dark fw-semibold small"><?= (int)$mod['current_sub_count'] ?></span>
                                            <span class="text-muted fs-9">/ <?= (int)$mod['user_count'] ?> users</span>
                                            <?php if ((int)$mod['sub_count'] > (int)$mod['current_sub_count']): ?>
                                                <div class="text-muted fs-9"><?= (int)$mod['sub_count'] ?> total all years</div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                            <div class="d-inline-flex gap-1">
                                                <a href="<?= base_url('module-builder.php?module_id=' . $mod['id']) ?>" class="btn btn-sm btn-outline-primary">
                                                    <i class="bi bi-sliders me-1"></i>Manage Form
                                                </a>
                                                <a href="<?= base_url('module-submissions.php?module_id=' . $mod['id']) ?>" class="btn btn-sm btn-outline-dark" title="View Submissions">
                                                    <i class="bi bi-inbox-fill"></i>
                                                </a>
                                                <a href="<?= base_url('module-users.php?module_id=' . $mod['id']) ?>" class="btn btn-sm btn-outline-secondary" title="View Assigned Users">
                                                    <i class="bi bi-people-fill"></i>
                                                </a>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Users Quick Overview -->
            <div class="col-lg-4">
                <div class="card border-0 shadow-sm rounded-3 h-100">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0 text-dark">
                            <i class="bi bi-people-fill text-primary me-2"></i>Users Roster
                        </h6>
                        <a href="<?= base_url('users.php') ?>" class="btn btn-sm btn-outline-secondary">Manage Users</a>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-arms align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>User</th>
                                    <th>Assigned</th>
                                    <th class="text-end">Assign</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentUsers as $u): ?>
                                    <tr>
                                        <td>
                                            <div class="fw-bold text-dark">
                                                <?= htmlspecialchars($u['full_name']) ?>
                                                <?php if (($u['approval_status'] ?? 'approved') === 'pending'): ?>
                                                    <span class="badge bg-warning-subtle text-warning-emphasis border border-warning fs-9 ms-1">Pending</span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="text-muted fs-8"><?= htmlspecialchars($u['dept_name'] ?: $u['email']) ?></div>
                                        </td>
                                        <td>
                                            <span class="badge bg-light text-dark border" title="Department Modules"><?= (int)$u['assigned_count'] ?></span>
                                        </td>
                                        <td class="text-end">
                                            <div class="d-inline-flex gap-1">
                                                <a href="<?= base_url('user-edit.php?id=' . $u['id']) ?>" class="btn btn-sm btn-outline-secondary p-1 px-2" title="Edit Profile">
                                                    <i class="bi bi-pencil-square"></i>
                                                </a>
                                                <?php if (!empty($u['department_id'])): ?>
                                                    <a href="<?= base_url('assignments.php?department_id=' . (int)$u['department_id']) ?>" class="btn btn-sm btn-outline-primary p-1 px-2" title="Department Modules">
                                                        <i class="bi bi-building-check"></i>
                                                    </a>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

    <?php else: ?>
        <!-- ================= STANDARD USER VIEW ================= -->
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-body p-4 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h4 class="fw-bold text-dark mb-1">
                        <i class="bi bi-collection-fill text-primary me-2"></i>My Department Modules
                        <?php if ($currentYear): ?>
                            <span class="badge bg-success-subtle text-success border border-success border-opacity-25 fs-7 ms-2 align-middle">
                                <i class="bi bi-calendar2-check-fill me-1"></i>Annual Year <?= htmlspecialchars($currentYear['year_label']) ?>
                            </span>
                        <?php endif; ?>
                    </h4>
                    <p class="text-muted mb-0">
                        You can fill and edit forms for the active Annual Reporting Year
                        <?php if ($currentYear): ?>
                            (<strong><?= htmlspecialchars($currentYear['year_label']) ?></strong>)
                        <?php endif; ?>
                        under your department
                        <?php if (!empty($user['department'])): ?>
                            (<strong><?= htmlspecialchars($user['department']) ?></strong>)
                        <?php endif; ?>.
                        Previous years can be viewed read-only below or inside each module.
                    </p>
                </div>
                <?php if (!empty($user['department'])): ?>
                    <div class="text-md-end">
                        <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25">
                            <i class="bi bi-building me-1"></i><?= htmlspecialchars($user['department']) ?>
                        </span>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if (empty($myModules)): ?>
            <div class="card border-0 shadow-sm text-center py-5">
                <div class="card-body">
                    <i class="bi bi-inbox fs-1 text-muted d-block mb-3"></i>
                    <h5 class="fw-bold text-dark">No Modules Assigned to Your Department Yet</h5>
                    <p class="text-muted mb-3">
                        <?php if (empty($user['department_id'])): ?>
                            Your account is not yet linked to a Department. Please ask the JDR Administrator to assign your profile to a Department.
                        <?php else: ?>
                            Your department (<strong><?= htmlspecialchars($user['department']) ?></strong>) currently has no reporting modules assigned.
                        <?php endif; ?>
                    </p>
                    <span class="badge bg-light text-secondary border p-2">Please contact JDR Admin for department module assignment</span>
                </div>
            </div>
        <?php else: ?>
            <div class="row g-4">
                <?php foreach ($myModules as $mod): ?>
                    <?php
                        $subStatus = $mod['submission_status'] ?? null;
                        $isPublished = (($mod['form_status'] ?? '') === 'published');
                        if ($subStatus) {
                            $stMeta = get_submission_status_meta($subStatus);
                        } else {
                            $stMeta = ['label' => 'Pending', 'badge' => 'bg-warning-subtle text-warning-emphasis border border-warning border-opacity-25', 'icon' => 'bi-pencil'];
                        }

                        if (!$isPublished) {
                            $btnLabel = 'Form Not Published Yet';
                            $btnClass = 'btn-outline-secondary disabled';
                        } elseif ($subStatus === 'submitted' && (int)$mod['submission_editable'] === 0) {
                            $btnLabel = 'View Submitted Response';
                            $btnClass = 'btn-outline-success';
                        } elseif ($subStatus === 'reopened') {
                            $btnLabel = 'Edit Reopened Submission';
                            $btnClass = 'btn-warning';
                        } elseif ($subStatus === 'draft') {
                            $btnLabel = 'Resume Saved Draft';
                            $btnClass = 'btn-primary';
                        } else {
                            $btnLabel = 'Fill In Form';
                            $btnClass = 'btn-primary';
                        }
                    ?>
                    <div class="col-md-6 col-xl-4">
                        <div class="card card-hover border-0 h-100">
                            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                                <div class="d-flex align-items-center">
                                    <span class="rounded bg-primary bg-opacity-10 text-primary p-2 me-2 fs-5">
                                        <i class="bi <?= htmlspecialchars($mod['icon'] ?: 'bi-box-seam') ?>"></i>
                                    </span>
                                    <span class="badge bg-light text-dark border font-monospace"><?= htmlspecialchars($mod['code']) ?></span>
                                </div>
                                <span class="badge <?= $stMeta['badge'] ?>">
                                    <i class="bi <?= $stMeta['icon'] ?> me-1"></i><?= $stMeta['label'] ?>
                                </span>
                            </div>
                            <div class="card-body p-4 d-flex flex-column">
                                <h5 class="fw-bold text-dark mb-2"><?= htmlspecialchars($mod['name']) ?></h5>
                                <p class="text-secondary small mb-3 flex-grow-1"><?= htmlspecialchars($mod['description'] ?? 'Module workspace enabled for your account.') ?></p>

                                <div class="p-2 px-3 bg-light rounded text-muted small mb-3 border">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <span><i class="bi bi-ui-checks me-1"></i><?= (int)$mod['fields_count'] ?> Form Fields</span>
                                        <?php if (!empty($mod['submitted_at'])): ?>
                                            <span class="text-success fs-9">Submitted <?= format_date($mod['submitted_at']) ?></span>
                                        <?php elseif (!empty($mod['last_updated_at'])): ?>
                                            <span class="text-secondary fs-9">Saved <?= format_date($mod['last_updated_at']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <div class="d-grid gap-2">
                                    <a href="<?= base_url('module-view.php?module_id=' . $mod['id'] . ($currentYearId ? '&year_id=' . $currentYearId : '')) ?>" class="btn <?= $btnClass ?> btn-sm fw-semibold">
                                        <i class="bi bi-pencil-square me-1"></i> <?= $btnLabel ?>
                                    </a>
                                    <?php if ((int)($mod['prev_sub_count'] ?? 0) > 0): ?>
                                        <a href="#previous-annual-reports" class="btn btn-outline-secondary btn-sm fs-8">
                                            <i class="bi bi-archive me-1"></i> View <?= (int)$mod['prev_sub_count'] ?> Previous Year Report<?= ((int)$mod['prev_sub_count'] > 1) ? 's' : '' ?> (Read-Only)
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- Previous Annual Reports (Strictly Read-Only Archive) -->
        <div class="card border-0 shadow-sm rounded-3 mt-4" id="previous-annual-reports">
            <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h5 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-archive-fill text-secondary me-2"></i>Previous Annual Reports
                        <span class="badge bg-secondary-subtle text-secondary border ms-2 fs-8">Read-Only Archive</span>
                    </h5>
                    <small class="text-muted">View your past annual year submissions. Historical reports are locked and cannot be edited.</small>
                </div>
                <span class="badge bg-light text-secondary border"><?= count($previousReports) ?> Archived Report<?= count($previousReports) === 1 ? '' : 's' ?></span>
            </div>
            <?php if (empty($previousReports)): ?>
                <div class="card-body text-center py-4 text-muted small">
                    <i class="bi bi-clock-history fs-3 d-block mb-2 opacity-50"></i>
                    No previous annual year reports found yet. Completed reports from earlier annual cycles will appear here in read-only mode.
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-arms align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Annual Year</th>
                                <th>Module</th>
                                <th>Status</th>
                                <th>Submitted Date</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($previousReports as $pr): ?>
                                <?php $prMeta = get_submission_status_meta($pr['status']); ?>
                                <tr>
                                    <td>
                                        <span class="badge bg-secondary text-white">
                                            <i class="bi bi-calendar-event me-1"></i><?= htmlspecialchars($pr['annual_year_label']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="fw-bold text-dark">
                                            <i class="bi <?= htmlspecialchars($pr['module_icon'] ?: 'bi-box-seam') ?> text-primary me-1"></i>
                                            <?= htmlspecialchars($pr['module_name']) ?>
                                        </div>
                                        <span class="badge bg-light text-secondary border font-monospace fs-9"><?= htmlspecialchars($pr['module_code']) ?></span>
                                    </td>
                                    <td>
                                        <span class="badge <?= $prMeta['badge'] ?>">
                                            <i class="bi <?= $prMeta['icon'] ?> me-1"></i><?= $prMeta['label'] ?>
                                        </span>
                                        <span class="badge bg-light text-secondary border fs-9 ms-1"><i class="bi bi-lock-fill me-1"></i>Read-Only</span>
                                    </td>
                                    <td class="text-muted small">
                                        <?= !empty($pr['submitted_at']) ? format_datetime($pr['submitted_at']) : format_datetime($pr['updated_at']) ?>
                                    </td>
                                    <td class="text-end">
                                        <div class="d-inline-flex gap-1">
                                            <a href="<?= base_url('module-view.php?module_id=' . (int)$pr['module_id'] . '&year_id=' . (int)$pr['annual_year_id']) ?>" class="btn btn-sm btn-outline-primary">
                                                <i class="bi bi-eye-fill me-1"></i>View Report
                                            </a>
                                            <a href="<?= base_url('export-docx.php?submission_id=' . (int)$pr['submission_id']) ?>" class="btn btn-sm btn-outline-success" title="Download DOCX">
                                                <i class="bi bi-file-earmark-word-fill"></i>
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
