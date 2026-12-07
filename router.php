<?php
/**
 * Router script for PHP Built-in Development Server
 * Handles direct execution of PHP files and rewrites /demo/annual/* or /annual-report/* requests.
 */

$uri = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));

// Strip /demo/annual prefix if tested locally with that path
if (strpos($uri, '/demo/annual') === 0) {
    $uri = substr($uri, strlen('/demo/annual'));
    if ($uri === '' || $uri === '/') {
        $uri = '/index.php';
    }
}

// Strip /annual-report prefix if present
if (strpos($uri, '/annual-report') === 0) {
    $uri = substr($uri, strlen('/annual-report'));
    if ($uri === '' || $uri === '/') {
        $uri = '/index.php';
    }
}

// Serve root as index.php
if ($uri === '/' || $uri === '') {
    $uri = '/index.php';
}

$filePath = __DIR__ . $uri;

// If request is for a physical static file (assets, css, js, images, etc.)
if ($uri !== '/index.php' && file_exists($filePath) && !is_dir($filePath)) {
    $ext = pathinfo($filePath, PATHINFO_EXTENSION);
    if ($ext !== 'php') {
        return false; // Let PHP built-in server serve static file
    }
}

// If direct PHP file exists
if (file_exists($filePath) && !is_dir($filePath) && pathinfo($filePath, PATHINFO_EXTENSION) === 'php') {
    require $filePath;
    exit;
}

// Check with .php extension appended
if (file_exists($filePath . '.php')) {
    require $filePath . '.php';
    exit;
}

// If directory, look for index.php inside
if (is_dir($filePath) && file_exists($filePath . '/index.php')) {
    require $filePath . '/index.php';
    exit;
}

// Fallback to index.php
if (file_exists(__DIR__ . '/index.php')) {
    require __DIR__ . '/index.php';
    exit;
}

http_response_code(404);
echo "404 Not Found";
