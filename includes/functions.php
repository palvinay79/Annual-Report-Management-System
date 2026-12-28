<?php
/**
 * Utility Functions for ARMS
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';

function sanitize(?string $data): string {
    return htmlspecialchars(trim((string)$data), ENT_QUOTES, 'UTF-8');
}

function format_date(?string $date): string {
    if (!$date) return '—';
    $ts = strtotime($date);
    return $ts ? date('M d, Y', $ts) : '—';
}

function format_datetime(?string $date): string {
    if (!$date) return '—';
    $ts = strtotime($date);
    return $ts ? date('M d, Y h:i A', $ts) : '—';
}

/**
 * Returns all departments ordered alphabetically.
 */
function get_all_departments(bool $activeOnly = false): array {
    $db = getDb();
    if (!$db) return [];
    $whereSql = $activeOnly ? 'WHERE is_active = 1' : '';
    return $db->query("SELECT * FROM departments {$whereSql} ORDER BY name ASC")->fetchAll();
}

/**
 * Fetches a single department by ID.
 */
function get_department_by_id(int $departmentId): ?array {
    if ($departmentId <= 0) return null;
    $db = getDb();
    if (!$db) return null;
    $stmt = $db->prepare("SELECT * FROM departments WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $departmentId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Returns modules assigned to a specific user's registered department, along with form status.
 * Modules are assigned strictly to departments; users inherit access via their department.
 */
function get_user_assigned_modules(int $userId): array {
    $db = getDb();
    if (!$db) return [];
    $stmt = $db->prepare("
        SELECT m.*,
               pm.name AS parent_module_name,
               pm.icon AS parent_module_icon,
               pm.display_order AS parent_display_order,
               dma.assigned_at,
               d.name AS department_name,
               f.id AS form_id, f.status AS form_status, f.title AS form_title
        FROM users u
        JOIN departments d ON d.id = u.department_id AND d.is_active = 1
        JOIN department_module_assignments dma ON dma.department_id = d.id
        JOIN modules m ON m.id = dma.module_id AND m.is_active = 1
        LEFT JOIN modules pm ON pm.id = m.parent_id
        LEFT JOIN forms f ON f.module_id = m.id
        WHERE u.id = :uid
        ORDER BY COALESCE(pm.display_order, m.display_order, 0) ASC,
                 COALESCE(pm.name, m.name) ASC,
                 CASE WHEN m.parent_id IS NULL THEN 0 ELSE 1 END ASC,
                 COALESCE(m.display_order, 0) ASC,
                 m.name ASC
    ");
    $stmt->execute([':uid' => $userId]);
    return $stmt->fetchAll();
}

/**
 * Returns all modules annotated with parent_module_name, ordered by serial display_order then parent/child name.
 */
function get_modules_with_parent(bool $activeOnly = false): array {
    $db = getDb();
    if (!$db) return [];
    $whereSql = $activeOnly ? 'WHERE m.is_active = 1' : '';
    return $db->query("
        SELECT m.*,
               pm.name AS parent_module_name,
               pm.code AS parent_module_code,
               pm.icon AS parent_module_icon,
               pm.display_order AS parent_display_order
        FROM modules m
        LEFT JOIN modules pm ON pm.id = m.parent_id
        {$whereSql}
        ORDER BY COALESCE(pm.display_order, m.display_order, 0) ASC,
                 COALESCE(pm.name, m.name) ASC,
                 CASE WHEN m.parent_id IS NULL THEN 0 ELSE 1 END ASC,
                 COALESCE(m.display_order, 0) ASC,
                 m.name ASC
    ")->fetchAll();
}

/**
 * Checks whether a user has access to a given module through their assigned department.
 */
function user_can_access_module(PDO $db, int $userId, int $moduleId): bool {
    $stmt = $db->prepare("
        SELECT dma.id
        FROM users u
        JOIN departments d ON d.id = u.department_id AND d.is_active = 1
        JOIN department_module_assignments dma ON dma.department_id = d.id AND dma.module_id = :mid
        JOIN modules m ON m.id = dma.module_id AND m.is_active = 1
        WHERE u.id = :uid
        LIMIT 1
    ");
    $stmt->execute([':uid' => $userId, ':mid' => $moduleId]);
    return (bool)$stmt->fetchColumn();
}

/**
 * Returns all Annual Reporting Years ordered with Current first, then newest label first.
 */
function get_all_annual_years(bool $activeOnly = false): array {
    $db = getDb();
    if (!$db) return [];
    $whereSql = $activeOnly ? 'WHERE is_active = 1' : '';
    return $db->query("SELECT * FROM annual_years {$whereSql} ORDER BY is_current DESC, year_label DESC")->fetchAll();
}

/**
 * Returns the single currently active Annual Reporting Year (is_current = 1).
 */
function get_current_annual_year(): ?array {
    $db = getDb();
    if (!$db) return null;
    $row = $db->query("SELECT * FROM annual_years WHERE is_current = 1 ORDER BY id DESC LIMIT 1")->fetch();
    if (!$row) {
        $row = $db->query("SELECT * FROM annual_years WHERE is_active = 1 ORDER BY year_label DESC LIMIT 1")->fetch();
    }
    return $row ?: null;
}

/**
 * Fetches a single Annual Reporting Year by ID.
 */
function get_annual_year_by_id(int $yearId): ?array {
    if ($yearId <= 0) return null;
    $db = getDb();
    if (!$db) return null;
    $stmt = $db->prepare("SELECT * FROM annual_years WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $yearId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Checks whether a department reports directly to the JDR Incharge
 * (either explicitly configured via reports_to = 'jdr' or the legacy JDR department).
 */
function is_jdr_department(?int $departmentId, ?string $deptCode = null, ?string $deptName = null, ?string $reportsTo = null): bool {
    if ($reportsTo !== null && trim($reportsTo) !== '') {
        return strtolower(trim($reportsTo)) === 'jdr';
    }
    if ($departmentId && $departmentId > 0) {
        $dept = get_department_by_id($departmentId);
        if ($dept) {
            $rt = strtolower(trim((string)($dept['reports_to'] ?? '')));
            if ($rt !== '') {
                return $rt === 'jdr';
            }
            return (strtoupper(trim((string)($dept['code'] ?? ''))) === DEPT_JDR_CODE)
                || (strtoupper(trim((string)($dept['name'] ?? ''))) === 'JDR');
        }
    }
    if ($deptCode !== null && strtoupper(trim($deptCode)) === DEPT_JDR_CODE) {
        return true;
    }
    if ($deptName !== null && strtoupper(trim($deptName)) === 'JDR') {
        return true;
    }
    return false;
}

/**
 * Returns the count of submissions pending HOD / Incharge review for a given department (current year optional).
 */
function get_hod_pending_count(int $departmentId, int $yearId = 0): int {
    if ($departmentId <= 0) return 0;
    $db = getDb();
    if (!$db) return 0;
    $sql = "
        SELECT COUNT(*)
        FROM form_submissions s
        JOIN users u ON u.id = s.user_id
        WHERE u.department_id = :did
          AND s.status IN ('pending_hod', 'submitted')
    ";
    $params = [':did' => $departmentId];
    if ($yearId > 0) {
        $sql .= " AND s.annual_year_id = :yid";
        $params[':yid'] = $yearId;
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

/**
 * Returns the count of submissions pending JDR Incharge approval across all departments (current year optional).
 */
function get_jdr_pending_count(int $yearId = 0): int {
    $db = getDb();
    if (!$db) return 0;
    $sql = "SELECT COUNT(*) FROM form_submissions WHERE status = 'forwarded_to_jdr'";
    $params = [];
    if ($yearId > 0) {
        $sql .= " AND annual_year_id = :yid";
        $params[':yid'] = $yearId;
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

/**
 * Summary statistics for Admin dashboard.
 */
function get_admin_stats(): array {
    $db = getDb();
    $totalUsers       = (int)$db->query("SELECT COUNT(*) FROM users")->fetchColumn();
    $activeUsers      = (int)$db->query("SELECT COUNT(*) FROM users WHERE is_active = 1 AND approval_status = 'approved'")->fetchColumn();
    $pendingUsers     = (int)$db->query("SELECT COUNT(*) FROM users WHERE approval_status = 'pending'")->fetchColumn();
    $totalDepartments = (int)$db->query("SELECT COUNT(*) FROM departments")->fetchColumn();
    $totalModules     = (int)$db->query("SELECT COUNT(*) FROM modules")->fetchColumn();
    $totalAssignments = (int)$db->query("SELECT COUNT(*) FROM department_module_assignments")->fetchColumn();
    $totalSubmissions = (int)$db->query("SELECT COUNT(*) FROM form_submissions")->fetchColumn();
    $publishedForms   = (int)$db->query("SELECT COUNT(*) FROM forms WHERE status = 'published'")->fetchColumn();
    $currentYear      = get_current_annual_year();
    $currentYearSubs  = 0;
    $pendingHodCount  = 0;
    $forwardedCount   = 0;
    $jdrApprovedCount = 0;
    $returnedJdrCount = 0;
    if ($currentYear) {
        $curYid = (int)$currentYear['id'];
        $stmtCys = $db->prepare("SELECT COUNT(*) FROM form_submissions WHERE annual_year_id = :yid");
        $stmtCys->execute([':yid' => $curYid]);
        $currentYearSubs = (int)$stmtCys->fetchColumn();

        $stmtPh = $db->prepare("SELECT COUNT(*) FROM form_submissions WHERE annual_year_id = :yid AND status IN ('pending_hod', 'submitted')");
        $stmtPh->execute([':yid' => $curYid]);
        $pendingHodCount = (int)$stmtPh->fetchColumn();

        $stmtFw = $db->prepare("SELECT COUNT(*) FROM form_submissions WHERE annual_year_id = :yid AND status = 'forwarded_to_jdr'");
        $stmtFw->execute([':yid' => $curYid]);
        $forwardedCount = (int)$stmtFw->fetchColumn();

        $stmtJa = $db->prepare("SELECT COUNT(*) FROM form_submissions WHERE annual_year_id = :yid AND status = 'jdr_approved'");
        $stmtJa->execute([':yid' => $curYid]);
        $jdrApprovedCount = (int)$stmtJa->fetchColumn();

        $stmtJr = $db->prepare("SELECT COUNT(*) FROM form_submissions WHERE annual_year_id = :yid AND status = 'returned_by_jdr'");
        $stmtJr->execute([':yid' => $curYid]);
        $returnedJdrCount = (int)$stmtJr->fetchColumn();
    }

    return [
        'total_users'              => $totalUsers,
        'active_users'             => $activeUsers,
        'pending_users'            => $pendingUsers,
        'total_departments'        => $totalDepartments,
        'total_modules'            => $totalModules,
        'total_assignments'        => $totalAssignments,
        'total_submissions'        => $totalSubmissions,
        'published_forms'          => $publishedForms,
        'current_year'             => $currentYear,
        'current_year_submissions' => $currentYearSubs,
        'pending_hod_count'        => $pendingHodCount,
        'forwarded_jdr_count'      => $forwardedCount,
        'jdr_pending_count'        => $forwardedCount,
        'jdr_approved_count'       => $jdrApprovedCount,
        'returned_by_jdr_count'    => $returnedJdrCount,
    ];
}

/**
 * Returns unseen (new or updated since Admin last visited Form Submissions) non-draft submission counts.
 */
function get_admin_unseen_submissions_info(int $adminUserId, int $yearId = 0): array {
    $db = getDb();
    if (!$db || $adminUserId <= 0) {
        return ['total' => 0, 'jdr_approved' => 0];
    }
    try {
        $lastSeen = get_app_setting($db, 'admin_seen_submissions_u' . $adminUserId) ?? '';
        $where = ["status != 'draft'"];
        $params = [];
        if ($yearId > 0) {
            $where[] = 'annual_year_id = :yid';
            $params[':yid'] = $yearId;
        }
        if ($lastSeen !== '') {
            $where[] = 'COALESCE(updated_at, submitted_at, created_at) > :seen';
            $params[':seen'] = $lastSeen;
        }
        $whereSql = implode(' AND ', $where);

        $stmtTotal = $db->prepare("SELECT COUNT(*) FROM form_submissions WHERE {$whereSql}");
        $stmtTotal->execute($params);
        $total = (int)$stmtTotal->fetchColumn();

        $stmtApp = $db->prepare("SELECT COUNT(*) FROM form_submissions WHERE {$whereSql} AND status = 'jdr_approved'");
        $stmtApp->execute($params);
        $jdrApproved = (int)$stmtApp->fetchColumn();

        return ['total' => $total, 'jdr_approved' => $jdrApproved];
    } catch (Throwable $e) {
        return ['total' => 0, 'jdr_approved' => 0];
    }
}

/**
 * Marks all current non-draft form submissions as seen for the given Admin user.
 */
function mark_admin_submissions_seen(int $adminUserId): void {
    $db = getDb();
    if (!$db || $adminUserId <= 0) {
        return;
    }
    try {
        $maxTs = $db->query("SELECT MAX(COALESCE(updated_at, submitted_at, created_at)) FROM form_submissions WHERE status != 'draft'")->fetchColumn();
        $marker = ($maxTs && is_string($maxTs) && trim($maxTs) !== '') ? trim($maxTs) : date('Y-m-d H:i:s');
        set_app_setting($db, 'admin_seen_submissions_u' . $adminUserId, $marker);
    } catch (Throwable $e) {
        // Non-fatal
    }
}

/**
 * Returns the single Director account if created, otherwise null.
 */
function get_director_user(): ?array {
    $db = getDb();
    if (!$db) return null;
    try {
        $stmt = $db->prepare("SELECT * FROM users WHERE role = :role ORDER BY id ASC LIMIT 1");
        $stmt->execute([':role' => ROLE_DIRECTOR]);
        $row = $stmt->fetch();
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Returns the global report submission deadline date ('YYYY-MM-DD') configured by System Admin, or null.
 */
function get_submission_deadline(): ?string {
    $db = getDb();
    if (!$db) return null;
    $val = trim((string)(get_app_setting($db, 'submission_deadline') ?? ''));
    if ($val === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
        return null;
    }
    return $val;
}

/**
 * Returns optional deadline note configured by System Admin.
 */
function get_submission_deadline_note(): ?string {
    $db = getDb();
    if (!$db) return null;
    $val = trim((string)(get_app_setting($db, 'submission_deadline_note') ?? ''));
    return $val !== '' ? $val : null;
}

/**
 * Returns true if the submission deadline is set and the current server time is past 23:59:59 on that date.
 */
function is_submission_deadline_passed(?string $deadlineDate = null): bool {
    $d = ($deadlineDate !== null) ? trim($deadlineDate) : (get_submission_deadline() ?? '');
    if ($d === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
        return false;
    }
    $cutoffTs = strtotime($d . ' 23:59:59');
    return ($cutoffTs !== false) && (time() > $cutoffTs);
}

/**
 * Returns whole days remaining until deadline (0 = due today, negative = days overdue), or null if unset.
 */
function get_days_until_deadline(?string $deadlineDate = null): ?int {
    $d = ($deadlineDate !== null) ? trim($deadlineDate) : (get_submission_deadline() ?? '');
    if ($d === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
        return null;
    }
    $todayTs = strtotime(date('Y-m-d'));
    $dueTs   = strtotime($d);
    if ($todayTs === false || $dueTs === false) {
        return null;
    }
    return (int)floor(($dueTs - $todayTs) / 86400);
}

/**
 * Returns the latest late submission extension request for a given user, module, and annual year.
 */
function get_late_submission_request(PDO $db, int $userId, int $moduleId, int $annualYearId): ?array {
    if ($userId <= 0 || $moduleId <= 0 || $annualYearId <= 0) {
        return null;
    }
    try {
        $stmt = $db->prepare("
            SELECT lsr.*, d.full_name AS director_name
            FROM late_submission_requests lsr
            LEFT JOIN users d ON d.id = lsr.director_id
            WHERE lsr.user_id = :uid AND lsr.module_id = :mid AND lsr.annual_year_id = :yid
            ORDER BY lsr.id DESC
            LIMIT 1
        ");
        $stmt->execute([':uid' => $userId, ':mid' => $moduleId, ':yid' => $annualYearId]);
        $row = $stmt->fetch();
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Checks whether a department's HOD / Incharge holds an active approved late submission request for a module.
 */
function get_department_hod_approved_request(PDO $db, int $deptId, int $moduleId, int $annualYearId): ?array {
    if ($deptId <= 0 || $moduleId <= 0 || $annualYearId <= 0) {
        return null;
    }
    try {
        $stmt = $db->prepare("
            SELECT lsr.*, d.full_name AS director_name, u.full_name AS requester_name
            FROM late_submission_requests lsr
            JOIN users u ON u.id = lsr.user_id AND u.role = 'HOD'
            LEFT JOIN users d ON d.id = lsr.director_id
            WHERE lsr.department_id = :did
              AND lsr.module_id = :mid
              AND lsr.annual_year_id = :yid
              AND lsr.status = 'approved'
            ORDER BY lsr.id DESC
            LIMIT 1
        ");
        $stmt->execute([':did' => $deptId, ':mid' => $moduleId, ':yid' => $annualYearId]);
        $row = $stmt->fetch();
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Checks whether a user (or their department via HOD request) has an active Director approval to submit/edit a module past the deadline.
 */
function has_active_director_approval(PDO $db, int $userId, int $moduleId, int $annualYearId): array {
    $isReqActive = static function (array $req): array {
        $ext = trim((string)($req['extended_until'] ?? ''));
        if ($ext !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $ext)) {
            $extCutoff = strtotime($ext . ' 23:59:59');
            if ($extCutoff !== false && time() > $extCutoff) {
                return ['approved' => false, 'extension_expired' => true];
            }
        }
        return ['approved' => true, 'extension_expired' => false];
    };

    $req = get_late_submission_request($db, $userId, $moduleId, $annualYearId);
    if ($req && ($req['status'] ?? '') === 'approved') {
        $chk = $isReqActive($req);
        if ($chk['approved']) {
            return ['approved' => true, 'request' => $req, 'extension_expired' => false];
        }
    }

    // Fallback: check if the user's department HOD obtained an active Director approval for this module
    try {
        $stmtD = $db->prepare("SELECT department_id FROM users WHERE id = :uid LIMIT 1");
        $stmtD->execute([':uid' => $userId]);
        $deptId = (int)($stmtD->fetchColumn() ?: 0);
        if ($deptId > 0) {
            $hodReq = get_department_hod_approved_request($db, $deptId, $moduleId, $annualYearId);
            if ($hodReq) {
                $chk = $isReqActive($hodReq);
                if ($chk['approved']) {
                    return ['approved' => true, 'request' => $hodReq, 'extension_expired' => false];
                }
            }
        }
    } catch (Throwable $e) {
        // Ignore fallback errors
    }

    if ($req && ($req['status'] ?? '') === 'approved') {
        return ['approved' => false, 'request' => $req, 'extension_expired' => true];
    }

    return ['approved' => false, 'request' => $req, 'extension_expired' => false];
}

/**
 * Evaluates whether a module form is locked for a user due to the global submission deadline.
 */
function is_module_locked_by_deadline(PDO $db, int $userId, int $moduleId, int $annualYearId, ?array $submission = null): array {
    $deadline = get_submission_deadline();
    if (!$deadline || !is_submission_deadline_passed($deadline)) {
        return ['locked' => false, 'deadline' => $deadline, 'approved' => false, 'request' => null, 'extension_expired' => false];
    }

    // Already submitted & locked by workflow — normal submission lock applies instead of deadline prompt
    $workflowLocked = ['pending_hod', 'forwarded_to_jdr', 'jdr_approved', 'submitted'];
    if ($submission && in_array($submission['status'] ?? '', $workflowLocked, true) && (int)($submission['is_editable'] ?? 0) === 0) {
        return ['locked' => false, 'deadline' => $deadline, 'approved' => false, 'request' => null, 'extension_expired' => false];
    }

    $approval = has_active_director_approval($db, $userId, $moduleId, $annualYearId);
    if ($approval['approved']) {
        return [
            'locked'            => false,
            'deadline'          => $deadline,
            'approved'          => true,
            'request'           => $approval['request'],
            'extension_expired' => false,
        ];
    }

    return [
        'locked'            => true,
        'deadline'          => $deadline,
        'approved'          => false,
        'request'           => $approval['request'],
        'extension_expired' => !empty($approval['extension_expired']),
    ];
}

/**
 * Count of pending late submission approval requests awaiting Director review.
 */
function get_pending_late_requests_count(): int {
    $db = getDb();
    if (!$db) return 0;
    try {
        return (int)$db->query("SELECT COUNT(*) FROM late_submission_requests WHERE status = 'pending'")->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Computes department × assigned-module submission tracking for Admin & Director visibility,
 * highlighting exactly where submissions are Not Started, Draft, Returned, Pending HOD, or Pending JDR.
 */
function get_pending_submission_gaps(PDO $db, int $yearId): array {
    $rows = [];
    $summary = [
        'total_expected' => 0,
        'not_started'    => 0,
        'draft'          => 0,
        'returned'       => 0,
        'pending_hod'    => 0,
        'pending_jdr'    => 0,
        'jdr_approved'   => 0,
    ];
    if ($yearId <= 0) {
        return ['rows' => $rows, 'summary' => $summary];
    }

    $assignments = $db->query("
        SELECT d.id AS dept_id, d.name AS dept_name, d.code AS dept_code, d.reports_to AS dept_reports_to,
               m.id AS module_id, m.name AS module_name, m.display_order AS module_order,
               pm.name AS parent_module_name, pm.display_order AS parent_order,
               f.id AS form_id, f.status AS form_status
        FROM department_module_assignments dma
        JOIN departments d ON d.id = dma.department_id AND d.is_active = 1
        JOIN modules m ON m.id = dma.module_id AND m.is_active = 1
        LEFT JOIN modules pm ON pm.id = m.parent_id
        LEFT JOIN forms f ON f.module_id = m.id
        ORDER BY d.name ASC,
                 COALESCE(pm.display_order, m.display_order, 0) ASC,
                 COALESCE(pm.name, m.name) ASC,
                 CASE WHEN m.parent_id IS NULL THEN 0 ELSE 1 END ASC,
                 COALESCE(m.display_order, 0) ASC,
                 m.name ASC
    ")->fetchAll();

    // Active approved submitter-eligible users grouped by department
    $usersByDept = [];
    $allUsers = $db->query("
        SELECT id, full_name, email, role, department_id
        FROM users
        WHERE is_active = 1 AND approval_status = 'approved'
          AND department_id IS NOT NULL
          AND role IN ('HOD', 'NODAL_OFFICER', 'USER')
        ORDER BY full_name ASC
    ")->fetchAll();
    foreach ($allUsers as $u) {
        $usersByDept[(int)$u['department_id']][] = $u;
    }

    // Submissions map for selected annual year: [dept_id][module_id] => list of submissions
    $stmtSubs = $db->prepare("
        SELECT s.id, s.module_id, s.user_id, s.status, s.updated_at, s.submitted_at,
               u.full_name AS user_name, u.email AS user_email, u.department_id
        FROM form_submissions s
        JOIN users u ON u.id = s.user_id
        WHERE s.annual_year_id = :yid
    ");
    $stmtSubs->execute([':yid' => $yearId]);
    $subByDeptMod = [];
    foreach ($stmtSubs->fetchAll() as $sr) {
        $did = (int)($sr['department_id'] ?? 0);
        $mid = (int)($sr['module_id'] ?? 0);
        $subByDeptMod[$did][$mid][] = $sr;
    }

    // Late requests map for selected annual year: [user_id][module_id] => latest request
    $stmtReqs = $db->prepare("
        SELECT id, user_id, department_id, module_id, status, extended_until
        FROM late_submission_requests
        WHERE annual_year_id = :yid
        ORDER BY id ASC
    ");
    $stmtReqs->execute([':yid' => $yearId]);
    $reqByUserMod = [];
    $reqByDeptModPending = [];
    foreach ($stmtReqs->fetchAll() as $lr) {
        $reqByUserMod[(int)$lr['user_id']][(int)$lr['module_id']] = $lr;
        if ($lr['status'] === 'pending') {
            $reqByDeptModPending[(int)($lr['department_id'] ?? 0)][(int)$lr['module_id']] = true;
        }
    }

    foreach ($assignments as $a) {
        $did = (int)$a['dept_id'];
        $mid = (int)$a['module_id'];
        $isJdrDept = is_jdr_department($did, $a['dept_code'] ?? null, $a['dept_name'] ?? null, $a['dept_reports_to'] ?? null);
        $deptUsers = $usersByDept[$did] ?? [];

        // Expected submitters: for JDR-direct departments, HOD/Incharge (or legacy Nodal); for standard depts, Nodal Officers
        $submitters = [];
        foreach ($deptUsers as $du) {
            $r = $du['role'];
            if ($isJdrDept) {
                if (in_array($r, [ROLE_HOD, ROLE_NODAL, ROLE_USER], true)) {
                    $submitters[] = $du;
                }
            } else {
                if (in_array($r, [ROLE_NODAL, ROLE_USER], true)) {
                    $submitters[] = $du;
                }
            }
        }

        $subs = $subByDeptMod[$did][$mid] ?? [];
        $subByUser = [];
        foreach ($subs as $s) {
            $subByUser[(int)$s['user_id']] = $s;
        }

        // Determine representative row status for this dept×module
        $statusKey = 'not_started';
        $latestSub = null;
        if (!empty($subs)) {
            $rank = [
                'jdr_approved'     => 6,
                'forwarded_to_jdr' => 5,
                'pending_hod'      => 4,
                'submitted'        => 4,
                'returned_by_jdr'  => 3,
                'returned_by_hod'  => 3,
                'reopened'         => 2,
                'draft'            => 1,
            ];
            $bestRank = 0;
            foreach ($subs as $s) {
                $rk = $rank[$s['status']] ?? 0;
                if ($rk >= $bestRank) {
                    $bestRank = $rk;
                    $latestSub = $s;
                }
            }
            $st = $latestSub['status'];
            if ($st === 'jdr_approved') {
                $statusKey = 'jdr_approved';
            } elseif ($st === 'forwarded_to_jdr') {
                $statusKey = 'pending_jdr';
            } elseif ($st === 'pending_hod' || $st === 'submitted') {
                $statusKey = 'pending_hod';
            } elseif (in_array($st, ['returned_by_hod', 'returned_by_jdr', 'reopened'], true)) {
                $statusKey = 'returned';
            } else {
                $statusKey = 'draft';
            }
        }

        $summary['total_expected']++;
        $summary[$statusKey]++;

        $missingOfficers = [];
        if (empty($subs)) {
            foreach ($submitters as $su) {
                $missingOfficers[] = $su['full_name'];
            }
        }

        $rows[] = [
            'dept_id'           => $did,
            'dept_name'         => $a['dept_name'],
            'is_jdr_dept'       => $isJdrDept,
            'module_id'         => $mid,
            'module_name'       => $a['module_name'],
            'parent_name'       => $a['parent_module_name'] ?? '',
            'form_published'    => (($a['form_status'] ?? '') === 'published'),
            'status_key'        => $statusKey,
            'submission'        => $latestSub,
            'submitter_count'   => count($submitters),
            'officer_names'     => $missingOfficers,
            'has_pending_req'   => !empty($reqByDeptModPending[$did][$mid]),
        ];
    }

    return ['rows' => $rows, 'summary' => $summary];
}
