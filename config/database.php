<?php
/**
 * Database Connection using PDO
 * Connects to MySQL with prepared statements and provides an automated SQLite fallback.
 * Includes non-destructive schema migration for Dynamic Form Builder tables.
 */

require_once __DIR__ . '/constants.php';

$GLOBALS['arms_db_error'] = null;

function get_db_error(): ?string {
    return $GLOBALS['arms_db_error'] ?? null;
}

function getDb(): ?PDO {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $configFile = __DIR__ . '/db_config.php';
    $config = file_exists($configFile) ? (include $configFile) : [];

    $driver = $config['driver'] ?? 'auto';
    $mysql = $config['mysql'] ?? [
        'host'     => getenv('DB_HOST') ?: 'localhost',
        'port'     => getenv('DB_PORT') ?: '3306',
        'database' => getenv('DB_NAME') ?: 'annual_report_db',
        'username' => getenv('DB_USER') ?: 'root',
        'password' => getenv('DB_PASS') ?: '',
        'charset'  => 'utf8mb4',
    ];
    $sqliteConfig = $config['sqlite'] ?? [
        'path' => BASE_PATH . '/data/database.sqlite',
    ];

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    $mysqlError = null;

    // 1. Attempt MySQL connection if driver is 'auto' or 'mysql'
    if ($driver === 'auto' || $driver === 'mysql') {
        try {
            $dsn = "mysql:host={$mysql['host']};port={$mysql['port']};dbname={$mysql['database']};charset={$mysql['charset']}";
            $pdo = new PDO($dsn, $mysql['username'], $mysql['password'], $options);
            ensureMySqlSchema($pdo);
            ensureAppSettingsSchema($pdo, 'mysql');
            ensureUserProfileColumns($pdo, 'mysql');
            ensureDepartmentSchema($pdo, 'mysql');
            ensureDynamicFormsSchema($pdo, 'mysql');
            ensureAnnualYearsSchema($pdo, 'mysql');
            ensureWorkflowAndCalendarSchema($pdo, 'mysql');
            ensureDirectorAndDeadlineSchema($pdo, 'mysql');
            return $pdo;
        } catch (Throwable $e) {
            $mysqlError = $e->getMessage();

            $altHost = ($mysql['host'] === 'localhost') ? '127.0.0.1' : (($mysql['host'] === '127.0.0.1') ? 'localhost' : null);
            if ($altHost) {
                try {
                    $dsn2 = "mysql:host={$altHost};port={$mysql['port']};dbname={$mysql['database']};charset={$mysql['charset']}";
                    $pdo = new PDO($dsn2, $mysql['username'], $mysql['password'], $options);
                    ensureMySqlSchema($pdo);
                    ensureAppSettingsSchema($pdo, 'mysql');
                    ensureUserProfileColumns($pdo, 'mysql');
                    ensureDepartmentSchema($pdo, 'mysql');
                    ensureDynamicFormsSchema($pdo, 'mysql');
                    ensureAnnualYearsSchema($pdo, 'mysql');
                    ensureWorkflowAndCalendarSchema($pdo, 'mysql');
                    ensureDirectorAndDeadlineSchema($pdo, 'mysql');
                    return $pdo;
                } catch (Throwable $e2) {
                    // ignore secondary host try
                }
            }

            if ($driver === 'mysql') {
                $GLOBALS['arms_db_error'] = "MySQL Connection Error: " . $mysqlError;
                return null;
            }
        }
    }

    // 2. Fallback to SQLite (zero-config local database)
    $sqliteError = null;
    try {
        if (!extension_loaded('pdo_sqlite') && !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new Exception("The PHP PDO SQLite extension (pdo_sqlite) is not enabled on this server.");
        }

        $sqlitePath = $sqliteConfig['path'] ?? (BASE_PATH . '/data/database.sqlite');
        $dataDir = dirname($sqlitePath);

        if (!is_dir($dataDir)) {
            @mkdir($dataDir, 0777, true);
        }

        if (!is_writable($dataDir) && !is_writable($sqlitePath)) {
            $sqlitePath = sys_get_temp_dir() . '/arms_database.sqlite';
        }

        $pdo = new PDO("sqlite:" . $sqlitePath, null, null, $options);
        $pdo->exec("PRAGMA foreign_keys = ON;");

        initSqliteSchema($pdo);
        ensureAppSettingsSchema($pdo, 'sqlite');
        ensureUserProfileColumns($pdo, 'sqlite');
        ensureDepartmentSchema($pdo, 'sqlite');
        ensureDynamicFormsSchema($pdo, 'sqlite');
        ensureAnnualYearsSchema($pdo, 'sqlite');
        ensureWorkflowAndCalendarSchema($pdo, 'sqlite');
        ensureDirectorAndDeadlineSchema($pdo, 'sqlite');
        return $pdo;
    } catch (Throwable $e) {
        $sqliteError = $e->getMessage();
    }

    $diag = "Database Connection Failed.\n";
    if ($mysqlError) {
        $diag .= "• MySQL ({$mysql['host']}:{$mysql['port']}/{$mysql['database']}): {$mysqlError}\n";
    }
    if ($sqliteError) {
        $diag .= "• SQLite fallback: {$sqliteError}\n";
    }
    $diag .= "Please check config/db_config.php to configure your database credentials.";

    $GLOBALS['arms_db_error'] = $diag;
    error_log($diag);
    return null;
}

/**
 * Ensures MySQL tables exist; auto-initializes if fresh database.
 */
function ensureMySqlSchema(PDO $pdo): void {
    try {
        $check = $pdo->query("SHOW TABLES LIKE 'users'");
        if ($check && $check->rowCount() > 0) {
            return;
        }
        $sqlFile = BASE_PATH . '/database.sql';
        if (file_exists($sqlFile)) {
            $sql = file_get_contents($sqlFile);
            $pdo->exec($sql);
        }
    } catch (Throwable $e) {
        error_log("Failed to auto-initialize MySQL schema: " . $e->getMessage());
    }
}

/**
 * Non-destructive migration ensuring users table has profile & approval columns.
 */
function ensureUserProfileColumns(PDO $pdo, string $driver): void {
    try {
        $existingCols = [];
        if ($driver === 'mysql') {
            $cols = $pdo->query("SHOW COLUMNS FROM users")->fetchAll();
            foreach ($cols as $c) {
                $existingCols[] = strtolower($c['Field']);
            }
            $alterMap = [
                'department_id'   => "ALTER TABLE users ADD COLUMN department_id INT UNSIGNED NULL AFTER designation",
                'department'      => "ALTER TABLE users ADD COLUMN department VARCHAR(150) NULL AFTER department_id",
                'phone'           => "ALTER TABLE users ADD COLUMN phone VARCHAR(30) NULL AFTER department",
                'approval_status' => "ALTER TABLE users ADD COLUMN approval_status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'approved' AFTER is_active",
                'approved_by'     => "ALTER TABLE users ADD COLUMN approved_by INT UNSIGNED NULL AFTER approval_status",
                'approved_at'     => "ALTER TABLE users ADD COLUMN approved_at DATETIME NULL AFTER approved_by",
                'updated_at'      => "ALTER TABLE users ADD COLUMN updated_at DATETIME NULL AFTER created_at",
            ];
        } else {
            $cols = $pdo->query("PRAGMA table_info(users)")->fetchAll();
            foreach ($cols as $c) {
                $existingCols[] = strtolower($c['name']);
            }
            $alterMap = [
                'department_id'   => "ALTER TABLE users ADD COLUMN department_id INTEGER NULL",
                'department'      => "ALTER TABLE users ADD COLUMN department TEXT NULL",
                'phone'           => "ALTER TABLE users ADD COLUMN phone TEXT NULL",
                'approval_status' => "ALTER TABLE users ADD COLUMN approval_status TEXT NOT NULL DEFAULT 'approved'",
                'approved_by'     => "ALTER TABLE users ADD COLUMN approved_by INTEGER NULL",
                'approved_at'     => "ALTER TABLE users ADD COLUMN approved_at DATETIME NULL",
                'updated_at'      => "ALTER TABLE users ADD COLUMN updated_at DATETIME NULL",
            ];
        }

        foreach ($alterMap as $col => $sql) {
            if (!in_array($col, $existingCols, true)) {
                $pdo->exec($sql);
            }
        }
    } catch (Throwable $e) {
        error_log("User Profile Migration Notice: " . $e->getMessage());
    }
}

/**
 * Creates a lightweight key/value app_settings table so one-time seeds and migrations
 * never re-run after an admin intentionally deletes or modifies records.
 */
function ensureAppSettingsSchema(PDO $pdo, string $driver): void {
    try {
        if ($driver === 'mysql') {
            $pdo->exec("
            CREATE TABLE IF NOT EXISTS app_settings (
                setting_key VARCHAR(100) PRIMARY KEY,
                setting_value TEXT NULL,
                updated_at DATETIME NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
        } else {
            $pdo->exec("
            CREATE TABLE IF NOT EXISTS app_settings (
                setting_key TEXT PRIMARY KEY,
                setting_value TEXT NULL,
                updated_at DATETIME NULL
            );
            ");
        }
    } catch (Throwable $e) {
        error_log("App Settings Migration Notice: " . $e->getMessage());
    }
}

function get_app_setting(PDO $pdo, string $key): ?string {
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = :k LIMIT 1");
        $stmt->execute([':k' => $key]);
        $val = $stmt->fetchColumn();
        return ($val === false) ? null : (string)$val;
    } catch (Throwable $e) {
        return null;
    }
}

function set_app_setting(PDO $pdo, string $key, string $value): void {
    try {
        $now = date('Y-m-d H:i:s');
        $chk = $pdo->prepare("SELECT setting_key FROM app_settings WHERE setting_key = :k LIMIT 1");
        $chk->execute([':k' => $key]);
        if ($chk->fetchColumn() !== false) {
            $pdo->prepare("UPDATE app_settings SET setting_value = :v, updated_at = :u WHERE setting_key = :k")
                ->execute([':v' => $value, ':u' => $now, ':k' => $key]);
        } else {
            $pdo->prepare("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (:k, :v, :u)")
                ->execute([':k' => $key, ':v' => $value, ':u' => $now]);
        }
    } catch (Throwable $e) {
        error_log("Set App Setting Notice: " . $e->getMessage());
    }
}

/**
 * Non-destructive migration for the Director role (single account, read-only oversight)
 * and the late_submission_requests table (post-deadline extension approvals).
 */
function ensureDirectorAndDeadlineSchema(PDO $pdo, string $driver): void {
    try {
        if ($driver === 'mysql') {
            if (get_app_setting($pdo, 'users_role_director_v1') !== '1') {
                $col = $pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch();
                $type = strtolower((string)($col['Type'] ?? ''));
                if ($type !== '' && strpos($type, "'director'") === false) {
                    $pdo->exec("ALTER TABLE users MODIFY COLUMN role ENUM('ADMIN','DIRECTOR','JDR','HOD','NODAL_OFFICER','USER') NOT NULL DEFAULT 'NODAL_OFFICER'");
                }
                set_app_setting($pdo, 'users_role_director_v1', '1');
            }

            $pdo->exec("
            CREATE TABLE IF NOT EXISTS late_submission_requests (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                department_id INT UNSIGNED NULL,
                module_id INT UNSIGNED NOT NULL,
                annual_year_id INT UNSIGNED NOT NULL,
                reason TEXT NOT NULL,
                status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
                extended_until DATE NULL,
                director_id INT UNSIGNED NULL,
                director_remarks TEXT NULL,
                created_at DATETIME NOT NULL,
                reviewed_at DATETIME NULL,
                INDEX idx_lsr_lookup (user_id, module_id, annual_year_id),
                INDEX idx_lsr_status (status),
                CONSTRAINT fk_lsr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_lsr_dept FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
                CONSTRAINT fk_lsr_module FOREIGN KEY (module_id) REFERENCES modules(id) ON DELETE CASCADE,
                CONSTRAINT fk_lsr_year FOREIGN KEY (annual_year_id) REFERENCES annual_years(id) ON DELETE CASCADE,
                CONSTRAINT fk_lsr_director FOREIGN KEY (director_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
        } else {
            $pdo->exec("
            CREATE TABLE IF NOT EXISTS late_submission_requests (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                department_id INTEGER NULL,
                module_id INTEGER NOT NULL,
                annual_year_id INTEGER NOT NULL,
                reason TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'pending',
                extended_until DATE NULL,
                director_id INTEGER NULL,
                director_remarks TEXT NULL,
                created_at DATETIME NOT NULL,
                reviewed_at DATETIME NULL,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
                FOREIGN KEY (module_id) REFERENCES modules(id) ON DELETE CASCADE,
                FOREIGN KEY (annual_year_id) REFERENCES annual_years(id) ON DELETE CASCADE,
                FOREIGN KEY (director_id) REFERENCES users(id) ON DELETE SET NULL
            );
            CREATE INDEX IF NOT EXISTS idx_lsr_lookup ON late_submission_requests (user_id, module_id, annual_year_id);
            CREATE INDEX IF NOT EXISTS idx_lsr_status ON late_submission_requests (status);
            ");
        }
    } catch (Throwable $e) {
        error_log("Director/Deadline Migration Notice: " . $e->getMessage());
    }
}

/**
 * Non-destructive migration for Departments and Department Module Assignments.
 * Seeds default departments strictly ONCE on initial bootstrap (never re-seeds after deletion,
 * and never auto-assigns new departments to unrelated users).
 */
function ensureDepartmentSchema(PDO $pdo, string $driver): void {
    try {
        if ($driver === 'mysql') {
            $pdo->exec("
            CREATE TABLE IF NOT EXISTS departments (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(150) NOT NULL UNIQUE,
                code VARCHAR(50) NOT NULL UNIQUE,
                description TEXT NULL,
                reports_to ENUM('incharge','jdr') NOT NULL DEFAULT 'incharge',
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE IF NOT EXISTS department_module_assignments (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                department_id INT UNSIGNED NOT NULL,
                module_id INT UNSIGNED NOT NULL,
                assigned_by INT UNSIGNED NULL,
                assigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_dept_module (department_id, module_id),
                CONSTRAINT fk_dma_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE,
                CONSTRAINT fk_dma_module FOREIGN KEY (module_id) REFERENCES modules(id) ON DELETE CASCADE,
                CONSTRAINT fk_dma_assigned_by FOREIGN KEY (assigned_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");

            // Ensure legacy departments table has description, reports_to & updated_at
            $deptCols = [];
            foreach ($pdo->query("SHOW COLUMNS FROM departments")->fetchAll() as $c) {
                $deptCols[] = strtolower($c['Field']);
            }
            if (!in_array('description', $deptCols, true)) {
                $pdo->exec("ALTER TABLE departments ADD COLUMN description TEXT NULL AFTER code");
            }
            if (!in_array('reports_to', $deptCols, true)) {
                $pdo->exec("ALTER TABLE departments ADD COLUMN reports_to ENUM('incharge','jdr') NOT NULL DEFAULT 'incharge' AFTER description");
            }
            if (!in_array('updated_at', $deptCols, true)) {
                $pdo->exec("ALTER TABLE departments ADD COLUMN updated_at DATETIME NULL AFTER created_at");
            }
        } else {
            $pdo->exec("
            CREATE TABLE IF NOT EXISTS departments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL UNIQUE,
                code TEXT NOT NULL UNIQUE,
                description TEXT,
                reports_to TEXT NOT NULL DEFAULT 'incharge',
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL
            );

            CREATE TABLE IF NOT EXISTS department_module_assignments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                department_id INTEGER NOT NULL,
                module_id INTEGER NOT NULL,
                assigned_by INTEGER NULL,
                assigned_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(department_id, module_id),
                FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE,
                FOREIGN KEY (module_id) REFERENCES modules(id) ON DELETE CASCADE,
                FOREIGN KEY (assigned_by) REFERENCES users(id) ON DELETE SET NULL
            );
            ");

            // Ensure existing SQLite departments table has reports_to
            $deptCols = [];
            foreach ($pdo->query("PRAGMA table_info(departments)")->fetchAll() as $c) {
                $deptCols[] = strtolower($c['name']);
            }
            if (!in_array('reports_to', $deptCols, true)) {
                $pdo->exec("ALTER TABLE departments ADD COLUMN reports_to TEXT NOT NULL DEFAULT 'incharge'");
            }
        }

        // One-time backfill setting existing JDR department to reports_to = 'jdr'
        if (get_app_setting($pdo, 'departments_reports_to_v1') !== '1') {
            $stmtBackfill = $pdo->prepare("UPDATE departments SET reports_to = 'jdr' WHERE UPPER(code) = :code OR UPPER(name) = 'JDR'");
            $stmtBackfill->execute([':code' => DEPT_JDR_CODE]);
            set_app_setting($pdo, 'departments_reports_to_v1', '1');
        }

        // Run initial seed & legacy migration strictly ONCE so admin deletions/changes are always respected
        if (get_app_setting($pdo, 'departments_initialized') === '1') {
            return;
        }

        // Seed initial Departments ONLY if empty on first-ever setup
        $deptCount = (int)$pdo->query("SELECT COUNT(*) FROM departments")->fetchColumn();
        if ($deptCount === 0) {
            $now = date('Y-m-d H:i:s');
            $insDept = $pdo->prepare("INSERT INTO departments (name, code, description, is_active, created_at, updated_at) VALUES (:name, :code, :desc, 1, :cat, :uat)");
            $seedDepts = [
                ['Computer Science & Engineering', 'DEPT_CSE', 'Computing systems, AI, and software engineering.'],
                ['Mechanical Engineering', 'DEPT_MECH', 'Thermal sciences, robotics, and manufacturing.'],
                ['Applied Research & Sciences', 'DEPT_ARS', 'Interdisciplinary scientific research and patents.'],
                ['Directorate of Research', 'DEPT_DOR', 'Central annual report coordination and governance.'],
            ];
            foreach ($seedDepts as $dp) {
                $insDept->execute([':name' => $dp[0], ':code' => $dp[1], ':desc' => $dp[2], ':cat' => $now, ':uat' => $now]);
            }
        }

        // One-time linking for initial demo/legacy users who match a seeded department (no blind fallback!)
        $unlinkedUsers = $pdo->query("SELECT id, email, designation, department FROM users WHERE department_id IS NULL")->fetchAll();
        if (!empty($unlinkedUsers)) {
            $allDepts = $pdo->query("SELECT id, name, code FROM departments ORDER BY id ASC")->fetchAll();
            if (!empty($allDepts)) {
                $deptByCode = [];
                foreach ($allDepts as $d) {
                    $deptByCode[$d['code']] = $d;
                }
                $updUser = $pdo->prepare("UPDATE users SET department_id = :did, department = :dname WHERE id = :uid");
                foreach ($unlinkedUsers as $u) {
                    $hay = strtolower(($u['designation'] ?? '') . ' ' . ($u['department'] ?? '') . ' ' . ($u['email'] ?? ''));
                    $chosen = null;
                    if ((strpos($hay, 'computer') !== false || strpos($hay, 'ananya') !== false) && isset($deptByCode['DEPT_CSE'])) {
                        $chosen = $deptByCode['DEPT_CSE'];
                    } elseif ((strpos($hay, 'mechanical') !== false || strpos($hay, 'rajesh') !== false) && isset($deptByCode['DEPT_MECH'])) {
                        $chosen = $deptByCode['DEPT_MECH'];
                    } elseif ((strpos($hay, 'scientist') !== false || strpos($hay, 'vikram') !== false) && isset($deptByCode['DEPT_ARS'])) {
                        $chosen = $deptByCode['DEPT_ARS'];
                    } elseif ((strpos($hay, 'jdr') !== false || strpos($hay, 'director') !== false) && isset($deptByCode['DEPT_DOR'])) {
                        $chosen = $deptByCode['DEPT_DOR'];
                    } elseif (!empty($u['department'])) {
                        foreach ($allDepts as $d) {
                            if (strcasecmp($d['name'], trim($u['department'])) === 0) {
                                $chosen = $d;
                                break;
                            }
                        }
                    }
                    if ($chosen) {
                        $updUser->execute([':did' => $chosen['id'], ':dname' => $chosen['name'], ':uid' => $u['id']]);
                    }
                }
            }
        }

        // One-time migration of legacy user_module_assignments into department_module_assignments
        $dmaCount = (int)$pdo->query("SELECT COUNT(*) FROM department_module_assignments")->fetchColumn();
        if ($dmaCount === 0) {
            if ($driver === 'mysql') {
                $hasLegacyUma = $pdo->query("SHOW TABLES LIKE 'user_module_assignments'")->rowCount() > 0;
            } else {
                $hasLegacyUma = (bool)$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='user_module_assignments'")->fetchColumn();
            }

            if ($hasLegacyUma) {
                $legacyPairs = $pdo->query("
                    SELECT DISTINCT u.department_id, uma.module_id, uma.assigned_by
                    FROM user_module_assignments uma
                    JOIN users u ON u.id = uma.user_id
                    WHERE u.department_id IS NOT NULL
                ")->fetchAll();

                if (!empty($legacyPairs)) {
                    $now = date('Y-m-d H:i:s');
                    $insDma = $pdo->prepare("
                        INSERT INTO department_module_assignments (department_id, module_id, assigned_by, assigned_at)
                        VALUES (:did, :mid, :aby, :at)
                    ");
                    $seen = [];
                    foreach ($legacyPairs as $lp) {
                        $key = $lp['department_id'] . ':' . $lp['module_id'];
                        if (isset($seen[$key])) {
                            continue;
                        }
                        $seen[$key] = true;
                        try {
                            $insDma->execute([
                                ':did' => $lp['department_id'],
                                ':mid' => $lp['module_id'],
                                ':aby' => $lp['assigned_by'],
                                ':at'  => $now,
                            ]);
                        } catch (Throwable $e) {
                            // Ignore duplicate
                        }
                    }
                }
            }
        }

        set_app_setting($pdo, 'departments_initialized', '1');
    } catch (Throwable $e) {
        error_log("Department Migration Notice: " . $e->getMessage());
    }
}

/**
 * Non-destructive migration for Annual Reporting Years (e.g. 2025-2026, 2026-2027)
 * and linking form_submissions per (module_id, user_id, annual_year_id).
 */
function ensureAnnualYearsSchema(PDO $pdo, string $driver): void {
    try {
        if ($driver === 'mysql') {
            $pdo->exec("
            CREATE TABLE IF NOT EXISTS annual_years (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                year_label VARCHAR(50) NOT NULL UNIQUE,
                start_date DATE NULL,
                end_date DATE NULL,
                is_current TINYINT(1) NOT NULL DEFAULT 0,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
        } else {
            $pdo->exec("
            CREATE TABLE IF NOT EXISTS annual_years (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                year_label TEXT NOT NULL UNIQUE,
                start_date TEXT NULL,
                end_date TEXT NULL,
                is_current INTEGER NOT NULL DEFAULT 0,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL
            );
            ");
        }

        // Seed initial Calendar Annual Years strictly ONCE on first setup (e.g. 2024, 2025, 2026)
        if (get_app_setting($pdo, 'annual_years_initialized') !== '1') {
            $ayCount = (int)$pdo->query("SELECT COUNT(*) FROM annual_years")->fetchColumn();
            if ($ayCount === 0) {
                $now = date('Y-m-d H:i:s');
                $curY = (int)date('Y');
                $prevY1 = $curY - 1;
                $prevY2 = $curY - 2;

                $insAy = $pdo->prepare("
                    INSERT INTO annual_years (year_label, start_date, end_date, is_current, is_active, created_at, updated_at)
                    VALUES (:lbl, :sd, :ed, :cur, 1, :cat, :uat)
                ");
                $seedYears = [
                    [(string)$prevY2, $prevY2 . '-01-01', $prevY2 . '-12-31', 0],
                    [(string)$prevY1, $prevY1 . '-01-01', $prevY1 . '-12-31', 0],
                    [(string)$curY,   $curY . '-01-01',   $curY . '-12-31',   1],
                ];
                foreach ($seedYears as $sy) {
                    $insAy->execute([
                        ':lbl' => $sy[0],
                        ':sd'  => $sy[1],
                        ':ed'  => $sy[2],
                        ':cur' => $sy[3],
                        ':cat' => $now,
                        ':uat' => $now,
                    ]);
                }
            }
            set_app_setting($pdo, 'annual_years_initialized', '1');
        }

        // Determine fallback current year ID for existing submissions
        $defaultYearId = $pdo->query("SELECT id FROM annual_years WHERE is_current = 1 ORDER BY id DESC LIMIT 1")->fetchColumn();
        if (!$defaultYearId) {
            $defaultYearId = $pdo->query("SELECT id FROM annual_years ORDER BY id DESC LIMIT 1")->fetchColumn();
        }
        $defaultYearId = $defaultYearId ? (int)$defaultYearId : null;

        // Ensure form_submissions has annual_year_id and unique key on (module_id, user_id, annual_year_id)
        if ($driver === 'mysql') {
            $hasTable = $pdo->query("SHOW TABLES LIKE 'form_submissions'")->rowCount() > 0;
            if (!$hasTable) {
                return;
            }
            $cols = [];
            foreach ($pdo->query("SHOW COLUMNS FROM form_submissions")->fetchAll() as $c) {
                $cols[] = strtolower($c['Field']);
            }
            if (!in_array('annual_year_id', $cols, true)) {
                $pdo->exec("ALTER TABLE form_submissions ADD COLUMN annual_year_id INT UNSIGNED NULL AFTER user_id");
            }
            if ($defaultYearId) {
                $pdo->prepare("UPDATE form_submissions SET annual_year_id = :yid WHERE annual_year_id IS NULL")
                    ->execute([':yid' => $defaultYearId]);
            }

            // Replace old unique index uq_sub_module_user with uq_sub_module_user_year
            $indexes = $pdo->query("SHOW INDEX FROM form_submissions")->fetchAll();
            $indexNames = array_unique(array_map(fn($r) => $r['Key_name'], $indexes));

            if (in_array('uq_sub_module_user', $indexNames, true)) {
                if (!in_array('idx_fs_module', $indexNames, true)) {
                    $pdo->exec("ALTER TABLE form_submissions ADD INDEX idx_fs_module (module_id)");
                }
                $pdo->exec("ALTER TABLE form_submissions DROP INDEX uq_sub_module_user");
            }
            if (!in_array('uq_sub_module_user_year', $indexNames, true)) {
                $pdo->exec("ALTER TABLE form_submissions ADD UNIQUE KEY uq_sub_module_user_year (module_id, user_id, annual_year_id)");
            }
            if (!in_array('idx_fs_annual_year', $indexNames, true)) {
                $pdo->exec("ALTER TABLE form_submissions ADD INDEX idx_fs_annual_year (annual_year_id)");
            }
        } else {
            $tableSql = $pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='form_submissions'")->fetchColumn();
            if (!$tableSql) {
                return;
            }
            $cols = [];
            foreach ($pdo->query("PRAGMA table_info(form_submissions)")->fetchAll() as $c) {
                $cols[] = strtolower($c['name']);
            }
            $hasCol = in_array('annual_year_id', $cols, true);
            $hasNewUnique = (stripos((string)$tableSql, 'annual_year_id') !== false && preg_match('/UNIQUE\s*\(\s*module_id\s*,\s*user_id\s*,\s*annual_year_id\s*\)/i', (string)$tableSql));

            if (!$hasCol || !$hasNewUnique) {
                $pdo->exec("PRAGMA foreign_keys = OFF;");
                $pdo->beginTransaction();
                try {
                    $pdo->exec("
                        CREATE TABLE form_submissions_v2 (
                            id INTEGER PRIMARY KEY AUTOINCREMENT,
                            form_id INTEGER NOT NULL,
                            module_id INTEGER NOT NULL,
                            user_id INTEGER NOT NULL,
                            annual_year_id INTEGER NULL,
                            status TEXT NOT NULL DEFAULT 'draft',
                            is_editable INTEGER NOT NULL DEFAULT 1,
                            submitted_at DATETIME,
                            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                            UNIQUE(module_id, user_id, annual_year_id),
                            FOREIGN KEY (form_id) REFERENCES forms(id) ON DELETE CASCADE,
                            FOREIGN KEY (module_id) REFERENCES modules(id) ON DELETE CASCADE,
                            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                            FOREIGN KEY (annual_year_id) REFERENCES annual_years(id) ON DELETE RESTRICT
                        );
                    ");

                    $yearExpr = $hasCol
                        ? ('COALESCE(annual_year_id, ' . ($defaultYearId ? (int)$defaultYearId : 'NULL') . ')')
                        : ($defaultYearId ? (int)$defaultYearId : 'NULL');

                    $pdo->exec("
                        INSERT INTO form_submissions_v2 (id, form_id, module_id, user_id, annual_year_id, status, is_editable, submitted_at, created_at, updated_at)
                        SELECT id, form_id, module_id, user_id, {$yearExpr}, status, is_editable, submitted_at, created_at, updated_at
                        FROM form_submissions
                    ");
                    $pdo->exec("DROP TABLE form_submissions;");
                    $pdo->exec("ALTER TABLE form_submissions_v2 RENAME TO form_submissions;");
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                } finally {
                    $pdo->exec("PRAGMA foreign_keys = ON;");
                }
            } elseif ($defaultYearId) {
                $pdo->prepare("UPDATE form_submissions SET annual_year_id = :yid WHERE annual_year_id IS NULL")
                    ->execute([':yid' => $defaultYearId]);
            }
        }
    } catch (Throwable $e) {
        error_log("Annual Years Migration Notice: " . $e->getMessage());
    }
}

/**
 * Non-destructive migration for:
 * 1. Nodal Officer & HOD roles (users.role)
 * 2. HOD Review workflow columns on form_submissions (hod_reviewed_by, hod_reviewed_at, hod_remarks, status ENUM)
 * 3. Converting legacy YYYY-YYYY academic years to single calendar years (e.g. 2025, 2026) once
 */
function ensureWorkflowAndCalendarSchema(PDO $pdo, string $driver): void {
    try {
        $now = date('Y-m-d H:i:s');

        // 1. Users role migration (expand MySQL ENUM + convert legacy 'USER' -> 'NODAL_OFFICER')
        if ($driver === 'mysql') {
            $hasUsers = $pdo->query("SHOW TABLES LIKE 'users'")->rowCount() > 0;
            if ($hasUsers) {
                $col = $pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch();
                $type = strtolower((string)($col['Type'] ?? ''));
                if ($type !== '' && (strpos($type, 'admin') === false || strpos($type, 'hod') === false || strpos($type, 'nodal_officer') === false)) {
                    $pdo->exec("ALTER TABLE users MODIFY COLUMN role ENUM('ADMIN', 'JDR', 'HOD', 'NODAL_OFFICER', 'USER') NOT NULL DEFAULT 'NODAL_OFFICER'");
                }
            }
        }

        if (get_app_setting($pdo, 'roles_nodal_hod_v1') !== '1') {
            $pdo->exec("UPDATE users SET role = 'NODAL_OFFICER' WHERE role = 'USER'");
            set_app_setting($pdo, 'roles_nodal_hod_v1', '1');
        }

        // 2. HOD & JDR review columns & status values on form_submissions
        if ($driver === 'mysql') {
            $hasSubs = $pdo->query("SHOW TABLES LIKE 'form_submissions'")->rowCount() > 0;
            if ($hasSubs) {
                $cols = [];
                foreach ($pdo->query("SHOW COLUMNS FROM form_submissions")->fetchAll() as $c) {
                    $cols[strtolower($c['Field'])] = $c;
                }
                if (!isset($cols['hod_reviewed_by'])) {
                    $pdo->exec("ALTER TABLE form_submissions ADD COLUMN hod_reviewed_by INT UNSIGNED NULL AFTER submitted_at");
                }
                if (!isset($cols['hod_reviewed_at'])) {
                    $pdo->exec("ALTER TABLE form_submissions ADD COLUMN hod_reviewed_at DATETIME NULL AFTER hod_reviewed_by");
                }
                if (!isset($cols['hod_remarks'])) {
                    $pdo->exec("ALTER TABLE form_submissions ADD COLUMN hod_remarks TEXT NULL AFTER hod_reviewed_at");
                }
                if (!isset($cols['jdr_reviewed_by'])) {
                    $pdo->exec("ALTER TABLE form_submissions ADD COLUMN jdr_reviewed_by INT UNSIGNED NULL AFTER hod_remarks");
                }
                if (!isset($cols['jdr_reviewed_at'])) {
                    $pdo->exec("ALTER TABLE form_submissions ADD COLUMN jdr_reviewed_at DATETIME NULL AFTER jdr_reviewed_by");
                }
                if (!isset($cols['jdr_remarks'])) {
                    $pdo->exec("ALTER TABLE form_submissions ADD COLUMN jdr_remarks TEXT NULL AFTER jdr_reviewed_at");
                }
                $statusType = strtolower((string)($cols['status']['Type'] ?? ''));
                if ($statusType !== '' && (strpos($statusType, 'jdr_approved') === false || strpos($statusType, 'returned_by_jdr') === false || strpos($statusType, 'pending_hod') === false)) {
                    $pdo->exec("ALTER TABLE form_submissions MODIFY COLUMN status ENUM('draft', 'pending_hod', 'returned_by_hod', 'forwarded_to_jdr', 'returned_by_jdr', 'jdr_approved', 'submitted', 'reopened') NOT NULL DEFAULT 'draft'");
                }
            }
        } else {
            $hasSubs = (bool)$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='form_submissions'")->fetchColumn();
            if ($hasSubs) {
                $cols = [];
                foreach ($pdo->query("PRAGMA table_info(form_submissions)")->fetchAll() as $c) {
                    $cols[] = strtolower($c['name']);
                }
                if (!in_array('hod_reviewed_by', $cols, true)) {
                    $pdo->exec("ALTER TABLE form_submissions ADD COLUMN hod_reviewed_by INTEGER NULL");
                }
                if (!in_array('hod_reviewed_at', $cols, true)) {
                    $pdo->exec("ALTER TABLE form_submissions ADD COLUMN hod_reviewed_at DATETIME NULL");
                }
                if (!in_array('hod_remarks', $cols, true)) {
                    $pdo->exec("ALTER TABLE form_submissions ADD COLUMN hod_remarks TEXT NULL");
                }
                if (!in_array('jdr_reviewed_by', $cols, true)) {
                    $pdo->exec("ALTER TABLE form_submissions ADD COLUMN jdr_reviewed_by INTEGER NULL");
                }
                if (!in_array('jdr_reviewed_at', $cols, true)) {
                    $pdo->exec("ALTER TABLE form_submissions ADD COLUMN jdr_reviewed_at DATETIME NULL");
                }
                if (!in_array('jdr_remarks', $cols, true)) {
                    $pdo->exec("ALTER TABLE form_submissions ADD COLUMN jdr_remarks TEXT NULL");
                }
            }
        }

        // 3. One-time conversion of legacy YYYY-YYYY labels to single calendar years (e.g. 2026-2027 -> 2026)
        if (get_app_setting($pdo, 'calendar_years_v1') !== '1') {
            $rows = $pdo->query("SELECT id, year_label FROM annual_years ORDER BY id ASC")->fetchAll();
            $chkExists = $pdo->prepare("SELECT id FROM annual_years WHERE year_label = :lbl AND id != :id LIMIT 1");
            $updYr = $pdo->prepare("UPDATE annual_years SET year_label = :lbl, start_date = :sd, end_date = :ed, updated_at = :uat WHERE id = :id");
            foreach ($rows as $r) {
                $lbl = trim((string)$r['year_label']);
                if (preg_match('/^(\d{4})\s*[-–\/]\s*\d{2,4}$/', $lbl, $m)) {
                    $singleYear = $m[1];
                    $chkExists->execute([':lbl' => $singleYear, ':id' => (int)$r['id']]);
                    if (!$chkExists->fetch()) {
                        $updYr->execute([
                            ':lbl' => $singleYear,
                            ':sd'  => $singleYear . '-01-01',
                            ':ed'  => $singleYear . '-12-31',
                            ':uat' => $now,
                            ':id'  => (int)$r['id'],
                        ]);
                    }
                }
            }
            set_app_setting($pdo, 'calendar_years_v1', '1');
        }

        // 4. One-time migration separating System Admin (ADMIN) from JDR Incharge (JDR),
        //    creating the JDR department (DEPT_JDR) and demo JDR-department Nodal Officer.
        //    Guarded by app_settings flag so deleted records are NEVER recreated on refresh.
        if (get_app_setting($pdo, 'roles_admin_jdr_v2') !== '1') {
            $demoHash = password_hash('admin123', PASSWORD_DEFAULT);

            // 4a. Ensure DEPT_JDR department exists
            $stmtJdrDept = $pdo->prepare("SELECT id, name FROM departments WHERE UPPER(code) = :code OR UPPER(name) = 'JDR' LIMIT 1");
            $stmtJdrDept->execute([':code' => DEPT_JDR_CODE]);
            $jdrDeptRow = $stmtJdrDept->fetch();
            if ($jdrDeptRow) {
                $jdrDeptId = (int)$jdrDeptRow['id'];
                $jdrDeptName = $jdrDeptRow['name'];
            } else {
                $stmtInsDept = $pdo->prepare("
                    INSERT INTO departments (name, code, description, is_active, created_at, updated_at)
                    VALUES ('JDR', :code, 'Joint Director of Research department & final approval office.', 1, :cat, :uat)
                ");
                $stmtInsDept->execute([':code' => DEPT_JDR_CODE, ':cat' => $now, ':uat' => $now]);
                $jdrDeptId = (int)$pdo->lastInsertId();
                $jdrDeptName = 'JDR';
            }

            // 4b. Link existing JDR account (jdr@iast.ac.in) to JDR department as JDR Incharge
            $pdo->prepare("
                UPDATE users
                SET role = 'JDR',
                    designation = 'JDR Incharge',
                    department_id = :did,
                    department = :dname,
                    updated_at = :uat
                WHERE LOWER(email) = 'jdr@iast.ac.in' OR role = 'JDR'
            ")->execute([':did' => $jdrDeptId, ':dname' => $jdrDeptName, ':uat' => $now]);

            // 4c. Ensure separate System Administrator account (admin@iast.ac.in) exists
            $stmtAdminChk = $pdo->prepare("SELECT id FROM users WHERE LOWER(email) = 'admin@iast.ac.in' LIMIT 1");
            $stmtAdminChk->execute();
            $adminRow = $stmtAdminChk->fetch();
            if ($adminRow) {
                $adminUserId = (int)$adminRow['id'];
                $pdo->prepare("UPDATE users SET role = 'ADMIN', is_active = 1, approval_status = 'approved', updated_at = :uat WHERE id = :id")
                    ->execute([':uat' => $now, ':id' => $adminUserId]);
            } else {
                $stmtInsAdmin = $pdo->prepare("
                    INSERT INTO users (role, full_name, email, password_hash, designation, department_id, department, is_active, approval_status, created_at, updated_at)
                    VALUES ('ADMIN', 'System Administrator', 'admin@iast.ac.in', :pass, 'Portal Administrator', NULL, NULL, 1, 'approved', :cat, :uat)
                ");
                $stmtInsAdmin->execute([':pass' => $demoHash, ':cat' => $now, ':uat' => $now]);
                $adminUserId = (int)$pdo->lastInsertId();
            }

            // 4d. Ensure demo Nodal Officer for JDR department exists (routes directly to JDR Incharge)
            $stmtJdrNodalChk = $pdo->prepare("SELECT id FROM users WHERE LOWER(email) = 'nodal.jdr@iast.ac.in' LIMIT 1");
            $stmtJdrNodalChk->execute();
            if (!$stmtJdrNodalChk->fetch()) {
                $stmtInsNodal = $pdo->prepare("
                    INSERT INTO users (role, full_name, email, password_hash, designation, department_id, department, is_active, approval_status, approved_by, approved_at, created_at, updated_at)
                    VALUES ('NODAL_OFFICER', 'Dr. Kavita Mehta', 'nodal.jdr@iast.ac.in', :pass, 'Nodal Officer (JDR)', :did, :dname, 1, 'approved', :aby, :aat, :cat, :uat)
                ");
                $stmtInsNodal->execute([
                    ':pass'  => $demoHash,
                    ':did'   => $jdrDeptId,
                    ':dname' => $jdrDeptName,
                    ':aby'   => $adminUserId,
                    ':aat'   => $now,
                    ':cat'   => $now,
                    ':uat'   => $now,
                ]);
            }

            // 4e. Assign active module(s) with published forms to DEPT_JDR (initial migration only)
            $hasDma = ($driver === 'mysql')
                ? ($pdo->query("SHOW TABLES LIKE 'department_module_assignments'")->rowCount() > 0)
                : (bool)$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='department_module_assignments'")->fetchColumn();
            if ($hasDma) {
                $modIds = $pdo->query("SELECT id FROM modules WHERE is_active = 1 ORDER BY id ASC LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
                $stmtChkDma = $pdo->prepare("SELECT id FROM department_module_assignments WHERE department_id = :did AND module_id = :mid LIMIT 1");
                $stmtInsDma = $pdo->prepare("INSERT INTO department_module_assignments (department_id, module_id, assigned_by, assigned_at) VALUES (:did, :mid, :aby, :aat)");
                foreach ($modIds as $mid) {
                    $stmtChkDma->execute([':did' => $jdrDeptId, ':mid' => (int)$mid]);
                    if (!$stmtChkDma->fetch()) {
                        $stmtInsDma->execute([':did' => $jdrDeptId, ':mid' => (int)$mid, ':aby' => $adminUserId, ':aat' => $now]);
                    }
                }
            }

            set_app_setting($pdo, 'roles_admin_jdr_v2', '1');
        }

        // 5. Ensure modules table supports parent_id for sub-modules (non-destructive)
        if ($driver === 'mysql') {
            $hasModTbl = $pdo->query("SHOW TABLES LIKE 'modules'")->rowCount() > 0;
            if ($hasModTbl) {
                $modCols = array_map(fn($c) => strtolower($c['Field']), $pdo->query("SHOW COLUMNS FROM modules")->fetchAll());
                if (!in_array('parent_id', $modCols, true)) {
                    $pdo->exec("ALTER TABLE modules ADD COLUMN parent_id INT UNSIGNED NULL DEFAULT NULL AFTER id");
                    $pdo->exec("ALTER TABLE modules ADD INDEX idx_modules_parent (parent_id)");
                }
                if (!in_array('display_order', $modCols, true)) {
                    $pdo->exec("ALTER TABLE modules ADD COLUMN display_order INT NOT NULL DEFAULT 0 AFTER parent_id");
                    $pdo->exec("ALTER TABLE modules ADD INDEX idx_modules_order (display_order)");
                }
            }
            $hasFfTbl = $pdo->query("SHOW TABLES LIKE 'form_fields'")->rowCount() > 0;
            if ($hasFfTbl) {
                $colDef = $pdo->query("SHOW COLUMNS FROM form_fields LIKE 'field_type'")->fetch();
                $colTypeStr = (string)($colDef['Type'] ?? '');
                if ($colDef && (stripos($colTypeStr, "'image'") === false || stripos($colTypeStr, "'table'") === false)) {
                    $pdo->exec("ALTER TABLE form_fields MODIFY COLUMN field_type ENUM('text','textarea','number','email','date','select','radio','checkbox','file','image','yes_no','richtext','table','heading','instructions') NOT NULL");
                }
            }
        } else {
            $hasModTbl = (bool)$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='modules'")->fetchColumn();
            if ($hasModTbl) {
                $modCols = array_map(fn($c) => strtolower($c['name']), $pdo->query("PRAGMA table_info(modules)")->fetchAll());
                if (!in_array('parent_id', $modCols, true)) {
                    $pdo->exec("ALTER TABLE modules ADD COLUMN parent_id INTEGER NULL DEFAULT NULL");
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_modules_parent ON modules(parent_id)");
                }
                if (!in_array('display_order', $modCols, true)) {
                    $pdo->exec("ALTER TABLE modules ADD COLUMN display_order INTEGER NOT NULL DEFAULT 0");
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_modules_order ON modules(display_order)");
                }
            }
        }

        // Backfill sequential display_order strictly once if not yet initialized
        if (get_app_setting($pdo, 'modules_display_order_v1') !== '1') {
            $hasModChk = ($driver === 'mysql')
                ? ($pdo->query("SHOW TABLES LIKE 'modules'")->rowCount() > 0)
                : (bool)$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='modules'")->fetchColumn();
            if ($hasModChk) {
                $rowsOrd = $pdo->query("SELECT id, parent_id, name, display_order FROM modules ORDER BY COALESCE(display_order, 0) ASC, name ASC, id ASC")->fetchAll();
                $needsSeed = true;
                foreach ($rowsOrd as $ro) {
                    if ((int)($ro['display_order'] ?? 0) > 0) {
                        $needsSeed = false;
                        break;
                    }
                }
                if ($needsSeed && !empty($rowsOrd)) {
                    $updOrd = $pdo->prepare("UPDATE modules SET display_order = :ord WHERE id = :id");
                    $topIdx = 1;
                    $childIdxByParent = [];
                    foreach ($rowsOrd as $ro) {
                        $pid = !empty($ro['parent_id']) ? (int)$ro['parent_id'] : 0;
                        if ($pid === 0) {
                            $updOrd->execute([':ord' => $topIdx++, ':id' => (int)$ro['id']]);
                        }
                    }
                    foreach ($rowsOrd as $ro) {
                        $pid = !empty($ro['parent_id']) ? (int)$ro['parent_id'] : 0;
                        if ($pid > 0) {
                            if (!isset($childIdxByParent[$pid])) {
                                $childIdxByParent[$pid] = 1;
                            }
                            $updOrd->execute([':ord' => $childIdxByParent[$pid]++, ':id' => (int)$ro['id']]);
                        }
                    }
                }
                set_app_setting($pdo, 'modules_display_order_v1', '1');
            }
        }
    } catch (Throwable $e) {
        error_log("Workflow/Calendar Migration Notice: " . $e->getMessage());
    }
}

/**
 * Bootstraps base core tables on SQLite without modifying existing records.
 */
function initSqliteSchema(PDO $pdo): void {
    $schema = "
    CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        role TEXT NOT NULL DEFAULT 'USER',
        full_name TEXT NOT NULL,
        email TEXT NOT NULL UNIQUE,
        password_hash TEXT NOT NULL,
        designation TEXT,
        department_id INTEGER NULL,
        department TEXT,
        phone TEXT,
        is_active INTEGER DEFAULT 1,
        approval_status TEXT NOT NULL DEFAULT 'approved',
        approved_by INTEGER NULL,
        approved_at DATETIME NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL
    );

    CREATE TABLE IF NOT EXISTS modules (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        parent_id INTEGER NULL DEFAULT NULL,
        display_order INTEGER NOT NULL DEFAULT 0,
        code TEXT NOT NULL UNIQUE,
        name TEXT NOT NULL,
        description TEXT,
        icon TEXT DEFAULT 'bi-box-seam',
        is_active INTEGER DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS user_module_assignments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        module_id INTEGER NOT NULL,
        assigned_by INTEGER,
        assigned_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE(user_id, module_id),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (module_id) REFERENCES modules(id) ON DELETE CASCADE,
        FOREIGN KEY (assigned_by) REFERENCES users(id) ON DELETE SET NULL
    );

    CREATE TABLE IF NOT EXISTS module_fields (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        module_id INTEGER NOT NULL,
        field_type TEXT NOT NULL,
        field_label TEXT NOT NULL,
        field_name TEXT NOT NULL,
        placeholder TEXT,
        options TEXT,
        is_required INTEGER DEFAULT 0,
        order_index INTEGER DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (module_id) REFERENCES modules(id) ON DELETE CASCADE
    );

    CREATE TABLE IF NOT EXISTS module_submissions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        module_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        data_json TEXT NOT NULL,
        status TEXT DEFAULT 'submitted',
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE(module_id, user_id),
        FOREIGN KEY (module_id) REFERENCES modules(id) ON DELETE CASCADE,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    );
    ";

    $pdo->exec($schema);

    $checkUsers = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    if ((int)$checkUsers === 0) {
        $passHash = password_hash('admin123', PASSWORD_DEFAULT);

        $pdo->exec("
        INSERT OR IGNORE INTO users (id, role, full_name, email, password_hash, designation) VALUES 
        (1, 'JDR', 'Prof. Arvind Deshmukh', 'jdr@iast.ac.in', '{$passHash}', 'JDR Incharge'),
        (2, 'NODAL_OFFICER', 'Dr. Ananya Sharma', 'ananya@iast.ac.in', '{$passHash}', 'Associate Professor (Computer Science)'),
        (3, 'NODAL_OFFICER', 'Prof. Rajesh Khanna', 'rajesh@iast.ac.in', '{$passHash}', 'Professor (Mechanical Engineering)'),
        (4, 'NODAL_OFFICER', 'Dr. Vikramaditya Roy', 'vikram@iast.ac.in', '{$passHash}', 'Senior Research Scientist'),
        (5, 'HOD', 'Dr. Sunita Verma', 'hod.cse@iast.ac.in', '{$passHash}', 'HOD / Incharge (Computer Science)'),
        (6, 'ADMIN', 'System Administrator', 'admin@iast.ac.in', '{$passHash}', 'Portal Administrator');

        INSERT OR IGNORE INTO modules (id, code, name, description, icon) VALUES 
        (1, 'MOD_REPORTS', 'Institutional Introduction & Overview', 'Executive summary, leadership statement, and vision narrative.', 'bi-journal-richtext'),
        (2, 'MOD_RESEARCH', 'Research Achievements & Papers', 'Catalog of peer-reviewed articles, citations, and patent filings.', 'bi-mortarboard-fill'),
        (3, 'MOD_DEPTS', 'Departmental Progress Dossier', 'Department progress summaries, laboratory updates, and milestones.', 'bi-diagram-3-fill'),
        (4, 'MOD_GRANTS', 'Sponsored Research Grants', 'Sponsored research projects, funding agencies, and budget sanctions.', 'bi-cash-coin'),
        (5, 'MOD_INFRA', 'Infrastructure & Capital Projects', 'Laboratories, computing clusters, equipment additions, and expansions.', 'bi-buildings-fill');

        INSERT OR IGNORE INTO user_module_assignments (user_id, module_id, assigned_by) VALUES 
        (2, 1, 1),
        (2, 2, 1),
        (2, 4, 1),
        (3, 1, 1),
        (3, 3, 1),
        (4, 2, 1);

        INSERT OR IGNORE INTO module_fields (id, module_id, field_type, field_label, field_name, placeholder, options, is_required, order_index) VALUES 
        (1, 1, 'heading', '1.0 Institutional Executive Overview', 'head_intro_1', '', '', 0, 1),
        (2, 1, 'subheading', 'Please provide a comprehensive narrative describing the academic achievements, milestones, and strategic trajectory for the reporting period.', 'sub_intro_1', '', '', 0, 2),
        (3, 1, 'richtext', 'Executive Narrative & Leadership Vision', 'exec_narrative', 'Draft your comprehensive leadership narrative here using headings, bullet points, and tables...', '', 1, 3),
        (4, 1, 'heading', '2.0 Academic Period Metadata', 'head_intro_2', '', '', 0, 4),
        (5, 1, 'text', 'Reporting Academic Year', 'academic_year', 'e.g. 2024–2025', '', 1, 5),
        (6, 1, 'date', 'Submission / Clearance Date', 'submission_date', '', '', 0, 6);

        INSERT OR IGNORE INTO module_fields (id, module_id, field_type, field_label, field_name, placeholder, options, is_required, order_index) VALUES 
        (7, 2, 'heading', '1.0 Publication / Patent Submission', 'head_res_1', '', '', 0, 1),
        (8, 2, 'subheading', 'Submit details of indexed publications, granted patents, or high-impact conference proceedings.', 'sub_res_1', '', '', 0, 2),
        (9, 2, 'text', 'Title of Publication or Patent', 'pub_title', 'e.g. Scalable Transformer Architectures for Edge Microcontrollers', '', 1, 3),
        (10, 2, 'text', 'Principal Author / Investigator', 'lead_author', 'e.g. Dr. Ananya Sharma', '', 1, 4),
        (11, 2, 'select', 'Achievement Category', 'category', '', 'Journal Publication (Q1/SCI),Conference Proceeding (IEEE/ACM),Patent Granted,Patent Filed,Research Book / Chapter', 1, 5),
        (12, 2, 'number', 'Impact Factor or Patent Number', 'impact_or_num', 'e.g. 6.85', '', 0, 6),
        (13, 2, 'richtext', 'Abstract & Research Significance', 'abstract_text', 'Provide a detailed summary of the research methodology and findings...', '', 1, 7);

        INSERT OR IGNORE INTO module_submissions (id, module_id, user_id, data_json, status) VALUES 
        (1, 1, 2, '{\"exec_narrative\":\"<p>The academic year 2024–2025 witnessed remarkable growth across interdisciplinary computing and clean technologies. Departmental research funding reached all-time milestones with 12 international collaborations.</p>\",\"academic_year\":\"2024-2025\",\"submission_date\":\"2025-05-15\"}', 'submitted');
        ");
    }
}

/**
 * Non-destructive migration creating the Dynamic Form Builder schema
 * (forms, form_fields, form_submissions, form_submission_values, form_submission_files)
 * and migrating any existing module_fields / module_submissions cleanly.
 */
function ensureDynamicFormsSchema(PDO $pdo, string $driver): void {
    try {
        if ($driver === 'mysql') {
            $check = $pdo->query("SHOW TABLES LIKE 'forms'");
            if (!$check || $check->rowCount() === 0) {
                $migFile = BASE_PATH . '/migrations/001_dynamic_forms.sql';
                if (file_exists($migFile)) {
                    $pdo->exec(file_get_contents($migFile));
                }
            }
        } else {
            $pdo->exec("
            CREATE TABLE IF NOT EXISTS forms (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                module_id INTEGER NOT NULL UNIQUE,
                title TEXT NOT NULL,
                description TEXT,
                status TEXT NOT NULL DEFAULT 'draft',
                created_by INTEGER,
                published_at DATETIME,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (module_id) REFERENCES modules(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            );

            CREATE TABLE IF NOT EXISTS form_fields (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                form_id INTEGER NOT NULL,
                field_type TEXT NOT NULL,
                field_label TEXT NOT NULL,
                field_name TEXT NOT NULL,
                placeholder TEXT,
                help_text TEXT,
                options TEXT,
                default_value TEXT,
                is_required INTEGER NOT NULL DEFAULT 0,
                field_order INTEGER NOT NULL DEFAULT 1,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(form_id, field_name),
                FOREIGN KEY (form_id) REFERENCES forms(id) ON DELETE CASCADE
            );

            CREATE TABLE IF NOT EXISTS form_submissions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                form_id INTEGER NOT NULL,
                module_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT 'draft',
                is_editable INTEGER NOT NULL DEFAULT 1,
                submitted_at DATETIME,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(module_id, user_id),
                FOREIGN KEY (form_id) REFERENCES forms(id) ON DELETE CASCADE,
                FOREIGN KEY (module_id) REFERENCES modules(id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            );

            CREATE TABLE IF NOT EXISTS form_submission_values (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                submission_id INTEGER NOT NULL,
                field_id INTEGER NOT NULL,
                field_value TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(submission_id, field_id),
                FOREIGN KEY (submission_id) REFERENCES form_submissions(id) ON DELETE CASCADE,
                FOREIGN KEY (field_id) REFERENCES form_fields(id) ON DELETE CASCADE
            );

            CREATE TABLE IF NOT EXISTS form_submission_files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                submission_id INTEGER NOT NULL,
                field_id INTEGER NOT NULL,
                original_name TEXT NOT NULL,
                stored_name TEXT NOT NULL,
                file_path TEXT NOT NULL,
                mime_type TEXT NOT NULL,
                file_size INTEGER NOT NULL DEFAULT 0,
                uploaded_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (submission_id) REFERENCES form_submissions(id) ON DELETE CASCADE,
                FOREIGN KEY (field_id) REFERENCES form_fields(id) ON DELETE CASCADE
            );
            ");
        }

        migrateLegacyModuleForms($pdo, $driver);
    } catch (Throwable $e) {
        error_log("Dynamic Forms Schema Error: " . $e->getMessage());
    }
}

/**
 * Idempotently migrates legacy module_fields & module_submissions into the new
 * forms / form_fields / form_submissions / form_submission_values tables.
 */
function migrateLegacyModuleForms(PDO $pdo, string $driver): void {
    try {
        // Check if legacy module_fields table exists
        if ($driver === 'mysql') {
            $hasLegacy = $pdo->query("SHOW TABLES LIKE 'module_fields'")->rowCount() > 0;
        } else {
            $hasLegacy = (bool)$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='module_fields'")->fetchColumn();
        }
        if (!$hasLegacy) {
            return;
        }

        // Find modules that have legacy module_fields but do NOT yet have a row in forms
        $modulesToMigrate = $pdo->query("
            SELECT DISTINCT m.id, m.name, m.description
            FROM modules m
            JOIN module_fields mf ON mf.module_id = m.id
            LEFT JOIN forms f ON f.module_id = m.id
            WHERE f.id IS NULL
        ")->fetchAll();

        if (empty($modulesToMigrate)) {
            return;
        }

        $now = date('Y-m-d H:i:s');
        $adminId = $pdo->query("SELECT id FROM users WHERE role IN ('ADMIN', 'JDR') ORDER BY CASE role WHEN 'ADMIN' THEN 0 ELSE 1 END, id ASC LIMIT 1")->fetchColumn() ?: null;

        foreach ($modulesToMigrate as $mod) {
            $mid = (int)$mod['id'];
            $stmtForm = $pdo->prepare("
                INSERT INTO forms (module_id, title, description, status, created_by, published_at, created_at, updated_at)
                VALUES (:mid, :title, :desc, 'published', :admin_id, :pub_at, :cat, :uat)
            ");
            $stmtForm->execute([
                ':mid' => $mid,
                ':title' => $mod['name'] . ' Form',
                ':desc' => $mod['description'] ?? '',
                ':admin_id' => $adminId,
                ':pub_at' => $now,
                ':cat' => $now,
                ':uat' => $now
            ]);
            $formId = (int)$pdo->lastInsertId();

            // Migrate fields
            $stmtOldFields = $pdo->prepare("SELECT * FROM module_fields WHERE module_id = :mid ORDER BY order_index ASC, id ASC");
            $stmtOldFields->execute([':mid' => $mid]);
            $oldFields = $stmtOldFields->fetchAll();

            $fieldMap = []; // field_name => new form_fields.id
            $usedNames = [];

            $stmtInsField = $pdo->prepare("
                INSERT INTO form_fields (form_id, field_type, field_label, field_name, placeholder, help_text, options, default_value, is_required, field_order, is_active, created_at, updated_at)
                VALUES (:fid, :ftype, :flabel, :fname, :place, :help, :opts, :def, :req, :ord, 1, :cat, :uat)
            ");

            $order = 1;
            foreach ($oldFields as $of) {
                $ftype = ($of['field_type'] === 'subheading') ? 'instructions' : $of['field_type'];
                $fname = trim($of['field_name'] ?? '');
                if ($fname === '' || isset($usedNames[$fname])) {
                    $fname = 'field_' . $order . '_' . substr(md5((string)$of['id']), 0, 4);
                }
                $usedNames[$fname] = true;

                // Normalize comma-separated options to newline-separated for consistency
                $rawOpts = trim($of['options'] ?? '');
                if ($rawOpts !== '' && strpos($rawOpts, "\n") === false && strpos($rawOpts, ',') !== false) {
                    $parts = array_filter(array_map('trim', explode(',', $rawOpts)), fn($v) => $v !== '');
                    $rawOpts = implode("\n", $parts);
                }

                $stmtInsField->execute([
                    ':fid' => $formId,
                    ':ftype' => $ftype,
                    ':flabel' => $of['field_label'],
                    ':fname' => $fname,
                    ':place' => $of['placeholder'] ?? null,
                    ':help' => null,
                    ':opts' => $rawOpts !== '' ? $rawOpts : null,
                    ':def' => null,
                    ':req' => (int)($of['is_required'] ?? 0),
                    ':ord' => $order++,
                    ':cat' => $now,
                    ':uat' => $now
                ]);
                $fieldMap[$of['field_name']] = (int)$pdo->lastInsertId();
            }

            // Migrate legacy submissions for this module if any
            if ($driver === 'mysql') {
                $hasOldSubs = $pdo->query("SHOW TABLES LIKE 'module_submissions'")->rowCount() > 0;
            } else {
                $hasOldSubs = (bool)$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='module_submissions'")->fetchColumn();
            }

            if ($hasOldSubs) {
                $stmtOldSubs = $pdo->prepare("SELECT * FROM module_submissions WHERE module_id = :mid");
                $stmtOldSubs->execute([':mid' => $mid]);
                $oldSubs = $stmtOldSubs->fetchAll();

                foreach ($oldSubs as $os) {
                    // Skip if user already has a submission in form_submissions
                    $chkSub = $pdo->prepare("SELECT id FROM form_submissions WHERE module_id = :mid AND user_id = :uid");
                    $chkSub->execute([':mid' => $mid, ':uid' => $os['user_id']]);
                    if ($chkSub->fetchColumn()) {
                        continue;
                    }

                    $subAt = $os['updated_at'] ?? $now;
                    $stmtInsSub = $pdo->prepare("
                        INSERT INTO form_submissions (form_id, module_id, user_id, status, is_editable, submitted_at, created_at, updated_at)
                        VALUES (:fid, :mid, :uid, 'submitted', 0, :sat, :cat, :uat)
                    ");
                    $stmtInsSub->execute([
                        ':fid' => $formId,
                        ':mid' => $mid,
                        ':uid' => $os['user_id'],
                        ':sat' => $subAt,
                        ':cat' => $os['created_at'] ?? $now,
                        ':uat' => $subAt
                    ]);
                    $newSubId = (int)$pdo->lastInsertId();

                    $decoded = json_decode($os['data_json'] ?? '{}', true);
                    if (is_array($decoded)) {
                        $stmtInsVal = $pdo->prepare("
                            INSERT INTO form_submission_values (submission_id, field_id, field_value, created_at, updated_at)
                            VALUES (:sid, :fid, :val, :cat, :uat)
                        ");
                        foreach ($decoded as $k => $v) {
                            if (isset($fieldMap[$k])) {
                                $valStr = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string)$v;
                                $stmtInsVal->execute([
                                    ':sid' => $newSubId,
                                    ':fid' => $fieldMap[$k],
                                    ':val' => $valStr,
                                    ':cat' => $now,
                                    ':uat' => $now
                                ]);
                            }
                        }
                    }
                }
            }
        }
    } catch (Throwable $e) {
        error_log("Legacy migration notice: " . $e->getMessage());
    }
}
