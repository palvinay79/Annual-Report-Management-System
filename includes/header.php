<?php
/**
 * Master Application Header
 * Modern Frosted Top Navbar + Responsive Shell
 */
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/functions.php';

$currentUser = get_current_user_data();
$currentUri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$activeAnnualYear = $currentUser ? get_current_annual_year() : null;

$initials = 'U';
if ($currentUser && !empty($currentUser['full_name'])) {
    $parts = preg_split('/\s+/', trim($currentUser['full_name']));
    $initials = strtoupper(substr($parts[0], 0, 1) . (isset($parts[1]) ? substr($parts[1], 0, 1) : ''));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars(get_csrf_token()) ?>">
    <title><?= APP_NAME ?> - <?= $currentUser ? (is_admin() ? 'Admin Portal' : (is_director() ? 'Director Portal' : (is_jdr() ? 'JDR Incharge Portal' : (is_hod() ? 'HOD / Incharge Portal' : 'Nodal Officer Portal')))) : 'Portal' ?></title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <!-- Custom Application CSS -->
    <link rel="stylesheet" href="<?= base_url('assets/css/style.css') ?>?v=<?= @filemtime(BASE_PATH . '/assets/css/style.css') ?: APP_VERSION ?>">
</head>
<body>

<!-- Top Frosted Navigation Bar -->
<nav class="navbar navbar-expand-lg arms-navbar sticky-top no-print">
    <div class="container-fluid px-2 px-md-3 d-flex align-items-center justify-content-between">
        <div class="d-flex align-items-center gap-2 min-w-0">
            <?php if ($currentUser): ?>
                <button type="button" class="btn btn-light border btn-sm d-lg-none px-2 py-1" id="sidebarToggleBtn" aria-label="Toggle Menu">
                    <i class="bi bi-list fs-5"></i>
                </button>
            <?php endif; ?>

            <a class="navbar-brand d-flex align-items-center fw-bold text-dark m-0" href="<?= base_url('dashboard.php') ?>">
                <span class="arms-brand-logo me-2"><i class="bi bi-layers-fill fs-6"></i></span>
                <span class="d-none d-sm-inline"><?= APP_NAME ?></span>
                <span class="d-inline d-sm-none"><?= APP_SHORT_NAME ?></span>
                <?php if ($currentUser && is_admin()): ?>
                    <span class="badge bg-danger-subtle text-danger border border-danger border-opacity-25 ms-2 fs-9 text-uppercase">Admin</span>
                <?php elseif ($currentUser && is_director()): ?>
                    <span class="badge bg-dark text-white ms-2 fs-9 text-uppercase">Director</span>
                <?php elseif ($currentUser && is_jdr()): ?>
                    <span class="badge arms-badge-jdr ms-2 fs-9 text-uppercase">JDR Incharge</span>
                <?php elseif ($currentUser && is_hod()): ?>
                    <span class="badge arms-badge-hod ms-2 fs-9 text-uppercase">HOD / Incharge</span>
                <?php elseif ($currentUser): ?>
                    <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25 ms-2 fs-9 text-uppercase">Nodal Officer</span>
                <?php endif; ?>
            </a>
        </div>

        <div class="d-flex align-items-center gap-2 gap-md-3">
            <?php if ($currentUser): ?>
                <?php if ($activeAnnualYear): ?>
                    <?php if (is_admin()): ?>
                        <a href="<?= base_url('annual-years.php') ?>" class="btn btn-sm btn-primary-subtle border border-primary border-opacity-25 text-primary fw-semibold fs-8 d-none d-sm-inline-flex align-items-center" title="Manage Current Reporting Year">
                            <i class="bi bi-calendar2-check-fill me-1"></i>Report Year: <?= htmlspecialchars($activeAnnualYear['year_label']) ?>
                        </a>
                    <?php else: ?>
                        <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25 py-2 px-2 fs-8 d-none d-sm-inline-flex align-items-center" title="Active Calendar Reporting Year">
                            <i class="bi bi-calendar2-check-fill me-1"></i>Report Year: <?= htmlspecialchars($activeAnnualYear['year_label']) ?>
                        </span>
                    <?php endif; ?>
                <?php endif; ?>

                <!-- User Chip (Links to My Profile) -->
                <a href="<?= base_url('profile.php') ?>" class="d-none d-md-flex align-items-center gap-2 ps-2 border-start text-decoration-none" title="My Profile">
                    <div class="arms-avatar <?= is_admin() ? 'bg-danger-subtle text-danger' : (is_director() ? 'bg-dark text-white' : (is_jdr() ? 'bg-warning-subtle text-warning-emphasis' : (is_hod() ? 'bg-info-subtle text-info-emphasis' : 'bg-primary-subtle text-primary'))) ?>">
                        <?= htmlspecialchars($initials) ?>
                    </div>
                    <div class="lh-sm">
                        <div class="fw-semibold text-dark fs-8"><?= htmlspecialchars($currentUser['full_name']) ?></div>
                        <div class="text-muted fs-9">
                            <?= is_admin() ? 'Administrator' : (is_director() ? 'Director' : (is_jdr() ? 'JDR Incharge' : (is_hod() ? 'HOD / Incharge' : 'Nodal Officer'))) ?>
                        </div>
                    </div>
                </a>

                <a href="<?= base_url('profile.php') ?>" class="btn btn-light border btn-sm px-2" title="My Profile">
                    <i class="bi bi-person-circle"></i>
                    <span class="d-none d-xl-inline ms-1">Profile</span>
                </a>

                <!-- Logout -->
                <a href="<?= base_url('logout.php') ?>" class="btn btn-outline-danger btn-sm px-2 px-md-3" title="Sign Out">
                    <i class="bi bi-box-arrow-right"></i>
                    <span class="d-none d-sm-inline ms-1">Logout</span>
                </a>
            <?php else: ?>
                <a href="<?= base_url('register.php') ?>" class="btn btn-outline-primary btn-sm px-3">
                    <i class="bi bi-person-plus me-1"></i> Register
                </a>
                <a href="<?= base_url('login.php') ?>" class="btn btn-primary btn-sm px-3">
                    <i class="bi bi-box-arrow-in-right me-1"></i> Sign In
                </a>
            <?php endif; ?>
        </div>
    </div>
</nav>

<div class="arms-shell d-flex flex-grow-1">
<?php if ($currentUser): ?>
    <?php include __DIR__ . '/sidebar.php'; ?>
<?php endif; ?>
<main class="arms-main flex-grow-1">
<?php
if ($currentUser && (is_nodal_officer() || is_hod())) {
    $bannerDeadline = get_submission_deadline();
    if ($bannerDeadline) {
        $bannerPassed = is_submission_deadline_passed($bannerDeadline);
        $bannerDays   = get_days_until_deadline($bannerDeadline);
        $bannerNote   = get_submission_deadline_note();
        $bannerFmt    = format_date($bannerDeadline);
        if ($bannerPassed) {
            $daysBadge = '<span class="badge bg-danger text-white ms-1">Deadline Passed</span>';
            $bannerCls = 'alert-danger border-danger';
            $bannerIcon = 'bi-lock-fill text-danger';
        } elseif ($bannerDays === 0) {
            $daysBadge = '<span class="badge bg-warning text-dark ms-1">Due Today</span>';
            $bannerCls = 'alert-warning border-warning';
            $bannerIcon = 'bi-exclamation-triangle-fill text-warning-emphasis';
        } elseif ($bannerDays !== null && $bannerDays <= 7) {
            $daysBadge = '<span class="badge bg-warning text-dark ms-1">' . $bannerDays . ' day' . ($bannerDays === 1 ? '' : 's') . ' left</span>';
            $bannerCls = 'alert-warning border-warning';
            $bannerIcon = 'bi-calendar-event-fill text-warning-emphasis';
        } else {
            $daysBadge = ($bannerDays !== null)
                ? '<span class="badge bg-primary text-white ms-1">' . $bannerDays . ' days left</span>'
                : '';
            $bannerCls = 'alert-info border-info';
            $bannerIcon = 'bi-calendar-event-fill text-primary';
        }
        ?>
        <div class="container-fluid pt-3 pb-0 no-print">
            <div class="alert <?= $bannerCls ?> border-start border-4 shadow-sm mb-3 py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2" role="alert" id="global-deadline-banner">
                <div class="d-flex align-items-start gap-2">
                    <i class="bi <?= $bannerIcon ?> fs-5 mt-1"></i>
                    <div class="small">
                        <?php if ($bannerPassed): ?>
                            <strong class="text-danger">Submission Deadline Passed: <?= htmlspecialchars($bannerFmt) ?></strong> <?= $daysBadge ?>
                            <div class="text-dark mt-1">
                                After this deadline, unsubmitted and draft module forms are <strong>locked</strong>. To enable editing and submit, open the module and submit a <strong>Request to Director</strong> with your reason for approval.
                            </div>
                        <?php else: ?>
                            <strong class="text-dark">Report Submission Deadline: <?= htmlspecialchars($bannerFmt) ?></strong> <?= $daysBadge ?>
                            <div class="text-dark mt-1">
                                Please complete and submit all assigned module reports on or before <strong><?= htmlspecialchars($bannerFmt) ?></strong>. After this date, modules will be locked and you will need to take <strong>Director approval</strong> to submit.
                            </div>
                        <?php endif; ?>
                        <?php if ($bannerNote): ?>
                            <div class="text-muted mt-1"><i class="bi bi-info-circle me-1"></i><?= htmlspecialchars($bannerNote) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }
}
?>
