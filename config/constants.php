<?php
/**
 * Application Constants and URL Routing Helpers
 * Simplified ARMS: JDR is Admin Only
 */

define('APP_NAME', 'Annual Report Management System');
define('APP_SHORT_NAME', 'ARMS');
define('APP_VERSION', '3.0.0');

// System Roles
define('ROLE_ADMIN', 'ADMIN');                 // System Administrator (Full Portal Access)
define('ROLE_DIRECTOR', 'DIRECTOR');           // Director (Single Account, Full Read-Only View + Late Submission Approvals)
define('ROLE_JDR', 'JDR');                     // JDR Incharge (Final Approver for all departments)
define('ROLE_HOD', 'HOD');                     // HOD / Incharge (Reviews & forwards department submissions to JDR)
define('ROLE_NODAL', 'NODAL_OFFICER');         // Nodal Officer (Fills & submits department modules)
define('ROLE_USER', 'USER');                   // Legacy alias for Nodal Officer

// Special JDR Department Code (Nodal Officers here route directly to JDR Incharge)
define('DEPT_JDR_CODE', 'DEPT_JDR');

// Role Labels
const ROLE_NAMES = [
    ROLE_ADMIN    => 'Admin (Administrator)',
    ROLE_DIRECTOR => 'Director',
    ROLE_JDR      => 'JDR Incharge',
    ROLE_HOD      => 'HOD / Incharge',
    ROLE_NODAL    => 'Nodal Officer',
    ROLE_USER     => 'Nodal Officer',
];

// Path constants
define('BASE_PATH', dirname(__DIR__));
define('UPLOADS_DIR', BASE_PATH . '/uploads');

// PHP Version Compatibility Polyfills (supports PHP 7.4 through 8.4+)
if (!function_exists('str_ends_with')) {
    function str_ends_with(?string $haystack, ?string $needle): bool {
        if ($haystack === null || $needle === null) return false;
        if ($needle === '') return true;
        $len = strlen($needle);
        return substr($haystack, -$len) === $needle;
    }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with(?string $haystack, ?string $needle): bool {
        if ($haystack === null || $needle === null) return false;
        if ($needle === '') return true;
        return substr($haystack, 0, strlen($needle)) === $needle;
    }
}
if (!function_exists('str_contains')) {
    function str_contains(?string $haystack, ?string $needle): bool {
        if ($haystack === null || $needle === null) return false;
        if ($needle === '') return true;
        return strpos($haystack, $needle) !== false;
    }
}

/**
 * Automatically detects the application base URL path.
 * Supports root domain installations (e.g. https://example.com/)
 * and subdirectory installations (e.g. https://sevensliders.com/demo/annual/).
 */
function get_base_url(): string {
    static $baseUrl = null;
    if ($baseUrl !== null) {
        return $baseUrl;
    }

    // 1. Explicit environment or config override
    if (getenv('APP_BASE_URL') !== false && getenv('APP_BASE_URL') !== '') {
        $baseUrl = rtrim(getenv('APP_BASE_URL'), '/');
        return $baseUrl;
    }

    // 2. Compute path from BASE_PATH relative to DOCUMENT_ROOT
    if (!empty($_SERVER['DOCUMENT_ROOT'])) {
        $docRoot = str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT']) ?: $_SERVER['DOCUMENT_ROOT']);
        $appRoot = str_replace('\\', '/', realpath(BASE_PATH) ?: BASE_PATH);
        
        $docRoot = rtrim($docRoot, '/');
        $appRoot = rtrim($appRoot, '/');
        
        if (strpos($appRoot, $docRoot) === 0) {
            $rel = substr($appRoot, strlen($docRoot));
            $baseUrl = rtrim($rel, '/');
            return $baseUrl;
        }
    }

    // 3. Fallback: Parse SCRIPT_NAME up to known top-level directories
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $dir = dirname($script);
    $subdirs = ['/api', '/modules'];
    foreach ($subdirs as $s) {
        if (str_ends_with($dir, $s)) {
            $dir = substr($dir, 0, -strlen($s));
            break;
        }
    }

    $baseUrl = ($dir === '/' || $dir === '\\' || $dir === '.') ? '' : rtrim($dir, '/');
    return $baseUrl;
}

/**
 * Generates an absolute path with the proper base URL prepended.
 * e.g. base_url('login.php') -> '/demo/annual/login.php' or '/login.php'
 */
function base_url(string $path = ''): string {
    $base = get_base_url();
    $path = ltrim($path, '/');
    if ($path === '') {
        return $base !== '' ? $base : '/';
    }
    return ($base === '') ? '/' . $path : $base . '/' . $path;
}

/**
 * Safely redirects the user to an internal path within the application.
 */
function redirect(string $path): void {
    header('Location: ' . base_url($path));
    exit;
}
