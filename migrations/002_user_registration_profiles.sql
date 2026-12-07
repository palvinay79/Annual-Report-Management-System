-- =====================================================================
-- Migration 002: User Self-Registration, Admin Approval & Profiles
-- Compatible with MySQL 8.0+ / MariaDB 10.5+
-- Non-destructive: Preserves all existing user accounts as approved.
-- =====================================================================

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS department VARCHAR(150) NULL AFTER designation,
    ADD COLUMN IF NOT EXISTS phone VARCHAR(30) NULL AFTER department,
    ADD COLUMN IF NOT EXISTS approval_status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'approved' AFTER is_active,
    ADD COLUMN IF NOT EXISTS approved_by INT UNSIGNED NULL AFTER approval_status,
    ADD COLUMN IF NOT EXISTS approved_at DATETIME NULL AFTER approved_by,
    ADD COLUMN IF NOT EXISTS updated_at DATETIME NULL AFTER created_at;
