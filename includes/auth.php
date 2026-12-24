<?php
/**
 * Authentication and Session Management
 * JDR is Admin Only
 */

if (session_status() === PHP_SESSION_NONE) {
    if (!headers_sent()) {
        @ini_set('session.cookie_httponly', '1');
        @ini_set('session.use_only_cookies', '1');
    }
    @session_start();
}

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/database.php';

function is_logged_in(): bool {
    return isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);
}

function get_role_label(string $role): string {
    switch ($role) {
        case ROLE_ADMIN:
            return 'Admin (Administrator)';
        case ROLE_DIRECTOR:
            return 'Director';
        case ROLE_JDR:
            return 'JDR Incharge';
        case ROLE_HOD:
            return 'HOD / Incharge';
        case ROLE_NODAL:
        case ROLE_USER:
        default:
            return 'Nodal Officer';
    }
}

function is_admin(): bool {
    return is_logged_in() && ($_SESSION['user_role'] ?? '') === ROLE_ADMIN;
}

function is_director(): bool {
    return is_logged_in() && ($_SESSION['user_role'] ?? '') === ROLE_DIRECTOR;
}

function is_jdr(): bool {
    return is_logged_in() && ($_SESSION['user_role'] ?? '') === ROLE_JDR;
}

function is_hod(): bool {
    return is_logged_in() && ($_SESSION['user_role'] ?? '') === ROLE_HOD;
}

function is_nodal_officer(): bool {
    if (!is_logged_in()) return false;
    $r = $_SESSION['user_role'] ?? '';
    return ($r === ROLE_NODAL || $r === ROLE_USER);
}

function get_current_user_data(bool $forceRefresh = false): ?array {
    if (!is_logged_in()) {
        return null;
    }

    static $cachedUser = null;
    if ($cachedUser !== null && !$forceRefresh) {
        return $cachedUser;
    }

    $userId = (int)$_SESSION['user_id'];
    $db = getDb();
    if ($db) {
        try {
            $stmt = $db->prepare("
                SELECT u.*,
                       d.name AS dept_name,
                       d.code AS dept_code,
                       d.reports_to AS dept_reports_to
                FROM users u
                LEFT JOIN departments d ON d.id = u.department_id
                WHERE u.id = :id
                LIMIT 1
            ");
            $stmt->execute([':id' => $userId]);
            $row = $stmt->fetch();
            if (!$row || (int)($row['is_active'] ?? 1) !== 1 || (($row['approval_status'] ?? 'approved') !== 'approved')) {
                $cachedUser = null;
                logout_user();
                return null;
            }
            refresh_user_session($row);
            $deptDisplay = !empty($row['dept_name']) ? $row['dept_name'] : ($row['department'] ?? '');
            $cachedUser = [
                'id'                    => (int)$row['id'],
                'email'                 => $row['email'],
                'full_name'             => $row['full_name'],
                'role'                  => $row['role'],
                'role_title'            => get_role_label($row['role']),
                'designation'           => $row['designation'] ?? '',
                'department_id'         => !empty($row['department_id']) ? (int)$row['department_id'] : null,
                'department'            => $deptDisplay,
                'department_code'       => $row['dept_code'] ?? '',
                'department_reports_to' => $row['dept_reports_to'] ?? null,
                'phone'                 => $row['phone'] ?? '',
                'is_active'             => (int)($row['is_active'] ?? 1),
                'approval_status'       => $row['approval_status'] ?? 'approved',
                'created_at'            => $row['created_at'] ?? null,
            ];
            return $cachedUser;
        } catch (Throwable $e) {
            // Fall back to session cache on transient error
        }
    }

    $sessRole = $_SESSION['user_role'] ?? ROLE_NODAL;
    return [
        'id'              => $userId,
        'email'           => $_SESSION['user_email'] ?? '',
        'full_name'       => $_SESSION['user_name'] ?? 'User',
        'role'            => $sessRole,
        'role_title'      => get_role_label($sessRole),
        'designation'     => $_SESSION['user_designation'] ?? '',
        'department_id'         => $_SESSION['user_department_id'] ?? null,
        'department'            => $_SESSION['user_department'] ?? '',
        'department_code'       => $_SESSION['user_department_code'] ?? '',
        'department_reports_to' => $_SESSION['user_department_reports_to'] ?? 'incharge',
        'phone'                 => $_SESSION['user_phone'] ?? '',
        'is_active'       => 1,
        'approval_status' => 'approved',
        'created_at'      => null,
    ];
}

function require_login(): void {
    $user = get_current_user_data();
    if (!$user) {
        $currentUrl = urlencode($_SERVER['REQUEST_URI'] ?? '');
        redirect("login.php?redirect={$currentUrl}");
    }
}

function require_admin(): void {
    require_login();
    if (!is_admin()) {
        http_response_code(403);
        include __DIR__ . '/header.php';
        echo '<div class="container py-5"><div class="alert alert-danger shadow-sm">
                <h4 class="alert-heading"><i class="bi bi-shield-lock-fill me-2"></i>Access Restricted</h4>
                <p>Only the System Administrator can access this management section.</p>
                <hr>
                <a href="' . base_url('dashboard.php') . '" class="btn btn-primary"><i class="bi bi-arrow-left me-1"></i>Return to Dashboard</a>
              </div></div>';
        include __DIR__ . '/footer.php';
        exit;
    }
}

function require_admin_or_director(): void {
    require_login();
    if (!is_admin() && !is_director()) {
        http_response_code(403);
        include __DIR__ . '/header.php';
        echo '<div class="container py-5"><div class="alert alert-danger shadow-sm">
                <h4 class="alert-heading"><i class="bi bi-shield-lock-fill me-2"></i>Access Restricted</h4>
                <p>Only the System Administrator or Director can view this section.</p>
                <hr>
                <a href="' . base_url('dashboard.php') . '" class="btn btn-primary"><i class="bi bi-arrow-left me-1"></i>Return to Dashboard</a>
              </div></div>';
        include __DIR__ . '/footer.php';
        exit;
    }
}

function require_jdr_or_admin(): void {
    require_login();
    if (!is_admin() && !is_jdr()) {
        http_response_code(403);
        include __DIR__ . '/header.php';
        echo '<div class="container py-5"><div class="alert alert-danger shadow-sm">
                <h4 class="alert-heading"><i class="bi bi-shield-lock-fill me-2"></i>Access Restricted</h4>
                <p>Only the JDR Incharge or System Administrator can access this section.</p>
                <hr>
                <a href="' . base_url('dashboard.php') . '" class="btn btn-primary"><i class="bi bi-arrow-left me-1"></i>Return to Dashboard</a>
              </div></div>';
        include __DIR__ . '/footer.php';
        exit;
    }
}

function require_reviewer(): void {
    require_login();
    if (!is_admin() && !is_director() && !is_jdr() && !is_hod()) {
        http_response_code(403);
        include __DIR__ . '/header.php';
        echo '<div class="container py-5"><div class="alert alert-danger shadow-sm">
                <h4 class="alert-heading"><i class="bi bi-shield-lock-fill me-2"></i>Access Restricted</h4>
                <p>Only a Department HOD / Incharge, JDR Incharge, Director, or System Administrator can access the review panel.</p>
                <hr>
                <a href="' . base_url('dashboard.php') . '" class="btn btn-primary"><i class="bi bi-arrow-left me-1"></i>Return to Dashboard</a>
              </div></div>';
        include __DIR__ . '/footer.php';
        exit;
    }
}

function require_hod_or_admin(): void {
    require_reviewer();
}

function verify_user_password(string $plainPassword, array $user): bool {
    $hash = (string)($user['password_hash'] ?? '');
    if ($hash !== '' && password_verify($plainPassword, $hash)) {
        return true;
    }
    // Compatibility fallback exclusively for legacy static MySQL seed hash
    if ($hash === '$2y$10$wKqC.fH/d7F8iFwzN6h5dO7m0i9Qe5I2C8uY2xL4wY9Q7uFq9oZ2m' && $plainPassword === 'admin123') {
        return true;
    }
    return false;
}

function get_user_login_block_reason(array $user): ?string {
    $approval = $user['approval_status'] ?? 'approved';
    $isActive = (int)($user['is_active'] ?? 1);

    if ($approval === 'pending') {
        return 'Your account is pending approval by the Administrator. You will be able to sign in once your registration is approved.';
    }
    if ($approval === 'rejected') {
        return 'Your registration request was declined by the Administrator. Please contact your administrator for details.';
    }
    if ($isActive !== 1) {
        return 'Your account is currently deactivated. Please contact the Administrator.';
    }
    return null;
}

function refresh_user_session(array $user): void {
    $_SESSION['user_id']              = (int)$user['id'];
    $_SESSION['user_email']           = $user['email'];
    $_SESSION['user_name']            = $user['full_name'];
    $_SESSION['user_role']            = $user['role'];
    $_SESSION['user_designation']     = $user['designation'] ?? '';
    $_SESSION['user_department_id']         = !empty($user['department_id']) ? (int)$user['department_id'] : null;
    $_SESSION['user_department']            = !empty($user['dept_name']) ? $user['dept_name'] : ($user['department'] ?? '');
    $_SESSION['user_department_code']       = $user['dept_code'] ?? '';
    $_SESSION['user_department_reports_to'] = (strtolower(trim((string)($user['dept_reports_to'] ?? 'incharge'))) === 'jdr') ? 'jdr' : 'incharge';
    $_SESSION['user_phone']                 = $user['phone'] ?? '';
}

function login_user(array $user): void {
    session_regenerate_id(true);
    refresh_user_session($user);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function logout_user(): void {
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    session_destroy();
}

function get_csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf_token(?string $token): bool {
    if (empty($token) || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}
