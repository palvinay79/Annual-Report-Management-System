-- =====================================================================
-- Migration 004: App Settings, Annual Years & Per-Year Submissions
-- Compatible with MySQL 8.0+ / MariaDB 10.5+
-- Non-destructive: Preserves existing departments, users, forms & submissions.
-- =====================================================================

SET FOREIGN_KEY_CHECKS = 0;

-- 1. App Settings Table (guards one-time seeds so deleted records never reappear)
CREATE TABLE IF NOT EXISTS app_settings (
    setting_key VARCHAR(100) PRIMARY KEY,
    setting_value TEXT NULL,
    updated_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Annual Reporting Years Table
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

-- 3. Add annual_year_id to form_submissions
ALTER TABLE form_submissions
    ADD COLUMN IF NOT EXISTS annual_year_id INT UNSIGNED NULL AFTER user_id;

SET FOREIGN_KEY_CHECKS = 1;
