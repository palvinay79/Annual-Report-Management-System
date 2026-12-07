<?php
/**
 * Database Configuration for Annual Report Management System (ARMS)
 * 
 * Instructions for live server (e.g., sevensliders.com / cPanel):
 * 1. Create a MySQL database and user in your hosting control panel (cPanel -> MySQL Databases).
 * 2. Assign the user to the database with ALL PRIVILEGES.
 * 3. Update the credentials below ('database', 'username', 'password').
 * 4. The system will auto-connect and initialize required tables if they don't already exist.
 */

return [
    // Driver mode:
    // 'auto'   -> Tries MySQL first using credentials below. If MySQL fails, falls back to SQLite.
    // 'mysql'  -> Forces MySQL connection only.
    // 'sqlite' -> Forces SQLite connection only.
    'driver' => 'auto',

    // MySQL Database Settings (standard for cPanel / phpMyAdmin / Plesk)
    'mysql' => [
        'host'     => getenv('DB_HOST') ?: 'localhost', // 'localhost' or '127.0.0.1'
        'port'     => getenv('DB_PORT') ?: '3306',
        'database' => getenv('DB_NAME') ?: 'annual_report_db',
        'username' => getenv('DB_USER') ?: 'root',
        'password' => getenv('DB_PASS') ?: '',
        'charset'  => 'utf8mb4',
    ],

    // SQLite Database Settings (used as local zero-config fallback)
    'sqlite' => [
        'path' => dirname(__DIR__) . '/data/database.sqlite',
    ]
];
