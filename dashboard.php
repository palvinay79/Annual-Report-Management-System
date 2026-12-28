<?php
/**
 * Role-Based Dashboard
 * Admin (Administrator): Full overview of users, departments, annual years, modules, assignments, and submissions.
 * JDR Incharge: Cross-department final approval queue (including direct submissions from the JDR department).
 * HOD / Incharge: Review department Nodal Officer submissions, return or forward to JDR Incharge, and track JDR outcomes.
 * Nodal Officer: Fill assigned department modules for the active calendar year and track HOD / JDR approval status.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/form_helpers.php';

require_login();

$user = get_current_user_data();
$isAdmin = is_admin();
$isDirector = is_director();
$isJdr = is_jdr();
$isHod = is_hod();
$isJdrDeptUser = is_jdr_department(
    isset($user['department_id']) ? (int)$user['department_id'] : null,
    $user['department_code'] ?? null,
    $user['department'] ?? null,
    $user['department_reports_to'] ?? null
);
$isHodReviewer = ($isHod && !$isJdrDeptUser);
$db = getDb();

$currentYear   = get_current_annual_year();
$currentYearId = $currentYear ? (int)$currentYear['id'] : 0;
$previousReports = [];
$hodPendingQueue = [];
$hodStats = ['pending' => 0, 'returned' => 0, 'forwarded' => 0, 'returned_jdr' => 0, 'jdr_approved' => 0, 'nodal_count' => 0];
$hodDeptModules = [];
$jdrQueue = [];
$jdrStats = ['pending' => 0, 'returned' => 0, 'approved' => 0, 'total' => 0, 'direct_pending' => 0];
$submissionDeadline = get_submission_deadline();
$deadlineNote = get_submission_deadline_note();
$daysUntilDeadline = get_days_until_deadline($submissionDeadline);
$deadlinePassed = is_submission_deadline_passed($submissionDeadline);
$pendingLateRequestsCount = 0;
$pendingLateRequestsList = [];
$pendingGaps = ['rows' => [], 'summary' => ['total_expected' => 0, 'not_started' => 0, 'draft' => 0, 'returned' => 0, 'pending_hod' => 0, 'pending_jdr' => 0, 'jdr_approved' => 0]];
$directorJdrQueue = [];
$myLateRequests = [];
$myLateReqByMod = [];
$hodApprovedByMod = [];
$requestableModules = [];
$hasPendingMyReq = false;
$nodalPublishedCount = 0;
$nodalSubmittedCount = 0;

// Handle late submission approval request directly from Dashboard (Nodal Officer / HOD / Incharge)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'request_director_approval') {
    if ($isAdmin || $isDirector || $isJdr || (!$isHod && !is_nodal_officer())) {
        header('Location: ' . base_url('dashboard.php?error=' . urlencode('Only Nodal Officers and HOD / Incharge accounts can submit late approval requests.')));
        exit;
    }
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        header('Location: ' . base_url('dashboard.php?error=' . urlencode('Invalid security token. Please refresh and try again.')) . '#submission-deadline-card');
        exit;
    }
    if ($currentYearId <= 0 || !$submissionDeadline || !$deadlinePassed) {
        header('Location: ' . base_url('dashboard.php?error=' . urlencode('Director approval requests are only available after the submission deadline has passed.')) . '#submission-deadline-card');
        exit;
    }

    $reqModuleId = (int)($_POST['module_id'] ?? 0);
    $reqReason = trim((string)($_POST['reason'] ?? ''));

    if ($reqModuleId <= 0) {
        header('Location: ' . base_url('dashboard.php?error=' . urlencode('Please select a module for your approval request.')) . '#submission-deadline-card');
        exit;
    }
    if ($reqReason === '') {
        header('Location: ' . base_url('dashboard.php?error=' . urlencode('Please provide a clear reason why the submission could not be completed before the deadline.')) . '#submission-deadline-card');
        exit;
    }
    if (function_exists('mb_strlen') ? mb_strlen($reqReason) > 2000 : strlen($reqReason) > 2000) {
        header('Location: ' . base_url('dashboard.php?error=' . urlencode('Reason must be 2,000 characters or fewer.')) . '#submission-deadline-card');
        exit;
    }

    $deptId = (int)($user['department_id'] ?? 0);
    $canReqMod = false;
    if ($isHodReviewer) {
        if ($deptId > 0) {
            $stmtChkMod = $db->prepare("
                SELECT 1
                FROM department_module_assignments dma
                JOIN modules m ON m.id = dma.module_id AND m.is_active = 1
                WHERE dma.department_id = :did AND dma.module_id = :mid
                LIMIT 1
            ");
            $stmtChkMod->execute([':did' => $deptId, ':mid' => $reqModuleId]);
            $canReqMod = (bool)$stmtChkMod->fetchColumn();
        }
    } else {
        $canReqMod = user_can_access_module($db, (int)$user['id'], $reqModuleId);
    }

    if (!$canReqMod) {
        header('Location: ' . base_url('dashboard.php?error=' . urlencode('You do not have access to request approval for that module.')) . '#submission-deadline-card');
        exit;
    }

    // Check if already pending
    $stmtDup = $db->prepare("
        SELECT id FROM late_submission_requests
        WHERE user_id = :uid AND module_id = :mid AND annual_year_id = :yid AND status = 'pending'
        LIMIT 1
    ");
    $stmtDup->execute([':uid' => (int)$user['id'], ':mid' => $reqModuleId, ':yid' => $currentYearId]);
    if ($stmtDup->fetchColumn()) {
        header('Location: ' . base_url('dashboard.php?error=' . urlencode('You already have a pending Director approval request for this module.')) . '#submission-deadline-card');
        exit;
    }

    // Check if already actively approved
    $existingApproval = has_active_director_approval($db, (int)$user['id'], $reqModuleId, $currentYearId);
    if (!empty($existingApproval['approved'])) {
        header('Location: ' . base_url('dashboard.php?msg=' . urlencode('This module already has active Director approval and is unlocked for editing.')) . '#submission-deadline-card');
        exit;
    }

    $stmtIns = $db->prepare("
        INSERT INTO late_submission_requests (user_id, department_id, module_id, annual_year_id, reason, status, created_at)
        VALUES (:uid, :did, :mid, :yid, :reason, 'pending', :created_at)
    ");
    $stmtIns->execute([
        ':uid'        => (int)$user['id'],
        ':did'        => $deptId > 0 ? $deptId : null,
        ':mid'        => $reqModuleId,
        ':yid'        => $currentYearId,
        ':reason'     => $reqReason,
        ':created_at' => date('Y-m-d H:i:s'),
    ]);

    header('Location: ' . base_url('dashboard.php?msg=' . urlencode('Your late submission request has been sent to the Director for review.')) . '#submission-deadline-card');
    exit;
}

$unseenSubsInfo = ['total' => 0, 'jdr_approved' => 0];
if ($isAdmin || $isDirector) {
    $stats = get_admin_stats();
    $pendingLateRequestsCount = get_pending_late_requests_count();
    $pendingGaps = get_pending_submission_gaps($db, $currentYearId);
    if ($isAdmin) {
        $unseenSubsInfo = get_admin_unseen_submissions_info((int)$user['id'], $currentYearId);
    }
    if ($isDirector) {
        try {
            $pendingLateRequestsList = $db->query("
                SELECT lsr.*,
                       u.full_name AS user_name, u.email AS user_email,
                       d.name AS dept_name,
                       m.name AS module_name,
                       pm.name AS parent_module_name
                FROM late_submission_requests lsr
                JOIN users u ON u.id = lsr.user_id
                LEFT JOIN departments d ON d.id = lsr.department_id
                JOIN modules m ON m.id = lsr.module_id
                LEFT JOIN modules pm ON pm.id = m.parent_id
                WHERE lsr.status = 'pending'
                ORDER BY lsr.id DESC
                LIMIT 6
            ")->fetchAll();
        } catch (Throwable $e) {
            $pendingLateRequestsList = [];
        }

        $stmtDJ = $db->prepare("
            SELECT s.*,
                   u.full_name AS user_name, u.email AS user_email, u.department_id AS user_dept_id,
                   d.name AS dept_name, d.code AS dept_code, d.reports_to AS dept_reports_to,
                   m.name AS module_name,
                   pm.name AS parent_module_name
            FROM form_submissions s
            JOIN users u ON u.id = s.user_id
            LEFT JOIN departments d ON d.id = u.department_id
            JOIN modules m ON m.id = s.module_id
            LEFT JOIN modules pm ON pm.id = m.parent_id
            WHERE s.annual_year_id = :yid
              AND s.status IN ('forwarded_to_jdr', 'returned_by_jdr', 'jdr_approved')
            ORDER BY
                CASE s.status WHEN 'forwarded_to_jdr' THEN 0 WHEN 'returned_by_jdr' THEN 1 WHEN 'jdr_approved' THEN 2 ELSE 3 END ASC,
                s.updated_at DESC
            LIMIT 8
        ");
        $stmtDJ->execute([':yid' => $currentYearId]);
        $directorJdrQueue = $stmtDJ->fetchAll();
    }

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
               pm.name AS parent_module_name,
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
        LEFT JOIN modules pm ON pm.id = m.parent_id
        LEFT JOIN forms f ON f.module_id = m.id
        ORDER BY COALESCE(pm.display_order, m.display_order, 0) ASC,
                 COALESCE(pm.name, m.name) ASC,
                 CASE WHEN m.parent_id IS NULL THEN 0 ELSE 1 END ASC,
                 COALESCE(m.display_order, 0) ASC,
                 m.name ASC
    ");
    $stmtMods->execute([':cur_yid' => $currentYearId]);
    $allModules = $stmtMods->fetchAll();
} elseif ($isJdr) {
    $stmtJStats = $db->prepare("
        SELECT s.status, d.code AS dept_code, d.name AS dept_name, d.reports_to AS dept_reports_to, COUNT(*) AS cnt
        FROM form_submissions s
        JOIN users u ON u.id = s.user_id
        LEFT JOIN departments d ON d.id = u.department_id
        WHERE s.annual_year_id = :yid
          AND s.status IN ('forwarded_to_jdr', 'returned_by_jdr', 'jdr_approved')
        GROUP BY s.status, d.code, d.name, d.reports_to
    ");
    $stmtJStats->execute([':yid' => $currentYearId]);
    foreach ($stmtJStats->fetchAll() as $jr) {
        $cnt = (int)$jr['cnt'];
        $jdrStats['total'] += $cnt;
        if ($jr['status'] === 'forwarded_to_jdr') {
            $jdrStats['pending'] += $cnt;
            if (is_jdr_department(null, $jr['dept_code'] ?? null, $jr['dept_name'] ?? null, $jr['dept_reports_to'] ?? null)) {
                $jdrStats['direct_pending'] += $cnt;
            }
        } elseif ($jr['status'] === 'returned_by_jdr') {
            $jdrStats['returned'] += $cnt;
        } elseif ($jr['status'] === 'jdr_approved') {
            $jdrStats['approved'] += $cnt;
        }
    }

    $stmtJQueue = $db->prepare("
        SELECT s.*,
               u.full_name AS user_name, u.email AS user_email, u.department_id AS user_dept_id,
               d.name AS dept_name, d.code AS dept_code, d.reports_to AS dept_reports_to,
               m.name AS module_name, m.code AS module_code,
               pm.name AS parent_module_name,
               ay.year_label AS annual_year_label
        FROM form_submissions s
        JOIN users u ON u.id = s.user_id
        LEFT JOIN departments d ON d.id = u.department_id
        JOIN modules m ON m.id = s.module_id
        LEFT JOIN modules pm ON pm.id = m.parent_id
        LEFT JOIN annual_years ay ON ay.id = s.annual_year_id
        WHERE s.annual_year_id = :yid
          AND s.status IN ('forwarded_to_jdr', 'returned_by_jdr', 'jdr_approved')
        ORDER BY
            CASE s.status WHEN 'forwarded_to_jdr' THEN 0 WHEN 'returned_by_jdr' THEN 1 WHEN 'jdr_approved' THEN 2 ELSE 3 END ASC,
            s.updated_at DESC
        LIMIT 12
    ");
    $stmtJQueue->execute([':yid' => $currentYearId]);
    $jdrQueue = $stmtJQueue->fetchAll();

    $stmtPrev = $db->query("
        SELECT s.id AS submission_id, s.module_id, s.annual_year_id, s.status, s.submitted_at, s.updated_at,
               u.full_name AS user_name, d.name AS dept_name,
               m.name AS module_name, m.code AS module_code, m.icon AS module_icon,
               ay.year_label AS annual_year_label
        FROM form_submissions s
        JOIN users u ON u.id = s.user_id
        LEFT JOIN departments d ON d.id = u.department_id
        JOIN annual_years ay ON ay.id = s.annual_year_id
        JOIN modules m ON m.id = s.module_id
        WHERE ay.is_current = 0
          AND s.status IN ('forwarded_to_jdr', 'returned_by_jdr', 'jdr_approved')
        ORDER BY ay.year_label DESC, d.name ASC, m.name ASC
    ");
    $previousReports = $stmtPrev->fetchAll();
} elseif ($isHodReviewer) {
    $hodDeptId = (int)($user['department_id'] ?? 0);
    if ($hodDeptId > 0) {
        $stmtNodalCnt = $db->prepare("SELECT COUNT(*) FROM users WHERE department_id = :did AND role IN ('NODAL_OFFICER', 'USER') AND approval_status = 'approved' AND is_active = 1");
        $stmtNodalCnt->execute([':did' => $hodDeptId]);
        $hodStats['nodal_count'] = (int)$stmtNodalCnt->fetchColumn();

        $stmtHStats = $db->prepare("
            SELECT s.status, COUNT(*) AS cnt
            FROM form_submissions s
            JOIN users u ON u.id = s.user_id
            WHERE u.department_id = :did AND s.annual_year_id = :yid
            GROUP BY s.status
        ");
        $stmtHStats->execute([':did' => $hodDeptId, ':yid' => $currentYearId]);
        foreach ($stmtHStats->fetchAll() as $hr) {
            if ($hr['status'] === 'pending_hod' || $hr['status'] === 'submitted') {
                $hodStats['pending'] += (int)$hr['cnt'];
            } elseif ($hr['status'] === 'returned_by_hod') {
                $hodStats['returned'] += (int)$hr['cnt'];
            } elseif ($hr['status'] === 'forwarded_to_jdr') {
                $hodStats['forwarded'] += (int)$hr['cnt'];
            } elseif ($hr['status'] === 'returned_by_jdr') {
                $hodStats['returned_jdr'] += (int)$hr['cnt'];
            } elseif ($hr['status'] === 'jdr_approved') {
                $hodStats['jdr_approved'] += (int)$hr['cnt'];
            }
        }

        $stmtQueue = $db->prepare("
            SELECT s.*,
                   u.full_name AS user_name, u.email AS user_email,
                   m.name AS module_name, m.code AS module_code,
                   pm.name AS parent_module_name,
                   ay.year_label AS annual_year_label
            FROM form_submissions s
            JOIN users u ON u.id = s.user_id
            JOIN modules m ON m.id = s.module_id
            LEFT JOIN modules pm ON pm.id = m.parent_id
            LEFT JOIN annual_years ay ON ay.id = s.annual_year_id
            WHERE u.department_id = :did AND s.annual_year_id = :yid
            ORDER BY
                CASE s.status
                    WHEN 'pending_hod' THEN 0
                    WHEN 'submitted' THEN 1
                    WHEN 'returned_by_jdr' THEN 2
                    WHEN 'returned_by_hod' THEN 3
                    WHEN 'forwarded_to_jdr' THEN 4
                    WHEN 'jdr_approved' THEN 5
                    ELSE 6
                END ASC,
                s.updated_at DESC
            LIMIT 10
        ");
        $stmtQueue->execute([':did' => $hodDeptId, ':yid' => $currentYearId]);
        $hodPendingQueue = $stmtQueue->fetchAll();

        $stmtDMods = $db->prepare("
            SELECT m.*,
                   pm.name AS parent_module_name,
                   f.status AS form_status,
                   (SELECT COUNT(*) FROM form_submissions fs JOIN users u2 ON u2.id = fs.user_id WHERE fs.module_id = m.id AND u2.department_id = :did2 AND fs.annual_year_id = :yid2) AS dept_sub_count
            FROM department_module_assignments dma
            JOIN modules m ON m.id = dma.module_id AND m.is_active = 1
            LEFT JOIN modules pm ON pm.id = m.parent_id
            LEFT JOIN forms f ON f.module_id = m.id
            WHERE dma.department_id = :did
            ORDER BY COALESCE(pm.display_order, m.display_order, 0) ASC,
                     COALESCE(pm.name, m.name) ASC,
                     CASE WHEN m.parent_id IS NULL THEN 0 ELSE 1 END ASC,
                     COALESCE(m.display_order, 0) ASC,
                     m.name ASC
        ");
        $stmtDMods->execute([':did' => $hodDeptId, ':did2' => $hodDeptId, ':yid2' => $currentYearId]);
        $hodDeptModules = $stmtDMods->fetchAll();

        $stmtPrev = $db->prepare("
            SELECT s.id AS submission_id, s.module_id, s.annual_year_id, s.status, s.submitted_at, s.updated_at,
                   u.full_name AS user_name, m.name AS module_name, m.code AS module_code, m.icon AS module_icon,
                   ay.year_label AS annual_year_label
            FROM form_submissions s
            JOIN users u ON u.id = s.user_id
            JOIN annual_years ay ON ay.id = s.annual_year_id
            JOIN modules m ON m.id = s.module_id
            WHERE u.department_id = :did AND ay.is_current = 0
            ORDER BY ay.year_label DESC, m.name ASC
        ");
        $stmtPrev->execute([':did' => $hodDeptId]);
        $previousReports = $stmtPrev->fetchAll();
    }
} else {
    $stmtMyMods = $db->prepare("
        SELECT m.*,
               pm.name AS parent_module_name,
               dma.assigned_at,
               d.name AS department_name,
               d.code AS department_code,
               f.id AS form_id,
               f.status AS form_status,
               (SELECT COUNT(*) FROM form_fields ff WHERE ff.form_id = f.id AND ff.is_active = 1) AS fields_count,
               fs.id AS submission_id,
               fs.status AS submission_status,
               fs.is_editable AS submission_editable,
               fs.hod_remarks AS hod_remarks,
               fs.hod_reviewed_at AS hod_reviewed_at,
               fs.jdr_remarks AS jdr_remarks,
               fs.jdr_reviewed_at AS jdr_reviewed_at,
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
        LEFT JOIN modules pm ON pm.id = m.parent_id
        LEFT JOIN forms f ON f.module_id = m.id
        LEFT JOIN form_submissions fs ON fs.module_id = m.id AND fs.user_id = :uid AND fs.annual_year_id = :cur_yid
        WHERE u.id = :uid2
        ORDER BY COALESCE(pm.display_order, m.display_order, 0) ASC,
                 COALESCE(pm.name, m.name) ASC,
                 CASE WHEN m.parent_id IS NULL THEN 0 ELSE 1 END ASC,
                 COALESCE(m.display_order, 0) ASC,
                 m.name ASC
    ");
    $stmtMyMods->execute([
        ':uid'     => $user['id'],
        ':uid2'    => $user['id'],
        ':uid3'    => $user['id'],
        ':cur_yid' => $currentYearId,
    ]);
    $myModules = $stmtMyMods->fetchAll();

    // Fetch user's Previous Calendar Year reports (strictly read-only archive)
    $stmtPrev = $db->prepare("
        SELECT s.id AS submission_id,
               s.module_id,
               s.annual_year_id,
               s.status,
               s.submitted_at,
               s.updated_at,
               m.name AS module_name, m.icon AS module_icon,
               pm.name AS parent_module_name,
               ay.year_label AS annual_year_label
        FROM form_submissions s
        JOIN annual_years ay ON ay.id = s.annual_year_id
        JOIN modules m ON m.id = s.module_id
        LEFT JOIN modules pm ON pm.id = m.parent_id
        WHERE s.user_id = :uid AND ay.is_current = 0
        ORDER BY ay.year_label DESC, m.name ASC
    ");
    $stmtPrev->execute([':uid' => $user['id']]);
    $previousReports = $stmtPrev->fetchAll();
}

// Fetch late submission request history & build requestable module list for Nodal Officers and HOD / Incharge
if (!$isAdmin && !$isDirector && !$isJdr && ($isHod || is_nodal_officer()) && $currentYearId > 0) {
    try {
        $stmtMyReqs = $db->prepare("
            SELECT lsr.*,
                   m.name AS module_name,
                   pm.name AS parent_module_name,
                   d.full_name AS director_name
            FROM late_submission_requests lsr
            JOIN modules m ON m.id = lsr.module_id
            LEFT JOIN modules pm ON pm.id = m.parent_id
            LEFT JOIN users d ON d.id = lsr.director_id
            WHERE lsr.user_id = :uid AND lsr.annual_year_id = :yid
            ORDER BY lsr.id DESC
        ");
        $stmtMyReqs->execute([':uid' => (int)$user['id'], ':yid' => $currentYearId]);
        $myLateRequests = $stmtMyReqs->fetchAll();
        foreach ($myLateRequests as $lr) {
            $mid = (int)$lr['module_id'];
            if (!isset($myLateReqByMod[$mid])) {
                $myLateReqByMod[$mid] = $lr;
            }
            if (($lr['status'] ?? '') === 'pending') {
                $hasPendingMyReq = true;
            }
        }
    } catch (Throwable $e) {
        $myLateRequests = [];
    }

    $userDeptId = (int)($user['department_id'] ?? 0);
    if ($isHodReviewer) {
        foreach ($hodDeptModules as $dm) {
            $dmId = (int)$dm['id'];
            $dmActiveApproved = false;
            if ($deadlinePassed) {
                $ap = has_active_director_approval($db, (int)$user['id'], $dmId, $currentYearId);
                if (!empty($ap['approved'])) {
                    $dmActiveApproved = true;
                    $hodApprovedByMod[$dmId] = $ap['request'];
                }
                $latestReq = $myLateReqByMod[$dmId] ?? null;
                $isPendingReq = ($latestReq && ($latestReq['status'] ?? '') === 'pending');
                if (!$dmActiveApproved && !$isPendingReq) {
                    $requestableModules[] = [
                        'id'     => $dmId,
                        'name'   => $dm['name'],
                        'parent' => $dm['parent_module_name'] ?? '',
                        'label'  => !empty($dm['parent_module_name']) ? ($dm['parent_module_name'] . ' — ' . $dm['name']) : $dm['name'],
                        'status' => $latestReq['status'] ?? null,
                    ];
                }
            }
        }
    } else {
        $workflowLockedStatuses = ['pending_hod', 'forwarded_to_jdr', 'jdr_approved', 'submitted'];
        foreach ($myModules as $mRow) {
            $mId = (int)$mRow['id'];
            $isPub = (($mRow['form_status'] ?? '') === 'published');
            $subSt = $mRow['submission_status'] ?? null;
            if ($isPub) {
                $nodalPublishedCount++;
                if ($subSt && in_array($subSt, $workflowLockedStatuses, true) && (int)($mRow['submission_editable'] ?? 0) === 0) {
                    $nodalSubmittedCount++;
                }
            }
            if ($deadlinePassed && $isPub) {
                $subArr = $subSt ? ['status' => $subSt, 'is_editable' => (int)($mRow['submission_editable'] ?? 0)] : null;
                $dlInfo = is_module_locked_by_deadline($db, (int)$user['id'], $mId, $currentYearId, $subArr);
                if (!empty($dlInfo['approved'])) {
                    $hodApprovedByMod[$mId] = $dlInfo['request'];
                } elseif (!empty($dlInfo['locked'])) {
                    $latestReq = $myLateReqByMod[$mId] ?? null;
                    $isPendingReq = ($latestReq && ($latestReq['status'] ?? '') === 'pending');
                    if (!$isPendingReq) {
                        $requestableModules[] = [
                            'id'     => $mId,
                            'name'   => $mRow['name'],
                            'parent' => $mRow['parent_module_name'] ?? '',
                            'label'  => !empty($mRow['parent_module_name']) ? ($mRow['parent_module_name'] . ' — ' . $mRow['name']) : $mRow['name'],
                            'status' => $latestReq['status'] ?? null,
                        ];
                    }
                }
            }
        }
    }
}

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <!-- Modern Hero Welcome Banner -->
    <div class="arms-hero-banner d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div class="position-relative" style="z-index: 1;">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                <?php if ($isAdmin): ?>
                    <span class="badge bg-danger bg-opacity-75 text-white text-uppercase"><i class="bi bi-shield-fill me-1"></i>Administrator</span>
                <?php elseif ($isDirector): ?>
                    <span class="badge bg-light text-dark text-uppercase"><i class="bi bi-eye-fill me-1"></i>Director &bull; View-Only Oversight</span>
                <?php elseif ($isJdr): ?>
                    <span class="badge bg-warning text-dark text-uppercase"><i class="bi bi-patch-check-fill me-1"></i>JDR Incharge</span>
                <?php elseif ($isHod): ?>
                    <span class="badge bg-info bg-opacity-75 text-white text-uppercase"><i class="bi bi-person-badge-fill me-1"></i>HOD / Incharge</span>
                    <?php if ($isJdrDeptUser): ?>
                        <span class="badge bg-warning text-dark"><i class="bi bi-arrow-right-circle-fill me-1"></i>JDR Dept Direct</span>
                    <?php endif; ?>
                <?php else: ?>
                    <span class="badge bg-primary bg-opacity-75 text-white text-uppercase"><i class="bi bi-person-workspace me-1"></i>Nodal Officer</span>
                    <?php if ($isJdrDeptUser): ?>
                        <span class="badge bg-warning text-dark"><i class="bi bi-arrow-right-circle-fill me-1"></i>JDR Dept Direct</span>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($currentYear): ?>
                    <span class="badge bg-success text-white">
                        <i class="bi bi-calendar2-check-fill me-1"></i>Report Year: <?= htmlspecialchars($currentYear['year_label']) ?>
                    </span>
                <?php endif; ?>
                <span class="text-white-50 fs-8"><?= date('l, F j, Y') ?></span>
            </div>
            <h2 class="fw-bold mb-1 text-white">
                Welcome back, <?= htmlspecialchars($user['full_name']) ?>
            </h2>
            <p class="text-white-50 mb-0 small">
                <?php if ($isAdmin): ?>
                    Approve accounts, configure calendar years, manage departments &amp; modules, assign modules, and oversee all submissions.
                <?php elseif ($isDirector): ?>
                    Read-only oversight of all departments, users, submissions, pending gaps, and JDR review progress. Approve or reject late submission requests past the deadline.
                <?php elseif ($isJdr): ?>
                    Final approval authority across all departments. Review forwarded reports and direct JDR department submissions, approve or return with remarks.
                    <?php if (!empty($user['department'])): ?>
                        &bull; <span class="text-white fw-semibold"><?= htmlspecialchars($user['department']) ?></span>
                    <?php endif; ?>
                <?php elseif ($isHodReviewer): ?>
                    Review department submissions from Nodal Officers, return for revision with remarks, or approve &amp; forward to JDR Incharge.
                    <?php if (!empty($user['department'])): ?>
                        &bull; <span class="text-white fw-semibold"><?= htmlspecialchars($user['department']) ?></span>
                    <?php endif; ?>
                <?php else: ?>
                    <?= htmlspecialchars($user['designation'] ?: ($isHod ? 'HOD / Incharge' : 'Nodal Officer')) ?>
                    <?php if (!empty($user['department'])): ?>
                        &bull; <span class="text-white fw-semibold"><?= htmlspecialchars($user['department']) ?></span>
                    <?php endif; ?>
                    <?php if ($isJdrDeptUser): ?>
                        &bull; <span class="text-warning-emphasis bg-warning bg-opacity-75 rounded px-1 small">Submissions route directly to JDR Incharge</span>
                    <?php endif; ?>
                <?php endif; ?>
            </p>
        </div>

        <?php if ($isAdmin): ?>
            <div class="d-flex flex-wrap gap-2 position-relative" style="z-index: 1;">
                <a href="<?= base_url('annual-years.php') ?>" class="btn btn-outline-light btn-sm fw-semibold">
                    <i class="bi bi-calendar-range-fill me-1"></i> Calendar Years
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
        <?php elseif ($isDirector): ?>
            <div class="d-flex flex-wrap gap-2 position-relative" style="z-index: 1;">
                <a href="<?= base_url('pending-submissions.php') ?>" class="btn btn-warning btn-sm fw-semibold">
                    <i class="bi bi-hourglass-split me-1"></i> Where Pending
                </a>
                <a href="<?= base_url('director-requests.php') ?>" class="btn btn-light btn-sm fw-semibold">
                    <i class="bi bi-unlock-fill me-1 text-danger"></i> Late Requests<?= $pendingLateRequestsCount > 0 ? ' (' . $pendingLateRequestsCount . ')' : '' ?>
                </a>
                <a href="<?= base_url('hod-reviews.php') ?>" class="btn btn-outline-light btn-sm fw-semibold">
                    <i class="bi bi-clipboard2-check-fill me-1"></i> Review Queue
                </a>
                <a href="<?= base_url('module-submissions.php') ?>" class="btn btn-outline-light btn-sm fw-semibold">
                    <i class="bi bi-inbox-fill me-1"></i> All Submissions
                </a>
            </div>
        <?php elseif ($isJdr): ?>
            <div class="d-flex flex-wrap gap-2 position-relative" style="z-index: 1;">
                <a href="<?= base_url('hod-reviews.php') ?>" class="btn btn-warning btn-sm fw-semibold">
                    <i class="bi bi-patch-check-fill me-1"></i> JDR Approval Queue (<?= $jdrStats['pending'] ?>)
                </a>
                <a href="<?= base_url('hod-reviews.php?view=previous') ?>" class="btn btn-outline-light btn-sm fw-semibold">
                    <i class="bi bi-archive-fill me-1"></i> Previous Reports
                </a>
                <a href="<?= base_url('profile.php') ?>" class="btn btn-light btn-sm fw-semibold">
                    <i class="bi bi-person-circle me-1 text-primary"></i> My Profile
                </a>
            </div>
        <?php elseif ($isHodReviewer): ?>
            <div class="d-flex flex-wrap gap-2 position-relative" style="z-index: 1;">
                <a href="<?= base_url('hod-reviews.php') ?>" class="btn btn-warning btn-sm fw-semibold">
                    <i class="bi bi-clipboard2-check-fill me-1"></i> Review Queue (<?= $hodStats['pending'] ?>)
                </a>
                <a href="<?= base_url('hod-reviews.php?view=previous') ?>" class="btn btn-outline-light btn-sm fw-semibold">
                    <i class="bi bi-archive-fill me-1"></i> Previous Reports
                </a>
                <a href="<?= base_url('profile.php') ?>" class="btn btn-light btn-sm fw-semibold">
                    <i class="bi bi-person-circle me-1 text-primary"></i> My Profile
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

    <?php if (isset($_GET['msg'])): ?>
        <div class="alert alert-success alert-dismissible fade show shadow-sm" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($_GET['msg']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show shadow-sm" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($_GET['error']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if (!$isAdmin && !$isDirector && !$isJdr && ($isHod || is_nodal_officer()) && $submissionDeadline): ?>
        <?php
            $dlTs = strtotime($submissionDeadline);
            $dlMonth = $dlTs ? strtoupper(date('M', $dlTs)) : '';
            $dlDay = $dlTs ? date('d', $dlTs) : '';
            $dlYear = $dlTs ? date('Y', $dlTs) : '';
            if ($deadlinePassed) {
                $dlStateClass = 'is-passed';
                $dlBadgeClass = 'bg-danger text-white';
                $dlBadgeIcon  = 'bi-lock-fill';
                $dlBadgeText  = 'Deadline Passed • Forms Locked';
            } elseif ($daysUntilDeadline !== null && $daysUntilDeadline <= 7) {
                $dlStateClass = 'is-soon';
                $dlBadgeClass = 'bg-warning text-dark';
                $dlBadgeIcon  = 'bi-clock-history';
                $dlBadgeText  = ($daysUntilDeadline === 0) ? 'Due Today' : (($daysUntilDeadline === 1) ? '1 Day Left' : $daysUntilDeadline . ' Days Left');
            } else {
                $dlStateClass = 'is-open';
                $dlBadgeClass = 'bg-primary-subtle text-primary border border-primary border-opacity-25';
                $dlBadgeIcon  = 'bi-calendar-check-fill';
                $dlBadgeText  = ($daysUntilDeadline !== null) ? ($daysUntilDeadline . ' Days Left') : 'Submission Window Open';
            }
        ?>
        <div id="submission-deadline-card" class="arms-deadline-card <?= $dlStateClass ?> mb-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div class="d-flex align-items-start gap-3">
                    <div class="arms-deadline-cal">
                        <div class="arms-deadline-cal-month"><?= htmlspecialchars($dlMonth) ?></div>
                        <div class="arms-deadline-cal-day"><?= htmlspecialchars($dlDay) ?></div>
                        <div class="arms-deadline-cal-year"><?= htmlspecialchars($dlYear) ?></div>
                    </div>
                    <div>
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                            <span class="badge <?= $dlBadgeClass ?>">
                                <i class="bi <?= $dlBadgeIcon ?> me-1"></i><?= htmlspecialchars($dlBadgeText) ?>
                            </span>
                            <?php if ($currentYear): ?>
                                <span class="text-muted fs-8 fw-semibold">Report Year <?= htmlspecialchars($currentYear['year_label']) ?></span>
                            <?php endif; ?>
                        </div>
                        <h5 class="fw-bold text-dark mb-1">
                            Submission Deadline: <?= htmlspecialchars(format_date($submissionDeadline)) ?>
                        </h5>
                        <p class="text-secondary small mb-0">
                            <?php if ($deadlinePassed): ?>
                                <?php if ($isHodReviewer): ?>
                                    The submission deadline has passed and department modules are locked. Use <strong>Request Director Approval</strong> to submit a reason — once approved by the Director, the module unlocks for your department's Nodal Officers.
                                <?php else: ?>
                                    The submission deadline has passed and pending forms are locked. Click <strong>Request Director Approval</strong> and state your reason so the Director can unlock your form for editing and submission.
                                <?php endif; ?>
                            <?php else: ?>
                                Please complete and submit all assigned module forms on or before this date. After this deadline, forms will be locked and <strong>Director approval</strong> will be required to edit or submit.
                            <?php endif; ?>
                        </p>
                        <?php if ($deadlineNote): ?>
                            <div class="mt-2 small text-dark bg-white bg-opacity-75 border rounded px-2 py-1 d-inline-block">
                                <i class="bi bi-info-circle-fill text-primary me-1"></i><?= htmlspecialchars($deadlineNote) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="d-flex flex-column align-items-sm-end gap-2 ms-auto">
                    <?php if ($deadlinePassed): ?>
                        <?php if (!empty($requestableModules)): ?>
                            <button type="button" class="btn btn-danger fw-semibold shadow-sm" data-bs-toggle="modal" data-bs-target="#requestDirectorModal">
                                <i class="bi bi-unlock-fill me-1"></i>Request Director Approval
                            </button>
                            <span class="text-muted fs-9">
                                <?= count($requestableModules) ?> module<?= count($requestableModules) === 1 ? '' : 's' ?> available to request
                            </span>
                        <?php elseif ($hasPendingMyReq): ?>
                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning border-opacity-50 py-2 px-3">
                                <i class="bi bi-hourglass-split me-1"></i>Approval Request Pending Director Review
                            </span>
                        <?php else: ?>
                            <span class="badge bg-success-subtle text-success border border-success border-opacity-25 py-2 px-3">
                                <i class="bi bi-check-circle-fill me-1"></i>All Assigned Modules Open / Submitted
                            </span>
                        <?php endif; ?>
                    <?php else: ?>
                        <?php if ($isHodReviewer): ?>
                            <a href="<?= base_url('hod-reviews.php') ?>" class="btn btn-outline-primary btn-sm fw-semibold">
                                <i class="bi bi-clipboard2-check-fill me-1"></i>Open Review Queue
                            </a>
                        <?php else: ?>
                            <span class="badge bg-white text-dark border py-2 px-3 shadow-sm">
                                <i class="bi bi-check2-circle text-success me-1"></i>
                                <strong><?= $nodalSubmittedCount ?> / <?= $nodalPublishedCount ?></strong> Published Submitted
                            </span>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if (!empty($myLateRequests)): ?>
            <div class="card border-0 shadow-sm rounded-3 mb-4" id="my-late-requests">
                <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <h6 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-clock-history text-danger me-2"></i>My Late Submission Requests
                    </h6>
                    <span class="badge bg-light text-secondary border"><?= count($myLateRequests) ?> Request<?= count($myLateRequests) === 1 ? '' : 's' ?></span>
                </div>
                <div class="table-responsive">
                    <table class="table table-arms align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Module</th>
                                <th>Reason Submitted</th>
                                <th>Status</th>
                                <th>Extended Until</th>
                                <th>Director Remarks</th>
                                <th class="text-end">Submitted</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($myLateRequests as $lr): ?>
                                <?php
                                    $lrSt = $lr['status'] ?? 'pending';
                                    if ($lrSt === 'approved') {
                                        $lrBadge = 'bg-success-subtle text-success border border-success border-opacity-25';
                                        $lrLabel = 'Approved';
                                        $lrIcon  = 'bi-check-circle-fill';
                                    } elseif ($lrSt === 'rejected') {
                                        $lrBadge = 'bg-danger-subtle text-danger border border-danger border-opacity-25';
                                        $lrLabel = 'Rejected';
                                        $lrIcon  = 'bi-x-circle-fill';
                                    } else {
                                        $lrBadge = 'bg-warning-subtle text-warning-emphasis border border-warning border-opacity-25';
                                        $lrLabel = 'Pending';
                                        $lrIcon  = 'bi-hourglass-split';
                                    }
                                ?>
                                <tr>
                                    <td>
                                        <?php if (!empty($lr['parent_module_name'])): ?>
                                            <div class="text-primary fs-9 fw-semibold"><?= htmlspecialchars($lr['parent_module_name']) ?></div>
                                        <?php endif; ?>
                                        <div class="fw-semibold text-dark small"><?= htmlspecialchars($lr['module_name']) ?></div>
                                    </td>
                                    <td class="small text-secondary" style="max-width: 260px;">
                                        <?= htmlspecialchars($lr['reason']) ?>
                                    </td>
                                    <td>
                                        <span class="badge <?= $lrBadge ?>">
                                            <i class="bi <?= $lrIcon ?> me-1"></i><?= $lrLabel ?>
                                        </span>
                                    </td>
                                    <td class="small text-dark">
                                        <?= !empty($lr['extended_until']) ? htmlspecialchars(format_date($lr['extended_until'])) : '<span class="text-muted">&mdash;</span>' ?>
                                    </td>
                                    <td class="small text-secondary" style="max-width: 240px;">
                                        <?= !empty($lr['director_remarks']) ? htmlspecialchars($lr['director_remarks']) : '<span class="text-muted">&mdash;</span>' ?>
                                    </td>
                                    <td class="text-end text-muted fs-8">
                                        <?= !empty($lr['created_at']) ? htmlspecialchars(format_date($lr['created_at'])) : '—' ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($isAdmin): ?>
        <!-- ================= ADMINISTRATOR VIEW ================= -->
        <?php if ($submissionDeadline): ?>
            <div class="alert <?= $deadlinePassed ? 'alert-danger border-danger' : 'alert-light border' ?> d-flex flex-wrap justify-content-between align-items-center gap-2 shadow-sm mb-4">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi <?= $deadlinePassed ? 'bi-lock-fill text-danger' : 'bi-calendar-event-fill text-primary' ?> fs-5"></i>
                    <div class="small">
                        <strong>Report Submission Deadline:</strong> <?= htmlspecialchars(format_date($submissionDeadline)) ?>
                        <?php if ($deadlinePassed): ?>
                            <span class="badge bg-danger text-white ms-1">Passed &mdash; Locked</span>
                        <?php else: ?>
                            <?php $admDays = get_days_until_deadline($submissionDeadline); ?>
                            <?php if ($admDays !== null): ?>
                                <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25 ms-1"><?= $admDays === 0 ? 'Due Today' : $admDays . ' days left' ?></span>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if ($pendingLateRequestsCount > 0): ?>
                            &bull; <span class="text-danger fw-semibold"><?= $pendingLateRequestsCount ?> pending late request<?= $pendingLateRequestsCount === 1 ? '' : 's' ?></span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="d-flex gap-2">
                    <a href="<?= base_url('pending-submissions.php') ?>" class="btn btn-outline-secondary btn-sm fw-semibold">
                        <i class="bi bi-hourglass-split me-1"></i> Pending Gaps
                    </a>
                    <a href="<?= base_url('settings.php') ?>" class="btn btn-outline-primary btn-sm fw-semibold">
                        <i class="bi bi-gear-fill me-1"></i> Settings
                    </a>
                </div>
            </div>
        <?php endif; ?>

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

        <?php if (($unseenSubsInfo['total'] ?? 0) > 0): ?>
            <div class="alert <?= ($unseenSubsInfo['jdr_approved'] ?? 0) > 0 ? 'alert-success border-success' : 'alert-info border-info' ?> d-flex flex-wrap justify-content-between align-items-center gap-2 shadow-sm mb-4">
                <div class="d-flex align-items-center">
                    <i class="bi <?= ($unseenSubsInfo['jdr_approved'] ?? 0) > 0 ? 'bi-patch-check-fill text-success' : 'bi-inbox-fill text-info-emphasis' ?> fs-4 me-3"></i>
                    <div>
                        <div class="fw-bold text-dark">
                            <?= (int)$unseenSubsInfo['total'] ?> New Form Submission<?= ((int)$unseenSubsInfo['total'] > 1) ? 's' : '' ?>
                            <?php if (($unseenSubsInfo['jdr_approved'] ?? 0) > 0): ?>
                                (<?= (int)$unseenSubsInfo['jdr_approved'] ?> Approved by JDR Incharge)
                            <?php endif; ?>
                        </div>
                        <div class="small text-secondary">Open Form Submissions to view the latest submitted and updated reports.</div>
                    </div>
                </div>
                <a href="<?= base_url('module-submissions.php') ?>" class="btn <?= ($unseenSubsInfo['jdr_approved'] ?? 0) > 0 ? 'btn-success' : 'btn-primary' ?> btn-sm fw-semibold">
                    <i class="bi bi-inbox-fill me-1"></i> View Submissions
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
                                &bull; <span class="text-success fw-semibold"><?= (int)($stats['jdr_approved_count'] ?? 0) ?> approved</span>
                                &bull; <span class="text-primary fw-semibold"><?= (int)($stats['forwarded_jdr_count'] ?? 0) ?> w/ JDR</span>
                                <?php if ((int)($stats['pending_hod_count'] ?? 0) > 0): ?>
                                    &bull; <span class="text-warning-emphasis fw-semibold"><?= (int)$stats['pending_hod_count'] ?> w/ HOD</span>
                                <?php endif; ?>
                                <?php if ((int)($stats['returned_by_jdr_count'] ?? 0) > 0): ?>
                                    &bull; <span class="text-danger fw-semibold"><?= (int)$stats['returned_by_jdr_count'] ?> JDR ret.</span>
                                <?php endif; ?>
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
                        <a href="<?= base_url('hod-reviews.php') ?>" class="text-decoration-none small text-secondary fw-semibold">
                            Review Queue &rarr;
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
                                                    <?php if (!empty($mod['parent_module_name'])): ?>
                                                        <div class="text-muted fs-9 fw-semibold"><?= htmlspecialchars($mod['parent_module_name']) ?></div>
                                                    <?php endif; ?>
                                                    <div class="fw-bold text-dark"><?= htmlspecialchars($mod['name']) ?></div>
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

    <?php elseif ($isDirector): ?>
        <!-- ================= DIRECTOR OVERSIGHT VIEW (READ-ONLY + LATE APPROVALS) ================= -->
        <?php if ($pendingLateRequestsCount > 0): ?>
            <div class="alert alert-danger border-danger d-flex flex-wrap justify-content-between align-items-center gap-2 shadow-sm mb-4">
                <div class="d-flex align-items-center">
                    <i class="bi bi-unlock-fill fs-4 text-danger me-3"></i>
                    <div>
                        <div class="fw-bold text-dark"><?= $pendingLateRequestsCount ?> Pending Late Submission Request<?= $pendingLateRequestsCount === 1 ? '' : 's' ?></div>
                        <div class="small text-secondary">Officers have missed the submission deadline and are requesting your approval to unlock editing.</div>
                    </div>
                </div>
                <a href="<?= base_url('director-requests.php') ?>" class="btn btn-danger btn-sm fw-semibold">
                    <i class="bi bi-check2-square me-1"></i> Review Requests
                </a>
            </div>
        <?php endif; ?>

        <?php $gapSum = $pendingGaps['summary']; ?>
        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fs-8 fw-semibold text-uppercase">Total Users</div>
                            <div class="fs-3 fw-bold text-dark mt-1"><?= (int)$stats['total_users'] ?></div>
                            <div class="text-muted fs-8 mt-1"><?= (int)$stats['active_users'] ?> active<?= ($stats['pending_users'] ?? 0) > 0 ? ' &bull; ' . (int)$stats['pending_users'] . ' pending' : '' ?></div>
                        </div>
                        <div class="stat-icon bg-primary bg-opacity-10 text-primary"><i class="bi bi-people-fill"></i></div>
                    </div>
                    <div class="mt-3 pt-2 border-top">
                        <a href="<?= base_url('users.php') ?>" class="text-decoration-none small text-primary fw-semibold">View Directory &rarr;</a>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fs-8 fw-semibold text-uppercase">Modules &amp; Depts</div>
                            <div class="fs-3 fw-bold text-dark mt-1"><?= (int)$stats['total_modules'] ?> <span class="fs-6 text-muted fw-normal">/ <?= (int)$stats['total_departments'] ?></span></div>
                            <div class="text-muted fs-8 mt-1"><?= (int)$stats['published_forms'] ?> published &bull; <?= (int)$stats['total_assignments'] ?> assignments</div>
                        </div>
                        <div class="stat-icon bg-success bg-opacity-10 text-success"><i class="bi bi-boxes"></i></div>
                    </div>
                    <div class="mt-3 pt-2 border-top d-flex justify-content-between">
                        <a href="<?= base_url('modules.php') ?>" class="text-decoration-none small text-success fw-semibold">Modules &rarr;</a>
                        <a href="<?= base_url('departments.php') ?>" class="text-decoration-none small text-dark fw-semibold">Depts &rarr;</a>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fs-8 fw-semibold text-uppercase">Pending Gaps</div>
                            <div class="fs-3 fw-bold text-danger mt-1"><?= (int)($gapSum['not_started'] + $gapSum['draft'] + $gapSum['returned']) ?></div>
                            <div class="text-muted fs-8 mt-1">
                                <?= (int)$gapSum['not_started'] ?> not started &bull; <?= (int)$gapSum['draft'] ?> draft &bull; <?= (int)$gapSum['returned'] ?> returned
                            </div>
                        </div>
                        <div class="stat-icon bg-danger bg-opacity-10 text-danger"><i class="bi bi-hourglass-split"></i></div>
                    </div>
                    <div class="mt-3 pt-2 border-top">
                        <a href="<?= base_url('pending-submissions.php') ?>" class="text-decoration-none small text-danger fw-semibold">See Where Pending &rarr;</a>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fs-8 fw-semibold text-uppercase">Submission Deadline</div>
                            <div class="fs-5 fw-bold mt-1 <?= $deadlinePassed ? 'text-danger' : 'text-dark' ?>">
                                <?= $submissionDeadline ? htmlspecialchars(format_date($submissionDeadline)) : 'Not Set' ?>
                            </div>
                            <div class="text-muted fs-8 mt-1">
                                <?php if (!$submissionDeadline): ?>
                                    Set by System Admin
                                <?php elseif ($deadlinePassed): ?>
                                    <span class="text-danger fw-semibold">Passed &bull; Locks active</span>
                                <?php else: ?>
                                    <?php $dirDays = get_days_until_deadline($submissionDeadline); ?>
                                    <?= $dirDays === 0 ? 'Due Today' : ($dirDays . ' day' . ($dirDays === 1 ? '' : 's') . ' remaining') ?>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="stat-icon bg-warning bg-opacity-10 text-warning"><i class="bi bi-calendar-event-fill"></i></div>
                    </div>
                    <div class="mt-3 pt-2 border-top d-flex justify-content-between">
                        <a href="<?= base_url('director-requests.php') ?>" class="text-decoration-none small text-danger fw-semibold">Late Reqs (<?= $pendingLateRequestsCount ?>) &rarr;</a>
                        <a href="<?= base_url('settings.php') ?>" class="text-decoration-none small text-secondary fw-semibold">View &rarr;</a>
                    </div>
                </div>
            </div>
        </div>

        <!-- Submission Progress Snapshot (All Departments × Assigned Modules) -->
        <div class="card border-0 shadow-sm rounded-3 mb-4">
            <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h6 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-bar-chart-fill text-primary me-2"></i>Overall Submission Status (<?= $currentYear ? htmlspecialchars($currentYear['year_label']) : 'Current Year' ?>)
                </h6>
                <a href="<?= base_url('pending-submissions.php') ?>" class="btn btn-sm btn-outline-primary">Open Full Pending Tracker</a>
            </div>
            <div class="card-body py-3">
                <div class="row g-2 text-center">
                    <div class="col-6 col-md-2"><div class="p-2 rounded bg-light border"><div class="fs-4 fw-bold text-dark"><?= (int)$gapSum['total_expected'] ?></div><div class="fs-9 text-muted text-uppercase fw-semibold">Assigned</div></div></div>
                    <div class="col-6 col-md-2"><div class="p-2 rounded bg-danger-subtle border border-danger border-opacity-25"><div class="fs-4 fw-bold text-danger"><?= (int)$gapSum['not_started'] ?></div><div class="fs-9 text-danger-emphasis text-uppercase fw-semibold">Not Started</div></div></div>
                    <div class="col-6 col-md-2"><div class="p-2 rounded bg-warning-subtle border border-warning border-opacity-25"><div class="fs-4 fw-bold text-warning-emphasis"><?= (int)($gapSum['draft'] + $gapSum['returned']) ?></div><div class="fs-9 text-warning-emphasis text-uppercase fw-semibold">Draft / Returned</div></div></div>
                    <div class="col-6 col-md-2"><div class="p-2 rounded bg-info-subtle border border-info border-opacity-25"><div class="fs-4 fw-bold text-info-emphasis"><?= (int)$gapSum['pending_hod'] ?></div><div class="fs-9 text-info-emphasis text-uppercase fw-semibold">With HOD</div></div></div>
                    <div class="col-6 col-md-2"><div class="p-2 rounded bg-primary-subtle border border-primary border-opacity-25"><div class="fs-4 fw-bold text-primary"><?= (int)$gapSum['pending_jdr'] ?></div><div class="fs-9 text-primary text-uppercase fw-semibold">With JDR</div></div></div>
                    <div class="col-6 col-md-2"><div class="p-2 rounded bg-success-subtle border border-success border-opacity-25"><div class="fs-4 fw-bold text-success"><?= (int)$gapSum['jdr_approved'] ?></div><div class="fs-9 text-success-emphasis text-uppercase fw-semibold">Approved</div></div></div>
                </div>
            </div>
        </div>

        <div class="row g-4 mb-4">
            <!-- Pending Late Submission Requests -->
            <div class="col-lg-5">
                <div class="card border-0 shadow-sm rounded-3 h-100">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0 text-dark">
                            <i class="bi bi-unlock-fill text-danger me-2"></i>Pending Late Requests (<?= $pendingLateRequestsCount ?>)
                        </h6>
                        <a href="<?= base_url('director-requests.php') ?>" class="btn btn-sm btn-outline-danger">Manage All</a>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-arms align-middle mb-0">
                            <tbody>
                                <?php if (empty($pendingLateRequestsList)): ?>
                                    <tr><td class="text-center py-4 text-muted small">No pending late submission requests right now.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($pendingLateRequestsList as $lr): ?>
                                        <tr>
                                            <td>
                                                <div class="fw-bold text-dark small"><?= htmlspecialchars($lr['user_name']) ?></div>
                                                <div class="text-muted fs-9"><?= htmlspecialchars($lr['dept_name'] ?: '—') ?> &bull; <?= htmlspecialchars($lr['module_name']) ?></div>
                                                <div class="text-secondary fs-9 text-truncate mt-1" style="max-width: 240px;" title="<?= htmlspecialchars($lr['reason']) ?>">
                                                    "<?= htmlspecialchars($lr['reason']) ?>"
                                                </div>
                                            </td>
                                            <td class="text-end">
                                                <a href="<?= base_url('director-requests.php') ?>" class="btn btn-sm btn-danger">Review</a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Global JDR Queue Read-Only Mirror -->
            <div class="col-lg-7">
                <div class="card border-0 shadow-sm rounded-3 h-100">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0 text-dark">
                            <i class="bi bi-patch-check-fill text-warning me-2"></i>JDR Approval Queue Snapshot (View-Only)
                        </h6>
                        <a href="<?= base_url('hod-reviews.php') ?>" class="btn btn-sm btn-outline-primary">Full Queue</a>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-arms align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Department</th>
                                    <th>Officer / Module</th>
                                    <th>Status</th>
                                    <th class="text-end">View</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($directorJdrQueue)): ?>
                                    <tr><td colspan="4" class="text-center py-4 text-muted small">No submissions have reached JDR review for this year yet.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($directorJdrQueue as $dq): ?>
                                        <?php $dqMeta = get_submission_status_meta($dq['status']); ?>
                                        <tr>
                                            <td class="small fw-semibold text-dark"><?= htmlspecialchars($dq['dept_name'] ?: '—') ?></td>
                                            <td>
                                                <div class="small fw-semibold text-dark"><?= htmlspecialchars($dq['user_name']) ?></div>
                                                <div class="fs-9 text-muted"><?= htmlspecialchars($dq['module_name']) ?></div>
                                            </td>
                                            <td><span class="badge <?= $dqMeta['badge'] ?> fs-9"><?= $dqMeta['label'] ?></span></td>
                                            <td class="text-end">
                                                <a href="<?= base_url('submission-details.php?id=' . (int)$dq['id']) ?>" class="btn btn-sm btn-outline-secondary">View</a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Where Submissions Are Pending Preview -->
        <?php
            $dirPendingRows = array_values(array_filter(
                $pendingGaps['rows'],
                static fn($r) => in_array($r['status_key'], ['not_started', 'draft', 'returned', 'pending_hod', 'pending_jdr'], true)
            ));
            $dirPendingPreview = array_slice($dirPendingRows, 0, 10);
        ?>
        <div class="card border-0 shadow-sm rounded-3">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-exclamation-circle-fill text-warning me-2"></i>Where Submissions Are Pending (<?= count($dirPendingRows) ?>)
                </h6>
                <a href="<?= base_url('pending-submissions.php') ?>" class="btn btn-sm btn-outline-secondary">View All <?= count($dirPendingRows) ?></a>
            </div>
            <div class="table-responsive">
                <table class="table table-arms align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Department</th>
                            <th>Module / Sub-Module</th>
                            <th>Responsible Officer(s)</th>
                            <th>Pending Stage</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($dirPendingPreview)): ?>
                            <tr><td colspan="4" class="text-center py-4 text-success small fw-semibold"><i class="bi bi-check-circle-fill me-1"></i>All assigned department modules are JDR approved!</td></tr>
                        <?php else: ?>
                            <?php foreach ($dirPendingPreview as $pr): ?>
                                <?php
                                    $stageMap = [
                                        'not_started' => ['bg-danger-subtle text-danger border-danger', 'Not Started'],
                                        'draft'       => ['bg-warning-subtle text-warning-emphasis border-warning', 'Saved as Draft'],
                                        'returned'    => ['bg-danger-subtle text-danger border-danger', 'Returned / Reopened'],
                                        'pending_hod' => ['bg-info-subtle text-info-emphasis border-info', 'Pending HOD Review'],
                                        'pending_jdr' => ['bg-primary-subtle text-primary border-primary', 'Pending JDR Approval'],
                                    ];
                                    [$sCls, $sLbl] = $stageMap[$pr['status_key']] ?? ['bg-light text-dark', $pr['status_key']];
                                ?>
                                <tr>
                                    <td class="fw-semibold text-dark small"><?= htmlspecialchars($pr['dept_name']) ?></td>
                                    <td>
                                        <?php if (!empty($pr['parent_name'])): ?>
                                            <div class="text-muted fs-9 fw-semibold"><?= htmlspecialchars($pr['parent_name']) ?></div>
                                        <?php endif; ?>
                                        <div class="small fw-semibold text-dark"><?= htmlspecialchars($pr['module_name']) ?></div>
                                    </td>
                                    <td class="small text-muted">
                                        <?php if (!empty($pr['submission']['user_name'])): ?>
                                            <?= htmlspecialchars($pr['submission']['user_name']) ?>
                                        <?php elseif (!empty($pr['officer_names'])): ?>
                                            <?= htmlspecialchars(implode(', ', $pr['officer_names'])) ?>
                                        <?php else: ?>
                                            <span class="fst-italic">No officer registered</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge <?= $sCls ?> border border-opacity-25 fs-9"><?= $sLbl ?></span>
                                        <?php if (!empty($pr['has_pending_req'])): ?>
                                            <span class="badge bg-danger text-white fs-9 ms-1">Late Req</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php elseif ($isJdr): ?>
        <!-- ================= JDR INCHARGE VIEW ================= -->
        <div class="row g-3 mb-4">
            <div class="col-6 col-lg-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fs-8 fw-semibold text-uppercase">Pending JDR Approval</div>
                            <div class="fs-3 fw-bold text-warning-emphasis mt-1"><?= $jdrStats['pending'] ?></div>
                            <?php if ($jdrStats['direct_pending'] > 0): ?>
                                <div class="text-muted fs-9 mt-1"><i class="bi bi-arrow-right-circle text-warning me-1"></i><?= $jdrStats['direct_pending'] ?> direct from JDR Dept</div>
                            <?php endif; ?>
                        </div>
                        <div class="stat-icon bg-warning bg-opacity-10 text-warning">
                            <i class="bi bi-hourglass-split"></i>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fs-8 fw-semibold text-uppercase">Returned by JDR</div>
                            <div class="fs-3 fw-bold text-danger mt-1"><?= $jdrStats['returned'] ?></div>
                        </div>
                        <div class="stat-icon bg-danger bg-opacity-10 text-danger">
                            <i class="bi bi-arrow-counterclockwise"></i>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fs-8 fw-semibold text-uppercase">Approved by JDR</div>
                            <div class="fs-3 fw-bold text-success mt-1"><?= $jdrStats['approved'] ?></div>
                        </div>
                        <div class="stat-icon bg-success bg-opacity-10 text-success">
                            <i class="bi bi-patch-check-fill"></i>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fs-8 fw-semibold text-uppercase">Total Sent to JDR</div>
                            <div class="fs-3 fw-bold text-primary mt-1"><?= $jdrStats['total'] ?></div>
                        </div>
                        <div class="stat-icon bg-primary bg-opacity-10 text-primary">
                            <i class="bi bi-inbox-fill"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm rounded-3 mb-4">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-patch-check-fill text-warning me-2"></i>JDR Final Approval Queue (<?= $currentYear ? htmlspecialchars($currentYear['year_label']) : 'Current' ?>)
                </h6>
                <a href="<?= base_url('hod-reviews.php') ?>" class="btn btn-sm btn-outline-primary">Open Full Queue</a>
            </div>
            <div class="table-responsive">
                <table class="table table-arms align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Department / Route</th>
                            <th>Nodal Officer</th>
                            <th>Module</th>
                            <th>Status</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($jdrQueue)): ?>
                            <tr>
                                <td colspan="5" class="text-center py-4 text-muted small">
                                    No submissions have been forwarded to JDR Incharge for this calendar year yet.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($jdrQueue as $jq): ?>
                                <?php
                                    $jqMeta = get_submission_status_meta($jq['status']);
                                    $isDirectJdr = is_jdr_department((int)($jq['user_dept_id'] ?? 0), $jq['dept_code'] ?? null, $jq['dept_name'] ?? null, $jq['dept_reports_to'] ?? null);
                                    $needsJdrAct = ($jq['status'] === 'forwarded_to_jdr');
                                ?>
                                <tr>
                                    <td>
                                        <div class="fw-semibold text-dark small"><?= htmlspecialchars($jq['dept_name'] ?: 'Unassigned') ?></div>
                                        <?php if ($isDirectJdr): ?>
                                            <span class="badge arms-badge-jdr fs-9 mt-1"><i class="bi bi-arrow-right-circle me-1"></i>Direct from JDR Dept</span>
                                        <?php else: ?>
                                            <span class="badge bg-light text-secondary border fs-9 mt-1"><i class="bi bi-diagram-3 me-1"></i>Via HOD / Incharge</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="fw-bold text-dark"><?= htmlspecialchars($jq['user_name']) ?></div>
                                        <div class="text-muted fs-9"><?= htmlspecialchars($jq['user_email']) ?></div>
                                    </td>
                                    <td>
                                        <?php if (!empty($jq['parent_module_name'])): ?>
                                            <div class="text-primary fs-9 fw-semibold"><?= htmlspecialchars($jq['parent_module_name']) ?></div>
                                        <?php endif; ?>
                                        <div class="fw-semibold text-dark small"><?= htmlspecialchars($jq['module_name']) ?></div>
                                    </td>
                                    <td>
                                        <span class="badge <?= $jqMeta['badge'] ?>">
                                            <i class="bi <?= $jqMeta['icon'] ?> me-1"></i><?= $jqMeta['label'] ?>
                                        </span>
                                        <?php if ($jq['status'] === 'returned_by_jdr' && !empty($jq['jdr_remarks'])): ?>
                                            <div class="text-danger fs-9 mt-1 text-truncate" style="max-width: 220px;" title="<?= htmlspecialchars($jq['jdr_remarks']) ?>">
                                                <i class="bi bi-chat-left-text me-1"></i><?= htmlspecialchars($jq['jdr_remarks']) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <a href="<?= base_url('submission-details.php?id=' . (int)$jq['id']) ?>" class="btn btn-sm <?= $needsJdrAct ? 'btn-warning fw-semibold' : 'btn-outline-secondary' ?>">
                                            <?= $needsJdrAct ? 'Review & Decide' : 'View' ?>
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Previous Year Archive for JDR Incharge -->
        <div class="card border-0 shadow-sm rounded-3" id="previous-annual-reports">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-archive-fill text-secondary me-2"></i>Previous Year Approved &amp; Reviewed Reports (Read-Only)
                </h6>
                <span class="badge bg-light text-secondary border"><?= count($previousReports) ?> Archived</span>
            </div>
            <?php if (empty($previousReports)): ?>
                <div class="card-body text-center py-4 text-muted small">No archived reports from previous calendar years yet.</div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-arms align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Year</th>
                                <th>Department</th>
                                <th>Nodal Officer</th>
                                <th>Module</th>
                                <th>Status</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($previousReports as $pr): ?>
                                <?php $prMeta = get_submission_status_meta($pr['status']); ?>
                                <tr>
                                    <td><span class="badge bg-secondary text-white"><?= htmlspecialchars($pr['annual_year_label']) ?></span></td>
                                    <td class="small"><?= htmlspecialchars($pr['dept_name'] ?: '—') ?></td>
                                    <td class="fw-semibold text-dark small"><?= htmlspecialchars($pr['user_name']) ?></td>
                                    <td class="small"><?= htmlspecialchars($pr['module_name']) ?></td>
                                    <td><span class="badge <?= $prMeta['badge'] ?>"><?= $prMeta['label'] ?></span></td>
                                    <td class="text-end">
                                        <a href="<?= base_url('submission-details.php?id=' . (int)$pr['submission_id']) ?>" class="btn btn-sm btn-outline-primary">View</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

    <?php elseif ($isHodReviewer): ?>
        <!-- ================= HOD / INCHARGE VIEW ================= -->
        <div class="row g-3 mb-4">
            <div class="col-6 col-lg-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fs-8 fw-semibold text-uppercase">Pending My Review</div>
                            <div class="fs-3 fw-bold text-warning-emphasis mt-1"><?= $hodStats['pending'] ?></div>
                        </div>
                        <div class="stat-icon bg-warning bg-opacity-10 text-warning">
                            <i class="bi bi-hourglass-split"></i>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fs-8 fw-semibold text-uppercase">Returned for Revision</div>
                            <div class="fs-3 fw-bold text-danger mt-1"><?= $hodStats['returned'] + $hodStats['returned_jdr'] ?></div>
                            <?php if ($hodStats['returned_jdr'] > 0): ?>
                                <div class="text-danger fs-9 mt-1"><?= $hodStats['returned_jdr'] ?> returned by JDR</div>
                            <?php endif; ?>
                        </div>
                        <div class="stat-icon bg-danger bg-opacity-10 text-danger">
                            <i class="bi bi-arrow-counterclockwise"></i>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fs-8 fw-semibold text-uppercase">With / Approved by JDR</div>
                            <div class="fs-3 fw-bold text-success mt-1"><?= $hodStats['forwarded'] + $hodStats['jdr_approved'] ?></div>
                            <div class="text-muted fs-9 mt-1"><?= $hodStats['jdr_approved'] ?> approved &bull; <?= $hodStats['forwarded'] ?> pending JDR</div>
                        </div>
                        <div class="stat-icon bg-success bg-opacity-10 text-success">
                            <i class="bi bi-check2-all"></i>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fs-8 fw-semibold text-uppercase">Dept Nodal Officers</div>
                            <div class="fs-3 fw-bold text-primary mt-1"><?= $hodStats['nodal_count'] ?></div>
                        </div>
                        <div class="stat-icon bg-primary bg-opacity-10 text-primary">
                            <i class="bi bi-people-fill"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-4 mb-4">
            <div class="col-lg-8">
                <div class="card border-0 shadow-sm rounded-3 h-100">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0 text-dark">
                            <i class="bi bi-clipboard2-check-fill text-primary me-2"></i>Department Submissions (<?= $currentYear ? htmlspecialchars($currentYear['year_label']) : 'Current' ?>)
                        </h6>
                        <a href="<?= base_url('hod-reviews.php') ?>" class="btn btn-sm btn-outline-primary">Open Full Queue</a>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-arms align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Nodal Officer</th>
                                    <th>Module</th>
                                    <th>Status &amp; JDR Outcome</th>
                                    <th class="text-end">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($hodPendingQueue)): ?>
                                    <tr>
                                        <td colspan="4" class="text-center py-4 text-muted small">
                                            No submissions have been sent by Nodal Officers in your department for this calendar year yet.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($hodPendingQueue as $hq): ?>
                                        <?php
                                            $hqMeta = get_submission_status_meta($hq['status']);
                                            $needsAct = in_array($hq['status'], ['pending_hod', 'submitted'], true);
                                        ?>
                                        <tr>
                                            <td>
                                                <div class="fw-bold text-dark"><?= htmlspecialchars($hq['user_name']) ?></div>
                                                <div class="text-muted fs-9"><?= htmlspecialchars($hq['user_email']) ?></div>
                                            </td>
                                            <td>
                                                <?php if (!empty($hq['parent_module_name'])): ?>
                                                    <div class="text-primary fs-9 fw-semibold"><?= htmlspecialchars($hq['parent_module_name']) ?></div>
                                                <?php endif; ?>
                                                <div class="fw-semibold text-dark small"><?= htmlspecialchars($hq['module_name']) ?></div>
                                            </td>
                                            <td>
                                                <span class="badge <?= $hqMeta['badge'] ?>">
                                                    <i class="bi <?= $hqMeta['icon'] ?> me-1"></i><?= $hqMeta['label'] ?>
                                                </span>
                                                <?php if (!empty($hq['jdr_remarks'])): ?>
                                                    <div class="fs-9 mt-1 <?= $hq['status'] === 'returned_by_jdr' ? 'text-danger' : 'text-success' ?>">
                                                        <i class="bi bi-patch-check me-1"></i><strong>JDR:</strong> <?= htmlspecialchars($hq['jdr_remarks']) ?>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end">
                                                <a href="<?= base_url('submission-details.php?id=' . (int)$hq['id']) ?>" class="btn btn-sm <?= $needsAct ? 'btn-primary fw-semibold' : 'btn-outline-secondary' ?>">
                                                    <?= $needsAct ? 'Review' : 'View' ?>
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="col-lg-4">
                <div class="card border-0 shadow-sm rounded-3 h-100">
                    <div class="card-header bg-white py-3">
                        <h6 class="fw-bold mb-0 text-dark">
                            <i class="bi bi-boxes text-primary me-2"></i>Assigned Dept Modules
                        </h6>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php if (empty($hodDeptModules)): ?>
                            <div class="list-group-item text-muted small py-4 text-center">No modules assigned to your department yet.</div>
                        <?php else: ?>
                            <?php foreach ($hodDeptModules as $dm): ?>
                                <?php
                                    $dmId = (int)$dm['id'];
                                    $dmApprovedReq = $hodApprovedByMod[$dmId] ?? null;
                                    $dmLatestReq = $myLateReqByMod[$dmId] ?? null;
                                    $dmPendingReq = ($dmLatestReq && ($dmLatestReq['status'] ?? '') === 'pending');
                                    $dmRejectedReq = ($dmLatestReq && ($dmLatestReq['status'] ?? '') === 'rejected');
                                    $dmFullLabel = !empty($dm['parent_module_name']) ? ($dm['parent_module_name'] . ' — ' . $dm['name']) : $dm['name'];
                                ?>
                                <div class="list-group-item py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                                    <a href="<?= base_url('hod-reviews.php?module_id=' . $dmId) ?>" class="text-decoration-none flex-grow-1">
                                        <?php if (!empty($dm['parent_module_name'])): ?>
                                            <div class="text-primary fs-9 fw-semibold"><?= htmlspecialchars($dm['parent_module_name']) ?></div>
                                        <?php endif; ?>
                                        <div class="fw-semibold text-dark small"><?= htmlspecialchars($dm['name']) ?></div>
                                    </a>
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="badge bg-light text-dark border"><?= (int)$dm['dept_sub_count'] ?> report(s)</span>
                                        <?php if ($deadlinePassed): ?>
                                            <?php if ($dmApprovedReq): ?>
                                                <span class="badge bg-success-subtle text-success border border-success border-opacity-25 fs-9" title="<?= !empty($dmApprovedReq['extended_until']) ? 'Extended until ' . htmlspecialchars(format_date($dmApprovedReq['extended_until'])) : 'Approved by Director' ?>">
                                                    <i class="bi bi-unlock-fill me-1"></i>Unlocked
                                                </span>
                                            <?php elseif ($dmPendingReq): ?>
                                                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning border-opacity-25 fs-9">
                                                    <i class="bi bi-hourglass-split me-1"></i>Pending Dir.
                                                </span>
                                            <?php else: ?>
                                                <button type="button"
                                                        class="btn btn-sm btn-outline-danger py-0 px-2 fs-8 fw-semibold"
                                                        data-bs-toggle="modal"
                                                        data-bs-target="#requestDirectorModal"
                                                        data-module-id="<?= $dmId ?>"
                                                        data-module-name="<?= htmlspecialchars($dmFullLabel) ?>">
                                                    <i class="bi bi-unlock me-1"></i><?= $dmRejectedReq ? 'Re-Request' : 'Request' ?>
                                                </button>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Previous Year Archive for HOD / Incharge -->
        <div class="card border-0 shadow-sm rounded-3" id="previous-annual-reports">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-archive-fill text-secondary me-2"></i>Previous Year Department Reports (Read-Only)
                </h6>
                <span class="badge bg-light text-secondary border"><?= count($previousReports) ?> Archived</span>
            </div>
            <?php if (empty($previousReports)): ?>
                <div class="card-body text-center py-4 text-muted small">No archived reports from previous calendar years yet.</div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-arms align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Year</th>
                                <th>Nodal Officer</th>
                                <th>Module</th>
                                <th>Status</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($previousReports as $pr): ?>
                                <?php $prMeta = get_submission_status_meta($pr['status']); ?>
                                <tr>
                                    <td><span class="badge bg-secondary text-white"><?= htmlspecialchars($pr['annual_year_label']) ?></span></td>
                                    <td class="fw-semibold text-dark small"><?= htmlspecialchars($pr['user_name']) ?></td>
                                    <td class="small"><?= htmlspecialchars($pr['module_name']) ?></td>
                                    <td><span class="badge <?= $prMeta['badge'] ?>"><?= $prMeta['label'] ?></span></td>
                                    <td class="text-end">
                                        <a href="<?= base_url('submission-details.php?id=' . (int)$pr['submission_id']) ?>" class="btn btn-sm btn-outline-primary">View</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

    <?php else: ?>
        <!-- ================= NODAL OFFICER VIEW ================= -->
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
                        <?php if ($isJdrDeptUser): ?>
                            <span class="text-dark fw-semibold">As part of the JDR Department, your submissions route directly to the JDR Incharge for approval.</span>
                        <?php else: ?>
                            Submissions route to your HOD / Incharge first, then to the JDR Incharge for final approval.
                        <?php endif; ?>
                    </p>
                </div>
                <?php if (!empty($user['department'])): ?>
                    <div class="text-md-end d-flex flex-column align-items-md-end gap-1">
                        <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25">
                            <i class="bi bi-building me-1"></i><?= htmlspecialchars($user['department']) ?>
                        </span>
                        <?php if ($isJdrDeptUser): ?>
                            <span class="badge arms-badge-jdr fs-9"><i class="bi bi-arrow-right-circle me-1"></i>Direct to JDR Incharge</span>
                        <?php endif; ?>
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
                            Your account is not yet linked to a Department. Please ask the Administrator to assign your profile to a Department.
                        <?php else: ?>
                            Your department (<strong><?= htmlspecialchars($user['department']) ?></strong>) currently has no reporting modules assigned.
                        <?php endif; ?>
                    </p>
                    <span class="badge bg-light text-secondary border p-2">Please contact Admin for department module assignment</span>
                </div>
            </div>
        <?php else: ?>
            <div class="row g-4">
                <?php foreach ($myModules as $mod): ?>
                    <?php
                        $subStatus = $mod['submission_status'] ?? null;
                        $isPublished = (($mod['form_status'] ?? '') === 'published');
                        $modId = (int)$mod['id'];
                        $modFullLabel = !empty($mod['parent_module_name']) ? ($mod['parent_module_name'] . ' — ' . $mod['name']) : $mod['name'];
                        $modDeadlineInfo = ($deadlinePassed && $isPublished && $currentYearId > 0)
                            ? is_module_locked_by_deadline(
                                $db,
                                (int)$user['id'],
                                $modId,
                                $currentYearId,
                                $subStatus ? ['status' => $subStatus, 'is_editable' => (int)($mod['submission_editable'] ?? 0)] : null
                            )
                            : ['locked' => false, 'approved' => false, 'request' => null, 'extension_expired' => false];
                        $modPersonalReq = $myLateReqByMod[$modId] ?? null;
                        $modReqPending = ($modPersonalReq && ($modPersonalReq['status'] ?? '') === 'pending');
                        $modReqRejected = ($modPersonalReq && ($modPersonalReq['status'] ?? '') === 'rejected');
                        $modApprovedReq = $modDeadlineInfo['request'] ?? null;
                        $modUnlockedViaHod = (!empty($modDeadlineInfo['approved']) && $modApprovedReq && (int)($modApprovedReq['user_id'] ?? 0) !== (int)$user['id']);

                        if ($subStatus) {
                            $stMeta = get_submission_status_meta($subStatus);
                        } else {
                            $stMeta = ['label' => 'Pending', 'badge' => 'bg-warning-subtle text-warning-emphasis border border-warning border-opacity-25', 'icon' => 'bi-pencil'];
                        }

                        if (!$isPublished) {
                            $btnLabel = 'Form Not Published Yet';
                            $btnClass = 'btn-outline-secondary disabled';
                        } elseif (!empty($modDeadlineInfo['locked'])) {
                            $btnLabel = 'View Form (Locked)';
                            $btnClass = 'btn-outline-secondary';
                        } elseif ($subStatus === 'jdr_approved') {
                            $btnLabel = 'View (Approved by JDR)';
                            $btnClass = 'btn-outline-success';
                        } elseif ($subStatus === 'returned_by_jdr') {
                            $btnLabel = 'Revise & Resubmit (JDR Remarks)';
                            $btnClass = 'btn-danger';
                        } elseif ($subStatus === 'returned_by_hod') {
                            $btnLabel = 'Revise & Resubmit to HOD';
                            $btnClass = 'btn-danger';
                        } elseif ($subStatus === 'forwarded_to_jdr' && (int)$mod['submission_editable'] === 0) {
                            $btnLabel = 'View (With JDR Incharge)';
                            $btnClass = 'btn-outline-info';
                        } elseif (in_array($subStatus, ['pending_hod', 'submitted'], true) && (int)$mod['submission_editable'] === 0) {
                            $btnLabel = 'View (With HOD / Incharge)';
                            $btnClass = 'btn-outline-primary';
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
                                <div class="d-flex align-items-center gap-2">
                                    <span class="rounded bg-primary bg-opacity-10 text-primary p-2 fs-5 lh-1">
                                        <i class="bi <?= htmlspecialchars($mod['icon'] ?: 'bi-box-seam') ?>"></i>
                                    </span>
                                    <?php if (!empty($mod['parent_module_name'])): ?>
                                        <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25 fs-9">
                                            <i class="bi bi-layers me-1"></i><?= htmlspecialchars($mod['parent_module_name']) ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <span class="badge <?= $stMeta['badge'] ?>">
                                    <i class="bi <?= $stMeta['icon'] ?> me-1"></i><?= $stMeta['label'] ?>
                                </span>
                            </div>
                            <div class="card-body p-4 d-flex flex-column">
                                <?php if (!empty($mod['parent_module_name'])): ?>
                                    <div class="text-primary fs-9 fw-semibold mb-1">
                                        <i class="bi bi-layers me-1"></i><?= htmlspecialchars($mod['parent_module_name']) ?>
                                    </div>
                                <?php endif; ?>
                                <h5 class="fw-bold text-dark mb-2"><?= htmlspecialchars($mod['name']) ?></h5>
                                <p class="text-secondary small mb-3 flex-grow-1"><?= htmlspecialchars($mod['description'] ?? 'Module workspace enabled for your account.') ?></p>

                                <?php if (!empty($modDeadlineInfo['locked'])): ?>
                                    <?php if ($modReqPending): ?>
                                        <div class="alert alert-warning py-2 px-3 small mb-3">
                                            <i class="bi bi-hourglass-split me-1"></i><strong>Director Approval Pending</strong> &mdash; Awaiting review of your late submission request.
                                        </div>
                                    <?php elseif ($modReqRejected): ?>
                                        <div class="alert alert-danger py-2 px-3 small mb-3">
                                            <div class="fw-bold"><i class="bi bi-x-circle-fill me-1"></i>Request Rejected by Director</div>
                                            <?php if (!empty($modPersonalReq['director_remarks'])): ?>
                                                <div><?= htmlspecialchars($modPersonalReq['director_remarks']) ?></div>
                                            <?php endif; ?>
                                        </div>
                                    <?php elseif (!empty($modDeadlineInfo['extension_expired'])): ?>
                                        <div class="alert alert-danger py-2 px-3 small mb-3">
                                            <i class="bi bi-calendar-x-fill me-1"></i><strong>Extension Expired</strong> &mdash; Please submit a new approval request to the Director.
                                        </div>
                                    <?php else: ?>
                                        <div class="alert alert-danger py-2 px-3 small mb-3">
                                            <i class="bi bi-lock-fill me-1"></i><strong>Locked &bull; Past Deadline</strong> &mdash; Request Director approval to edit and submit.
                                        </div>
                                    <?php endif; ?>
                                <?php elseif (!empty($modDeadlineInfo['approved'])): ?>
                                    <div class="alert alert-success py-2 px-3 small mb-3">
                                        <i class="bi bi-unlock-fill me-1"></i><strong>Unlocked by Director</strong><?= $modUnlockedViaHod ? ' (via HOD)' : '' ?>
                                        <?php if (!empty($modApprovedReq['extended_until'])): ?>
                                            &mdash; Valid until <strong><?= htmlspecialchars(format_date($modApprovedReq['extended_until'])) ?></strong>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>

                                <?php if ($subStatus === 'returned_by_jdr' && !empty($mod['jdr_remarks'])): ?>
                                    <div class="alert alert-danger py-2 px-3 small mb-3">
                                        <div class="fw-bold"><i class="bi bi-patch-exclamation-fill me-1"></i>JDR Incharge Remarks (Revision Needed):</div>
                                        <div><?= htmlspecialchars($mod['jdr_remarks']) ?></div>
                                    </div>
                                <?php elseif ($subStatus === 'jdr_approved' && !empty($mod['jdr_remarks'])): ?>
                                    <div class="alert alert-success py-2 px-3 small mb-3">
                                        <div class="fw-bold"><i class="bi bi-patch-check-fill me-1"></i>JDR Incharge Remarks:</div>
                                        <div><?= htmlspecialchars($mod['jdr_remarks']) ?></div>
                                    </div>
                                <?php endif; ?>

                                <?php if ($subStatus === 'returned_by_hod' && !empty($mod['hod_remarks'])): ?>
                                    <div class="alert alert-danger py-2 px-3 small mb-3">
                                        <div class="fw-bold"><i class="bi bi-chat-left-text me-1"></i>HOD / Incharge Remarks:</div>
                                        <div><?= htmlspecialchars($mod['hod_remarks']) ?></div>
                                    </div>
                                <?php elseif (!empty($mod['hod_remarks']) && in_array($subStatus, ['forwarded_to_jdr', 'returned_by_jdr', 'jdr_approved'], true)): ?>
                                    <div class="alert alert-light border py-2 px-3 small mb-3">
                                        <div class="fw-semibold text-secondary"><i class="bi bi-chat-left-text me-1"></i>HOD / Incharge Note:</div>
                                        <div class="text-dark"><?= htmlspecialchars($mod['hod_remarks']) ?></div>
                                    </div>
                                <?php endif; ?>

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
                                    <?php if (!empty($modDeadlineInfo['locked']) && !$modReqPending): ?>
                                        <button type="button"
                                                class="btn btn-danger btn-sm fw-semibold"
                                                data-bs-toggle="modal"
                                                data-bs-target="#requestDirectorModal"
                                                data-module-id="<?= $modId ?>"
                                                data-module-name="<?= htmlspecialchars($modFullLabel) ?>">
                                            <i class="bi bi-unlock-fill me-1"></i><?= $modReqRejected ? 'Re-Request Approval' : (!empty($modDeadlineInfo['extension_expired']) ? 'Request New Approval' : 'Request Director Approval') ?>
                                        </button>
                                    <?php endif; ?>
                                    <a href="<?= base_url('module-view.php?module_id=' . $mod['id'] . ($currentYearId ? '&year_id=' . $currentYearId : '')) ?>" class="btn <?= $btnClass ?> btn-sm fw-semibold">
                                        <i class="bi <?= !empty($modDeadlineInfo['locked']) ? 'bi-eye' : 'bi-pencil-square' ?> me-1"></i> <?= $btnLabel ?>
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
                                        <?php if (!empty($pr['parent_module_name'])): ?>
                                            <div class="text-primary fs-9 fw-semibold"><?= htmlspecialchars($pr['parent_module_name']) ?></div>
                                        <?php endif; ?>
                                        <div class="fw-bold text-dark">
                                            <i class="bi <?= htmlspecialchars($pr['module_icon'] ?: 'bi-box-seam') ?> text-primary me-1"></i>
                                            <?= htmlspecialchars($pr['module_name']) ?>
                                        </div>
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

<?php if (!$isAdmin && !$isDirector && !$isJdr && ($isHod || is_nodal_officer()) && $deadlinePassed && !empty($requestableModules)): ?>
<!-- Request Director Approval Modal -->
<div class="modal fade" id="requestDirectorModal" tabindex="-1" aria-labelledby="requestDirectorModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" action="<?= base_url('dashboard.php') ?>" class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
            <input type="hidden" name="action" value="request_director_approval">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(get_csrf_token()) ?>">
            <div class="modal-header bg-danger text-white border-0 py-3">
                <h5 class="modal-title fw-bold" id="requestDirectorModalLabel">
                    <i class="bi bi-unlock-fill me-2"></i>Request Director Approval
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="alert alert-light border small text-secondary mb-3">
                    <i class="bi bi-info-circle-fill text-primary me-1"></i>
                    <?php if ($isHodReviewer): ?>
                        Submit a reason for the missed deadline. Once the Director approves this request, the selected module will be unlocked for your department's Nodal Officers.
                    <?php else: ?>
                        Explain briefly why the module form could not be submitted before <strong><?= htmlspecialchars(format_date($submissionDeadline)) ?></strong>. Once the Director approves, the form will unlock for editing and submission.
                    <?php endif; ?>
                </div>
                <div class="mb-3">
                    <label for="req_module_id" class="form-label fw-semibold text-dark small">Module</label>
                    <select id="req_module_id" name="module_id" class="form-select" required>
                        <option value="">— Select a module —</option>
                        <?php foreach ($requestableModules as $rm): ?>
                            <option value="<?= (int)$rm['id'] ?>">
                                <?= htmlspecialchars($rm['label']) ?><?= (($rm['status'] ?? '') === 'rejected') ? ' (Previously Rejected)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-1">
                    <label for="req_reason" class="form-label fw-semibold text-dark small">Reason for Late Submission <span class="text-danger">*</span></label>
                    <textarea id="req_reason" name="reason" class="form-control" rows="4" maxlength="2000" required placeholder="State clearly why this module could not be submitted before the deadline..."></textarea>
                    <div class="form-text fs-9">Maximum 2,000 characters. Your request will be reviewed by the Director.</div>
                </div>
            </div>
            <div class="modal-footer bg-light border-0 py-3">
                <button type="button" class="btn btn-outline-secondary btn-sm fw-semibold" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger btn-sm fw-semibold">
                    <i class="bi bi-send-fill me-1"></i>Send Request to Director
                </button>
            </div>
        </form>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var reqModal = document.getElementById('requestDirectorModal');
    if (!reqModal) return;
    reqModal.addEventListener('show.bs.modal', function (event) {
        var btn = event.relatedTarget;
        var selectEl = document.getElementById('req_module_id');
        if (!selectEl) return;
        if (btn && btn.getAttribute('data-module-id')) {
            selectEl.value = btn.getAttribute('data-module-id');
        } else if (selectEl.options.length === 2) {
            selectEl.selectedIndex = 1;
        }
    });
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
