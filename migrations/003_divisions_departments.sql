-- =====================================================================
-- Migration 003: Departments & Department Module Assignments
-- Compatible with MySQL 8.0+ / MariaDB 10.5+
-- Non-destructive: Preserves existing users, modules, forms & submissions.
-- =====================================================================

SET FOREIGN_KEY_CHECKS = 0;

-- 1. Departments Table
CREATE TABLE IF NOT EXISTS departments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL UNIQUE,
    code VARCHAR(50) NOT NULL UNIQUE,
    description TEXT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE departments
    ADD COLUMN IF NOT EXISTS description TEXT NULL AFTER code,
    ADD COLUMN IF NOT EXISTS updated_at DATETIME NULL AFTER created_at;

-- 2. Link Users to Departments
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS department_id INT UNSIGNED NULL AFTER designation;

-- 3. Department Module Assignments (Modules assigned to Departments only)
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

SET FOREIGN_KEY_CHECKS = 1;
