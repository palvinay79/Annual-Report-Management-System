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
