-- =====================================================================
-- Annual Report Management System (ARMS)
-- Dynamic Form Builder & Submissions Architecture
-- MySQL 8.0+ / MariaDB 10.5+
-- =====================================================================

SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS late_submission_requests;
DROP TABLE IF EXISTS form_submission_files;
DROP TABLE IF EXISTS form_submission_values;
DROP TABLE IF EXISTS form_submissions;
DROP TABLE IF EXISTS form_fields;
DROP TABLE IF EXISTS forms;
DROP TABLE IF EXISTS module_submissions;
DROP TABLE IF EXISTS module_fields;
DROP TABLE IF EXISTS department_module_assignments;
DROP TABLE IF EXISTS user_module_assignments;
DROP TABLE IF EXISTS modules;
DROP TABLE IF EXISTS users;
DROP TABLE IF EXISTS departments;
DROP TABLE IF EXISTS annual_years;
DROP TABLE IF EXISTS app_settings;

-- 0. App Settings Table
CREATE TABLE app_settings (
    setting_key VARCHAR(100) PRIMARY KEY,
    setting_value TEXT NULL,
    updated_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 0b. Annual Reporting Years Table
CREATE TABLE annual_years (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    year_label VARCHAR(50) NOT NULL UNIQUE,
    start_date DATE NULL,
    end_date DATE NULL,
    is_current TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1. Departments Table
CREATE TABLE departments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL UNIQUE,
    code VARCHAR(50) NOT NULL UNIQUE,
    description TEXT NULL,
    reports_to ENUM('incharge', 'jdr') NOT NULL DEFAULT 'incharge',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Users Table (System Admin, Director, JDR Incharge, HOD / Incharge, and Nodal Officers)
CREATE TABLE users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    role ENUM('ADMIN', 'DIRECTOR', 'JDR', 'HOD', 'NODAL_OFFICER', 'USER') NOT NULL DEFAULT 'NODAL_OFFICER',
    full_name VARCHAR(150) NOT NULL,
    email VARCHAR(150) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    designation VARCHAR(150) NULL,
    department_id INT UNSIGNED NULL,
    department VARCHAR(150) NULL,
    phone VARCHAR(30) NULL,
    is_active TINYINT(1) DEFAULT 1,
    approval_status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'approved',
    approved_by INT UNSIGNED NULL,
    approved_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL,
    CONSTRAINT fk_users_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Modules Table (supports parent modules and sub-modules via parent_id)
CREATE TABLE modules (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    parent_id INT UNSIGNED NULL DEFAULT NULL,
    display_order INT NOT NULL DEFAULT 0,
    code VARCHAR(50) NOT NULL UNIQUE,
    name VARCHAR(150) NOT NULL,
    description TEXT NULL,
    icon VARCHAR(50) DEFAULT 'bi-box-seam',
    is_active TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_modules_parent (parent_id),
    INDEX idx_modules_order (display_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Department Module Assignments (Modules are assigned to Departments)
CREATE TABLE department_module_assignments (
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

-- 4. Forms (Dynamic Form Definition per Module)
CREATE TABLE forms (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    module_id INT UNSIGNED NOT NULL UNIQUE,
    title VARCHAR(255) NOT NULL,
    description TEXT NULL,
    status ENUM('draft', 'published') NOT NULL DEFAULT 'draft',
    created_by INT UNSIGNED NULL,
    published_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_forms_module FOREIGN KEY (module_id) REFERENCES modules(id) ON DELETE CASCADE,
    CONSTRAINT fk_forms_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Form Fields (Configured by Admin)
CREATE TABLE form_fields (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    form_id INT UNSIGNED NOT NULL,
    field_type ENUM(
        'text',
        'textarea',
        'number',
        'email',
        'date',
        'select',
        'radio',
        'checkbox',
        'file',
        'image',
        'yes_no',
        'richtext',
        'table',
        'heading',
        'instructions'
    ) NOT NULL,
    field_label VARCHAR(255) NOT NULL,
    field_name VARCHAR(100) NOT NULL,
    placeholder TEXT NULL,
    help_text TEXT NULL,
    options LONGTEXT NULL,
    default_value TEXT NULL,
    is_required TINYINT(1) NOT NULL DEFAULT 0,
    field_order INT UNSIGNED NOT NULL DEFAULT 1,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_form_field_name (form_id, field_name),
    CONSTRAINT fk_ff_form FOREIGN KEY (form_id) REFERENCES forms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Form Submissions (User responses per module/form/calendar year with HOD & JDR review trail)
CREATE TABLE form_submissions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    form_id INT UNSIGNED NOT NULL,
    module_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    annual_year_id INT UNSIGNED NULL,
    status ENUM('draft', 'pending_hod', 'returned_by_hod', 'forwarded_to_jdr', 'returned_by_jdr', 'jdr_approved', 'submitted', 'reopened') NOT NULL DEFAULT 'draft',
    is_editable TINYINT(1) NOT NULL DEFAULT 1,
    submitted_at DATETIME NULL,
    hod_reviewed_by INT UNSIGNED NULL,
    hod_reviewed_at DATETIME NULL,
    hod_remarks TEXT NULL,
    jdr_reviewed_by INT UNSIGNED NULL,
    jdr_reviewed_at DATETIME NULL,
    jdr_remarks TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_fs_module (module_id),
    INDEX idx_fs_annual_year (annual_year_id),
    UNIQUE KEY uq_sub_module_user_year (module_id, user_id, annual_year_id),
    CONSTRAINT fk_fs_form FOREIGN KEY (form_id) REFERENCES forms(id) ON DELETE CASCADE,
    CONSTRAINT fk_fs_module FOREIGN KEY (module_id) REFERENCES modules(id) ON DELETE CASCADE,
    CONSTRAINT fk_fs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_fs_annual_year FOREIGN KEY (annual_year_id) REFERENCES annual_years(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Form Submission Values
CREATE TABLE form_submission_values (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    submission_id INT UNSIGNED NOT NULL,
    field_id INT UNSIGNED NOT NULL,
    field_value LONGTEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fsv_sub_field (submission_id, field_id),
    CONSTRAINT fk_fsv_submission FOREIGN KEY (submission_id) REFERENCES form_submissions(id) ON DELETE CASCADE,
    CONSTRAINT fk_fsv_field FOREIGN KEY (field_id) REFERENCES form_fields(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Form Submission Files
CREATE TABLE form_submission_files (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    submission_id INT UNSIGNED NOT NULL,
    field_id INT UNSIGNED NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    stored_name VARCHAR(255) NOT NULL,
    file_path VARCHAR(500) NOT NULL,
    mime_type VARCHAR(150) NOT NULL,
    file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
    uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_fsf_submission FOREIGN KEY (submission_id) REFERENCES form_submissions(id) ON DELETE CASCADE,
    CONSTRAINT fk_fsf_field FOREIGN KEY (field_id) REFERENCES form_fields(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Late Submission Approval Requests (Post-Deadline Director Approval)
CREATE TABLE late_submission_requests (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    department_id INT UNSIGNED NULL,
    module_id INT UNSIGNED NOT NULL,
    annual_year_id INT UNSIGNED NOT NULL,
    reason TEXT NOT NULL,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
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

SET FOREIGN_KEY_CHECKS = 1;

-- =====================================================================
-- SEED DATA (Default password: admin123)
-- =====================================================================

INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES
('departments_initialized', '1', NOW()),
('annual_years_initialized', '1', NOW()),
('roles_nodal_hod_v1', '1', NOW()),
('calendar_years_v1', '1', NOW()),
('roles_admin_jdr_v2', '1', NOW());

INSERT INTO annual_years (id, year_label, start_date, end_date, is_current, is_active) VALUES
(1, '2024', '2024-01-01', '2024-12-31', 0, 1),
(2, '2025', '2025-01-01', '2025-12-31', 0, 1),
(3, '2026', '2026-01-01', '2026-12-31', 1, 1);

INSERT INTO departments (id, name, code, description) VALUES
(1, 'Computer Science & Engineering', 'DEPT_CSE', 'Computing systems, AI, and software engineering.'),
(2, 'Mechanical Engineering', 'DEPT_MECH', 'Thermal sciences, robotics, and manufacturing.'),
(3, 'Applied Research & Sciences', 'DEPT_ARS', 'Interdisciplinary scientific research and patents.'),
(4, 'Directorate of Research', 'DEPT_DOR', 'Central annual report coordination and governance.'),
(5, 'JDR', 'DEPT_JDR', 'Joint Director of Research department & final approval office.');

INSERT INTO users (id, role, full_name, email, password_hash, designation, department_id, department) VALUES
(1, 'JDR', 'Prof. Arvind Deshmukh', 'jdr@iast.ac.in', '$2y$10$wKqC.fH/d7F8iFwzN6h5dO7m0i9Qe5I2C8uY2xL4wY9Q7uFq9oZ2m', 'JDR Incharge', 5, 'JDR'),
(2, 'NODAL_OFFICER', 'Dr. Ananya Sharma', 'ananya@iast.ac.in', '$2y$10$wKqC.fH/d7F8iFwzN6h5dO7m0i9Qe5I2C8uY2xL4wY9Q7uFq9oZ2m', 'Nodal Officer (Computer Science)', 1, 'Computer Science & Engineering'),
(3, 'NODAL_OFFICER', 'Prof. Rajesh Khanna', 'rajesh@iast.ac.in', '$2y$10$wKqC.fH/d7F8iFwzN6h5dO7m0i9Qe5I2C8uY2xL4wY9Q7uFq9oZ2m', 'Nodal Officer (Mechanical Engineering)', 2, 'Mechanical Engineering'),
(4, 'NODAL_OFFICER', 'Dr. Vikramaditya Roy', 'vikram@iast.ac.in', '$2y$10$wKqC.fH/d7F8iFwzN6h5dO7m0i9Qe5I2C8uY2xL4wY9Q7uFq9oZ2m', 'Nodal Officer (Applied Research)', 3, 'Applied Research & Sciences'),
(5, 'HOD', 'Dr. Sunita Verma', 'hod.cse@iast.ac.in', '$2y$10$wKqC.fH/d7F8iFwzN6h5dO7m0i9Qe5I2C8uY2xL4wY9Q7uFq9oZ2m', 'HOD / Incharge (Computer Science)', 1, 'Computer Science & Engineering'),
(6, 'ADMIN', 'System Administrator', 'admin@iast.ac.in', '$2y$10$wKqC.fH/d7F8iFwzN6h5dO7m0i9Qe5I2C8uY2xL4wY9Q7uFq9oZ2m', 'Portal Administrator', NULL, NULL),
(7, 'NODAL_OFFICER', 'Dr. Kavita Mehta', 'nodal.jdr@iast.ac.in', '$2y$10$wKqC.fH/d7F8iFwzN6h5dO7m0i9Qe5I2C8uY2xL4wY9Q7uFq9oZ2m', 'Nodal Officer (JDR)', 5, 'JDR');

INSERT INTO modules (id, code, name, description, icon) VALUES
(1, 'MOD_REPORTS', 'Institutional Introduction & Overview', 'Executive summary, leadership statement, and vision narrative.', 'bi-journal-richtext'),
(2, 'MOD_RESEARCH', 'Research Achievements & Papers', 'Catalog of peer-reviewed articles, citations, and patent filings.', 'bi-mortarboard-fill'),
(3, 'MOD_DEPTS', 'Departmental Progress Dossier', 'Department progress summaries, laboratory updates, and milestones.', 'bi-diagram-3-fill'),
(4, 'MOD_GRANTS', 'Sponsored Research Grants', 'Sponsored research projects, funding agencies, and budget sanctions.', 'bi-cash-coin'),
(5, 'MOD_INFRA', 'Infrastructure & Capital Projects', 'Laboratories, computing clusters, equipment additions, and expansions.', 'bi-buildings-fill');

INSERT INTO department_module_assignments (department_id, module_id, assigned_by) VALUES
(1, 1, 6),
(1, 2, 6),
(1, 4, 6),
(2, 1, 6),
(2, 3, 6),
(3, 2, 6),
(5, 1, 6),
(5, 2, 6);

INSERT INTO forms (id, module_id, title, description, status, created_by, published_at) VALUES
(1, 1, 'Institutional Introduction & Executive Summary Form', 'Provide your department/unit executive overview, milestones, and reporting period metadata.', 'published', 1, NOW()),
(2, 2, 'Research Achievements & Intellectual Property Form', 'Submit indexed publications, conference proceedings, and patent details.', 'published', 1, NOW());

INSERT INTO form_fields (id, form_id, field_type, field_label, field_name, placeholder, help_text, options, default_value, is_required, field_order, is_active) VALUES
(1, 1, 'heading', '1.0 Institutional Executive Overview', 'head_intro_1', NULL, NULL, NULL, NULL, 0, 1, 1),
(2, 1, 'instructions', 'Please provide a comprehensive narrative describing the academic achievements, milestones, and strategic trajectory for the reporting period.', 'inst_intro_1', NULL, NULL, NULL, NULL, 0, 2, 1),
(3, 1, 'richtext', 'Executive Narrative & Leadership Vision', 'exec_narrative', 'Draft your comprehensive leadership narrative here...', 'Supports formatted paragraphs, bullet lists, and tables.', NULL, NULL, 1, 3, 1),
(4, 1, 'heading', '2.0 Academic Period Metadata', 'head_intro_2', NULL, NULL, NULL, NULL, 0, 4, 1),
(5, 1, 'text', 'Reporting Calendar Year', 'academic_year', 'e.g. 2026', 'Enter the single calendar reporting year.', NULL, '2026', 1, 5, 1),
(6, 1, 'date', 'Submission / Clearance Date', 'submission_date', NULL, NULL, NULL, NULL, 0, 6, 1),

(7, 2, 'heading', '1.0 Publication / Patent Submission', 'head_res_1', NULL, NULL, NULL, NULL, 0, 1, 1),
(8, 2, 'instructions', 'Submit details of indexed publications, granted patents, or high-impact conference proceedings.', 'inst_res_1', NULL, NULL, NULL, NULL, 0, 2, 1),
(9, 2, 'text', 'Title of Publication or Patent', 'pub_title', 'e.g. Scalable Transformer Architectures', NULL, NULL, NULL, 1, 3, 1),
(10, 2, 'text', 'Principal Author / Investigator', 'lead_author', 'e.g. Dr. Ananya Sharma', NULL, NULL, NULL, 1, 4, 1),
(11, 2, 'select', 'Achievement Category', 'category', NULL, NULL, 'Journal Publication (Q1/SCI)\nConference Proceeding (IEEE/ACM)\nPatent Granted\nPatent Filed\nResearch Book / Chapter', NULL, 1, 5, 1),
(12, 2, 'yes_no', 'Is Indexed in Scopus / Web of Science?', 'is_indexed', NULL, NULL, NULL, 'Yes', 1, 6, 1),
(13, 2, 'number', 'Impact Factor or Patent Number', 'impact_or_num', 'e.g. 6.85', NULL, NULL, NULL, 0, 7, 1),
(14, 2, 'richtext', 'Abstract & Research Significance', 'abstract_text', 'Provide a detailed summary of the research methodology and findings...', NULL, NULL, NULL, 1, 8, 1);

INSERT INTO form_submissions (id, form_id, module_id, user_id, annual_year_id, status, is_editable, submitted_at, created_at, updated_at) VALUES
(1, 1, 1, 2, 3, 'forwarded_to_jdr', 0, NOW(), NOW(), NOW());

INSERT INTO form_submission_values (submission_id, field_id, field_value) VALUES
(1, 3, '<p>Calendar year 2026 witnessed remarkable growth across interdisciplinary computing and clean technologies. Departmental research funding reached all-time milestones with 12 international collaborations.</p>'),
(1, 5, '2026'),
(1, 6, '2026-05-15');
