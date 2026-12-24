<?php
/**
 * Application Sidebar Navigation
 * Non-overlapping, responsive dark slate navigation drawer.
 */
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/functions.php';

$user = get_current_user_data();
$isAdmin = is_admin();
$isDirector = is_director();
$isJdr = is_jdr();
$isHod = is_hod();
$isJdrDeptUser = $user ? is_jdr_department(
    !empty($user['department_id']) ? (int)$user['department_id'] : null,
    $user['department_code'] ?? null,
    $user['department'] ?? null,
    $user['department_reports_to'] ?? null
) : false;
$isHodReviewer = ($isHod && !$isJdrDeptUser);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);

function is_active(string $targetFile, string $currentPath): string {
    return (basename($currentPath) === basename($targetFile)) ? 'active' : '';
}

$sidebarMyModules = [];
$pendingUsersCount = 0;
$hodPendingCount = 0;
$jdrPendingCount = 0;
$adminSubmissionsCount = 0;
$adminJdrApprovedCount = 0;
$adminReviewQueueCount = 0;
$pendingLateReqCount = 0;
if ($user && !$isAdmin && !$isDirector && !$isJdr && !$isHodReviewer) {
    $sidebarMyModules = get_user_assigned_modules((int)$user['id']);
} elseif ($user && $isJdr) {
    $activeYr = get_current_annual_year();
    $jdrPendingCount = get_jdr_pending_count($activeYr ? (int)$activeYr['id'] : 0);
} elseif ($user && $isHodReviewer) {
    $deptId = (int)($user['department_id'] ?? 0);
    if ($deptId > 0) {
        $activeYr = get_current_annual_year();
        $hodPendingCount = get_hod_pending_count($deptId, $activeYr ? (int)$activeYr['id'] : 0);
    }
} elseif ($user && ($isAdmin || $isDirector)) {
    try {
        $dbSb = getDb();
        if ($dbSb) {
            $pendingUsersCount = (int)$dbSb->query("SELECT COUNT(*) FROM users WHERE approval_status = 'pending'")->fetchColumn();
            $pendingLateReqCount = get_pending_late_requests_count();
            $activeYr = get_current_annual_year();
            $activeYrId = $activeYr ? (int)$activeYr['id'] : 0;
            if ($isAdmin) {
                $unseenInfo = get_admin_unseen_submissions_info((int)$user['id'], $activeYrId);
                $adminSubmissionsCount = (int)$unseenInfo['total'];
                $adminJdrApprovedCount = (int)$unseenInfo['jdr_approved'];
            }
            if ($activeYrId > 0) {
                $stmtRevCnt = $dbSb->prepare("SELECT COUNT(*) FROM form_submissions WHERE annual_year_id = :yid AND status IN ('pending_hod', 'submitted', 'forwarded_to_jdr')");
                $stmtRevCnt->execute([':yid' => $activeYrId]);
                $adminReviewQueueCount = (int)$stmtRevCnt->fetchColumn();
            } else {
                $adminReviewQueueCount = (int)$dbSb->query("SELECT COUNT(*) FROM form_submissions WHERE status IN ('pending_hod', 'submitted', 'forwarded_to_jdr')")->fetchColumn();
            }
        }
    } catch (Throwable $e) {
        $pendingUsersCount = 0;
        $pendingLateReqCount = 0;
        $adminSubmissionsCount = 0;
        $adminJdrApprovedCount = 0;
        $adminReviewQueueCount = 0;
    }
}

$sbInitials = 'U';
if (!empty($user['full_name'])) {
    $parts = preg_split('/\s+/', trim($user['full_name']));
    $sbInitials = strtoupper(substr($parts[0], 0, 1) . (isset($parts[1]) ? substr($parts[1], 0, 1) : ''));
}
?>

<div class="arms-sidebar-backdrop no-print" id="sidebarBackdrop"></div>

<aside class="arms-sidebar flex-shrink-0 no-print" id="armsSidebar">
    <!-- Profile Header inside Sidebar -->
    <a href="<?= base_url('profile.php') ?>" class="arms-sidebar-profile text-decoration-none d-block" title="Edit My Profile">
        <div class="d-flex align-items-center gap-2">
            <div class="arms-avatar <?= $isAdmin ? 'bg-danger bg-opacity-25 text-danger border border-danger border-opacity-25' : ($isDirector ? 'bg-light bg-opacity-25 text-white border border-light border-opacity-25' : ($isJdr ? 'bg-warning bg-opacity-25 text-warning border border-warning border-opacity-25' : ($isHod ? 'bg-info bg-opacity-25 text-info border border-info border-opacity-25' : 'bg-primary bg-opacity-25 text-info border border-primary border-opacity-25'))) ?>">
                <?= htmlspecialchars($sbInitials) ?>
            </div>
            <div style="min-width: 0; flex: 1;">
                <div class="text-white fw-semibold fs-8 text-truncate"><?= htmlspecialchars($user['full_name'] ?? 'User') ?></div>
                <div class="fs-9 text-truncate">
                    <?php if ($isAdmin): ?>
                        <span class="text-danger-emphasis fw-semibold">Administrator</span>
                    <?php elseif ($isDirector): ?>
                        <span class="text-light fw-semibold">Director (Oversight)</span>
                    <?php elseif ($isJdr): ?>
                        <span class="text-warning fw-semibold">JDR Incharge</span>
                    <?php elseif ($isHod): ?>
                        <span class="text-info fw-semibold">HOD / Incharge<?= !empty($user['department']) ? ' &bull; ' . htmlspecialchars($user['department']) : '' ?></span>
                    <?php else: ?>
                        <span class="text-secondary">Nodal Officer<?= !empty($user['department']) ? ' &bull; ' . htmlspecialchars($user['department']) : '' ?></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </a>

    <ul class="nav nav-pills flex-column mb-auto">
        <li class="nav-heading">Overview</li>
        <li class="nav-item">
            <a href="<?= base_url('dashboard.php') ?>" class="nav-link <?= is_active('dashboard.php', $path) ?>">
                <i class="bi bi-grid-1x2-fill"></i>
                <span class="sidebar-link-text"><?= $isAdmin ? 'Admin Dashboard' : ($isDirector ? 'Director Dashboard' : ($isJdr ? 'JDR Dashboard' : ($isHod ? 'HOD / Incharge Dashboard' : 'My Dashboard'))) ?></span>
            </a>
        </li>
        <li class="nav-item">
            <a href="<?= base_url('profile.php') ?>" class="nav-link <?= is_active('profile.php', $path) ?>">
                <i class="bi bi-person-circle"></i>
                <span class="sidebar-link-text">My Profile</span>
            </a>
        </li>

        <?php if ($isAdmin): ?>
            <li class="nav-heading">Administration</li>
            <li class="nav-item">
                <a href="<?= base_url('users.php') ?>" class="nav-link <?= (is_active('users.php', $path) || is_active('user-edit.php', $path)) ? 'active' : '' ?>">
                    <i class="bi bi-people-fill"></i>
                    <span class="sidebar-link-text">Users Management</span>
                    <?php if ($pendingUsersCount > 0): ?>
                        <span class="badge bg-warning text-dark ms-auto fs-9"><?= $pendingUsersCount ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('departments.php') ?>" class="nav-link <?= is_active('departments.php', $path) ? 'active' : '' ?>">
                    <i class="bi bi-buildings-fill"></i>
                    <span class="sidebar-link-text">Departments</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('annual-years.php') ?>" class="nav-link <?= is_active('annual-years.php', $path) ? 'active' : '' ?>">
                    <i class="bi bi-calendar-range-fill"></i>
                    <span class="sidebar-link-text">Annual Years</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('modules.php') ?>" class="nav-link <?= (is_active('modules.php', $path) || is_active('module-builder.php', $path) || is_active('module-users.php', $path)) ? 'active' : '' ?>">
                    <i class="bi bi-boxes"></i>
                    <span class="sidebar-link-text">Modules & Manage Form</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('assignments.php') ?>" class="nav-link <?= is_active('assignments.php', $path) ? 'active' : '' ?>">
                    <i class="bi bi-building-check"></i>
                    <span class="sidebar-link-text">Assign Modules</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('module-submissions.php') ?>" class="nav-link <?= (is_active('module-submissions.php', $path) || is_active('submission-details.php', $path)) ? 'active' : '' ?>" title="<?= $adminSubmissionsCount ?> submission(s)<?= $adminJdrApprovedCount > 0 ? ' (' . $adminJdrApprovedCount . ' approved by JDR)' : '' ?>">
                    <i class="bi bi-inbox-fill"></i>
                    <span class="sidebar-link-text">Form Submissions</span>
                    <?php if ($adminSubmissionsCount > 0): ?>
                        <span class="badge <?= $adminJdrApprovedCount > 0 ? 'bg-success text-white' : 'bg-primary text-white' ?> ms-auto fs-9"><?= $adminSubmissionsCount ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('hod-reviews.php') ?>" class="nav-link <?= is_active('hod-reviews.php', $path) ?>" title="<?= $adminReviewQueueCount ?> pending review">
                    <i class="bi bi-clipboard2-check-fill"></i>
                    <span class="sidebar-link-text">Review Queue</span>
                    <?php if ($adminReviewQueueCount > 0): ?>
                        <span class="badge bg-warning text-dark ms-auto fs-9"><?= $adminReviewQueueCount ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('pending-submissions.php') ?>" class="nav-link <?= is_active('pending-submissions.php', $path) ? 'active' : '' ?>">
                    <i class="bi bi-hourglass-split"></i>
                    <span class="sidebar-link-text">Pending Submissions</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('director-requests.php') ?>" class="nav-link <?= is_active('director-requests.php', $path) ? 'active' : '' ?>">
                    <i class="bi bi-shield-check"></i>
                    <span class="sidebar-link-text">Late Requests</span>
                    <?php if ($pendingLateReqCount > 0): ?>
                        <span class="badge bg-danger text-white ms-auto fs-9"><?= $pendingLateReqCount ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('settings.php') ?>" class="nav-link <?= is_active('settings.php', $path) ? 'active' : '' ?>">
                    <i class="bi bi-gear-fill"></i>
                    <span class="sidebar-link-text">Settings &amp; Deadline</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('clear-submissions.php') ?>" class="nav-link <?= is_active('clear-submissions.php', $path) ? 'active' : '' ?>" title="Temporary testing tool to clear form submissions">
                    <i class="bi bi-trash3-fill text-danger"></i>
                    <span class="sidebar-link-text">Clear Submissions</span>
                    <span class="badge bg-danger bg-opacity-25 text-danger-emphasis border border-danger border-opacity-25 ms-auto fs-9">Temp</span>
                </a>
            </li>
        <?php elseif ($isDirector): ?>
            <li class="nav-heading">Director Oversight</li>
            <li class="nav-item">
                <a href="<?= base_url('pending-submissions.php') ?>" class="nav-link <?= is_active('pending-submissions.php', $path) ? 'active' : '' ?>">
                    <i class="bi bi-hourglass-split"></i>
                    <span class="sidebar-link-text">Pending Submissions</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('director-requests.php') ?>" class="nav-link <?= is_active('director-requests.php', $path) ? 'active' : '' ?>">
                    <i class="bi bi-unlock-fill"></i>
                    <span class="sidebar-link-text">Late Requests</span>
                    <?php if ($pendingLateReqCount > 0): ?>
                        <span class="badge bg-danger text-white ms-auto fs-9"><?= $pendingLateReqCount ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('hod-reviews.php') ?>" class="nav-link <?= is_active('hod-reviews.php', $path) ? 'active' : '' ?>">
                    <i class="bi bi-clipboard2-check-fill"></i>
                    <span class="sidebar-link-text">Review Queue</span>
                    <?php if ($adminReviewQueueCount > 0): ?>
                        <span class="badge bg-warning text-dark ms-auto fs-9"><?= $adminReviewQueueCount ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('module-submissions.php') ?>" class="nav-link <?= (is_active('module-submissions.php', $path) || is_active('submission-details.php', $path)) ? 'active' : '' ?>">
                    <i class="bi bi-inbox-fill"></i>
                    <span class="sidebar-link-text">Form Submissions</span>
                </a>
            </li>
            <li class="nav-heading">Directory (View-Only)</li>
            <li class="nav-item">
                <a href="<?= base_url('users.php') ?>" class="nav-link <?= is_active('users.php', $path) ? 'active' : '' ?>">
                    <i class="bi bi-people-fill"></i>
                    <span class="sidebar-link-text">Users Directory</span>
                    <?php if ($pendingUsersCount > 0): ?>
                        <span class="badge bg-warning text-dark ms-auto fs-9"><?= $pendingUsersCount ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('departments.php') ?>" class="nav-link <?= is_active('departments.php', $path) ? 'active' : '' ?>">
                    <i class="bi bi-buildings-fill"></i>
                    <span class="sidebar-link-text">Departments</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('annual-years.php') ?>" class="nav-link <?= is_active('annual-years.php', $path) ? 'active' : '' ?>">
                    <i class="bi bi-calendar-range-fill"></i>
                    <span class="sidebar-link-text">Annual Years</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('modules.php') ?>" class="nav-link <?= is_active('modules.php', $path) ? 'active' : '' ?>">
                    <i class="bi bi-boxes"></i>
                    <span class="sidebar-link-text">Modules &amp; Reports</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('assignments.php') ?>" class="nav-link <?= is_active('assignments.php', $path) ? 'active' : '' ?>">
                    <i class="bi bi-building-check"></i>
                    <span class="sidebar-link-text">Module Assignments</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="<?= base_url('settings.php') ?>" class="nav-link <?= is_active('settings.php', $path) ? 'active' : '' ?>">
                    <i class="bi bi-calendar-event-fill"></i>
                    <span class="sidebar-link-text">Deadline Settings</span>
                </a>
            </li>
        <?php elseif ($isJdr): ?>
            <li class="nav-heading">JDR Approval Office</li>
            <li class="nav-item">
                <a href="<?= base_url('hod-reviews.php') ?>" class="nav-link <?= (is_active('hod-reviews.php', $path) || is_active('submission-details.php', $path)) ? 'active' : '' ?>">
                    <i class="bi bi-patch-check-fill"></i>
                    <span class="sidebar-link-text">JDR Approval Queue</span>
                    <?php if ($jdrPendingCount > 0): ?>
                        <span class="badge bg-warning text-dark ms-auto fs-9"><?= $jdrPendingCount ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="nav-heading">Archives</li>
            <li class="nav-item">
                <a href="<?= base_url('hod-reviews.php?view=previous') ?>" class="nav-link">
                    <i class="bi bi-archive-fill"></i>
                    <span class="sidebar-link-text">Previous Reports</span>
                </a>
            </li>
        <?php elseif ($isHodReviewer): ?>
            <li class="nav-heading">Department Review</li>
            <li class="nav-item">
                <a href="<?= base_url('hod-reviews.php') ?>" class="nav-link <?= (is_active('hod-reviews.php', $path) || is_active('submission-details.php', $path)) ? 'active' : '' ?>">
                    <i class="bi bi-clipboard2-check-fill"></i>
                    <span class="sidebar-link-text">Review Submissions</span>
                    <?php if ($hodPendingCount > 0): ?>
                        <span class="badge bg-warning text-dark ms-auto fs-9"><?= $hodPendingCount ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="nav-heading">Archives</li>
            <li class="nav-item">
                <a href="<?= base_url('hod-reviews.php?view=previous') ?>" class="nav-link">
                    <i class="bi bi-archive-fill"></i>
                    <span class="sidebar-link-text">Previous Reports</span>
                </a>
            </li>
        <?php else: ?>
            <?php
            $currentModuleId = (basename($path) === 'module-view.php' && isset($_GET['module_id'])) ? (int)$_GET['module_id'] : 0;
            $parentGroups = [];
            foreach ($sidebarMyModules as $sm) {
                $pid = (int)($sm['parent_id'] ?? 0);
                if ($pid > 0 && !empty($sm['parent_module_name'])) {
                    if (!isset($parentGroups[$pid])) {
                        $parentGroups[$pid] = [
                            'type' => 'group',
                            'id' => $pid,
                            'name' => (string)$sm['parent_module_name'],
                            'icon' => !empty($sm['parent_module_icon']) ? (string)$sm['parent_module_icon'] : 'bi-layers',
                            'self_module' => null,
                            'children' => [],
                        ];
                    }
                    $parentGroups[$pid]['children'][] = $sm;
                }
            }

            $sidebarModuleEntries = [];
            $addedGroupIds = [];
            foreach ($sidebarMyModules as $sm) {
                $mid = (int)$sm['id'];
                $pid = (int)($sm['parent_id'] ?? 0);
                if ($pid > 0 && isset($parentGroups[$pid])) {
                    if (!isset($addedGroupIds[$pid])) {
                        $sidebarModuleEntries[] = &$parentGroups[$pid];
                        $addedGroupIds[$pid] = true;
                    }
                    continue;
                }
                if (isset($parentGroups[$mid])) {
                    $parentGroups[$mid]['self_module'] = $sm;
                    if (!isset($addedGroupIds[$mid])) {
                        $sidebarModuleEntries[] = &$parentGroups[$mid];
                        $addedGroupIds[$mid] = true;
                    }
                    continue;
                }
                $sidebarModuleEntries[] = [
                    'type' => 'single',
                    'module' => $sm,
                ];
            }
            ?>
            <li class="nav-heading">My Assigned Modules (<?= count($sidebarMyModules) ?>)</li>
            <?php if (empty($sidebarMyModules)): ?>
                <li class="nav-item px-3 py-2 text-secondary fs-8 fst-italic">No modules assigned yet</li>
            <?php else: ?>
                <?php foreach ($sidebarModuleEntries as $entry): ?>
                    <?php if ($entry['type'] === 'single'): ?>
                        <?php $sm = $entry['module']; $isCurrentMod = ($currentModuleId > 0 && $currentModuleId === (int)$sm['id']); ?>
                        <li class="nav-item">
                            <a href="<?= base_url('module-view.php?module_id=' . (int)$sm['id']) ?>" class="nav-link <?= $isCurrentMod ? 'active' : '' ?>">
                                <i class="bi <?= htmlspecialchars($sm['icon'] ?: 'bi-box-seam') ?>"></i>
                                <span class="sidebar-link-text"><?= htmlspecialchars($sm['name']) ?></span>
                            </a>
                        </li>
                    <?php else: ?>
                        <?php
                        $grpId = (int)$entry['id'];
                        $collapseId = 'sbParentMod' . $grpId;
                        $selfMod = $entry['self_module'];
                        $groupItemCount = count($entry['children']) + ($selfMod ? 1 : 0);
                        $hasActiveChild = ($selfMod && $currentModuleId === (int)$selfMod['id']);
                        if (!$hasActiveChild) {
                            foreach ($entry['children'] as $childMod) {
                                if ($currentModuleId > 0 && $currentModuleId === (int)$childMod['id']) {
                                    $hasActiveChild = true;
                                    break;
                                }
                            }
                        }
                        ?>
                        <li class="nav-item">
                            <a class="nav-link arms-sidebar-parent-toggle <?= $hasActiveChild ? 'has-active' : '' ?>"
                               data-bs-toggle="collapse"
                               href="#<?= $collapseId ?>"
                               role="button"
                               aria-expanded="true"
                               aria-controls="<?= $collapseId ?>">
                                <i class="bi <?= htmlspecialchars($entry['icon']) ?>"></i>
                                <span class="sidebar-link-text"><?= htmlspecialchars($entry['name']) ?></span>
                                <span class="d-inline-flex align-items-center gap-1 ms-auto flex-shrink-0">
                                    <span class="badge bg-secondary bg-opacity-25 text-light fs-9"><?= $groupItemCount ?></span>
                                    <i class="bi bi-chevron-down arms-sidebar-chevron"></i>
                                </span>
                            </a>
                            <div class="collapse show" id="<?= $collapseId ?>">
                                <ul class="nav flex-column arms-sidebar-submenu">
                                    <?php if ($selfMod): ?>
                                        <?php $isSelfActive = ($currentModuleId > 0 && $currentModuleId === (int)$selfMod['id']); ?>
                                        <li class="nav-item">
                                            <a href="<?= base_url('module-view.php?module_id=' . (int)$selfMod['id']) ?>" class="nav-link arms-sidebar-sublink <?= $isSelfActive ? 'active' : '' ?>">
                                                <i class="bi <?= htmlspecialchars($selfMod['icon'] ?: 'bi-box-seam') ?>"></i>
                                                <span class="sidebar-link-text"><?= htmlspecialchars($selfMod['name']) ?> <span class="opacity-75 fs-9">(Main)</span></span>
                                            </a>
                                        </li>
                                    <?php endif; ?>
                                    <?php foreach ($entry['children'] as $childMod): ?>
                                        <?php $isChildActive = ($currentModuleId > 0 && $currentModuleId === (int)$childMod['id']); ?>
                                        <li class="nav-item">
                                            <a href="<?= base_url('module-view.php?module_id=' . (int)$childMod['id']) ?>" class="nav-link arms-sidebar-sublink <?= $isChildActive ? 'active' : '' ?>">
                                                <i class="bi <?= htmlspecialchars($childMod['icon'] ?: 'bi-file-earmark-text') ?>"></i>
                                                <span class="sidebar-link-text"><?= htmlspecialchars($childMod['name']) ?></span>
                                            </a>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        </li>
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>
            <li class="nav-heading">Archives</li>
            <li class="nav-item">
                <a href="<?= base_url('dashboard.php#previous-annual-reports') ?>" class="nav-link">
                    <i class="bi bi-archive-fill"></i>
                    <span class="sidebar-link-text">Previous Reports</span>
                </a>
            </li>
        <?php endif; ?>
    </ul>

    <div class="arms-sidebar-footer">
        <div class="d-flex justify-content-between align-items-center">
            <span class="text-light fw-semibold">ARMS v<?= APP_VERSION ?></span>
            <span class="badge bg-secondary bg-opacity-25 text-light border border-secondary border-opacity-25 fs-9">
                <?= $isAdmin ? 'Admin' : ($isDirector ? 'Director' : ($isJdr ? 'JDR Incharge' : ($isHod ? 'HOD / Incharge' : 'Nodal Officer'))) ?>
            </span>
        </div>
    </div>
</aside>
